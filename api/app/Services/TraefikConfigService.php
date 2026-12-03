<?php

namespace App\Services;

use App\Contracts\HandlesCommandResults;
use App\Models\AgentCommand;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Container;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Job;
use App\Models\Release;
use App\Models\Secret;
use App\Models\Server;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;

/**
 * CERT_DRIVER=traefik (DOM-002, UDOM-004): Traefik obtains certificates itself (ACME HTTP-01 or
 * DNS-01, wildcards via DNS-01). The API renders the file-provider dynamic configuration (one
 * router per domain with its certResolver) and pushes it with `proxy.config` to each ingress server;
 * `proxy.certs` reads acme.json on the ingress (names + notAfter only) to update certificate status.
 */
class TraefikConfigService implements HandlesCommandResults
{
    /** DNS-01 provider => Traefik/lego credential variables (written as *_FILE secrets). */
    public const DNS_PROVIDERS = [
        'cloudflare' => ['CF_DNS_API_TOKEN'],
        'digitalocean' => ['DO_AUTH_TOKEN'],
        'hetzner' => ['HETZNER_API_KEY'],
        'route53' => ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'],
        'gandiv5' => ['GANDIV5_PERSONAL_ACCESS_TOKEN'],
        'pdns' => ['PDNS_API_URL', 'PDNS_API_KEY'],
    ];

    /** DNS-013: panel DNS provider type => lego provider used for its zones. */
    public const ZONE_PROVIDERS = ['cloudflare' => 'cloudflare', 'powerdns' => 'pdns'];

    public function __construct(private CommandBus $bus, private JobService $jobs, private FirewallConfigService $firewall, private CrowdSecConfigService $crowdsec) {}

    public static function enabled(): bool
    {
        return config('platform.drivers.certificates') === 'traefik';
    }

    /** Ingress servers that receive the dynamic config. */
    public function ingressServers(): Collection
    {
        $ids = config('platform.traefik.ingress_server_ids');
        if ($ids) {
            return Server::allTenants()->whereIn('id', $ids)->get();
        }
        $tagged = Server::allTenants()->get()->filter(fn (Server $s) => in_array('ingress', $s->tags ?? [], true) || self::isEdge($s));
        if ($tagged->isNotEmpty()) {
            return $tagged->values();
        }
        // Without a dedicated ingress every app server runs its own Traefik.
        // Servers pushed before stay included so removed routers are removed there too.
        $serverIds = Application::allTenants()->whereIn('id', Domain::allTenants()->whereNotNull('application_id')->select('application_id'))->pluck('server_id')
            ->merge(Cache::get('traefik-config:servers', []))
            // Adopted sites live on the server their hand-written file was on.
            ->merge(Domain::allTenants()->whereNull('application_id')->get()->map(fn (Domain $d) => self::upstream($d)['server_id'] ?? null))
            ->filter()->unique();

        return Server::allTenants()->whereIn('id', $serverIds)->get();
    }

    /** AV-9: modes a domain can choose. */
    public const WAF_MODES = ['off', 'detect', 'block'];

    /** The Coraza middleware for a domain, or null when the WAF is off for it or not installed. */
    public static function wafMiddleware(Domain $domain): ?array
    {
        $waf = $domain->options['waf'] ?? [];
        $mode = $waf['mode'] ?? 'off';
        if (! config('platform.waf.enabled') || $mode === 'off') {
            return null;
        }
        $directives = [
            'Include @coraza.conf-recommended',
            'Include @crs-setup.conf.example',
            'Include @owasp_crs/*.conf',
            'SecRuleEngine '.($mode === 'block' ? 'On' : 'DetectionOnly'),
        ];
        foreach ($waf['exclusions'] ?? [] as $id) {
            $directives[] = 'SecRuleRemoveById '.(int) $id;
        }

        return ['plugin' => [config('platform.waf.plugin') => ['directives' => $directives]]];
    }

    public function resolverFor(Domain $domain): string
    {
        if ($domain->challenge === 'dns-01') {
            // ACME-DLG: a delegated domain's challenge is written in the delegation zone.
            $zone = $domain->dns_secret_id ? null : (DnsZone::forDomain($domain->name, $domain->organization_id) ?? AcmeDelegation::zoneFor($domain));
            $provider = $zone ? self::ZONE_PROVIDERS[$zone->provider->type] : ($domain->dns_provider ?: 'cloudflare');

            return config('platform.traefik.dns_resolver_prefix').$provider;
        }

        return config('platform.traefik.http_resolver');
    }

    public static function routerName(Domain $domain): string
    {
        return 'dmp-'.trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace('*.', 'wildcard.', $domain->name))), '-');
    }

    /** EDGE-SCAN: above every other router, IP blocks (900000) and page takeovers (100000+) included. */
    public const SCANNER_PRIORITY = 990000;

    /** CF-PROXY: the proxy check path's router sits above every other one, the scanner block included. */
    public const PROXY_CHECK_PRIORITY = 995000;

    /** CF-PROXY: rewrites /.well-known/livezen-check/<nonce> to the panel's hook. */
    public const PROXY_CHECK_REWRITE = 'dmp-livezen-check';

    /** EDGE-SCAN: an ipAllowList nobody passes (the edges see the TCP peer), so Traefik answers 403. */
    public const SCANNER_DENY = 'dmp-edge-scanner-deny';

    /** Paths no app may lose to the scanner block, whatever the configured patterns say. */
    public const SCANNER_SAFE_PATHS = [
        '/', '/index.php', '/login', '/api/v1/health', '/assets/app.js', '/favicon.ico',
        '/.well-known/acme-challenge/x', '/.well-known/openid-configuration', '/.well-known/security.txt',
        '/.well-known/assetlinks.json', '/.well-known/apple-app-site-association', '/.well-known/change-password',
    ];

    /**
     * EDGE-SCAN: the PathRegexp matcher for platform.traefik.edge_blocked_paths, or null when
     * blocking is off or no usable pattern is left. A pattern that does not compile, contains a
     * backtick (it would end the rule's string) or matches one of SCANNER_SAFE_PATHS is dropped.
     */
    public static function scannerPathRule(): ?string
    {
        if (! config('platform.traefik.edge_block_scanners', true)) {
            return null;
        }
        $keep = [];
        foreach ((array) config('platform.traefik.edge_blocked_paths', []) as $p) {
            $p = trim((string) $p);
            if ($p === '' || str_contains($p, '`') || str_contains($p, '~')) {
                continue;
            }
            // PCRE and RE2 agree on this subset (classes, groups, anchors, (?:...)), so a PCRE
            // check is a faithful stand-in for what Traefik will match.
            $re = '~'.$p.'~i';
            if (@preg_match($re, '') === false) {
                continue;
            }
            if (collect(self::SCANNER_SAFE_PATHS)->contains(fn ($safe) => preg_match($re, $safe) === 1)) {
                continue;
            }
            $keep[] = $p;
        }

        return $keep ? 'PathRegexp(`(?i)(?:'.implode('|', $keep).')`)' : null;
    }

    /** XNODE-2: an enterprise edge ingress (tagged config platform.traefik.edge_tag). */
    public static function isEdge(Server $server): bool
    {
        $tag = (string) config('platform.traefik.edge_tag');

        return $tag !== '' && in_array($tag, (array) ($server->tags ?? []), true);
    }

    /** XNODE-2: the enterprise edge servers; empty means no edge split at all. */
    public static function edgeServers(): Collection
    {
        return Server::allTenants()->get()->filter(fn (Server $s) => self::isEdge($s))->sortBy('name')->values();
    }

    /** XNODE-2: a domain of an Enterprise deployment's app (served by the edges once they exist). */
    public static function isEnterpriseDomain(Domain $domain): bool
    {
        $app = $domain->relationLoaded('application') ? $domain->application : ($domain->application_id ? Application::allTenants()->find($domain->application_id) : null);

        return $app && ! empty($app->source['enterprise_deployment_id']);
    }

    /**
     * Domains served through the server's Traefik (all tenants: the ingress is shared). Verified
     * means routed: that includes a domain proxied by the customer's Cloudflare (dns_mode proxied,
     * CF-PROXY) and a live domain whose DNS check is failing inside its grace (DNS-GRACE), which
     * DomainService keeps verified until the grace runs out.
     */
    private function domainsFor(Server $server, bool $dedicated): Collection
    {
        // XNODE-2: with enterprise edges present, edges serve enterprise domains only and the
        // other ingress servers everything else. Without edges nothing is filtered.
        $split = $dedicated && self::edgeServers()->isNotEmpty();
        $edge = self::isEdge($server);

        return Domain::allTenants()->with('application')->where('dns_status', 'verified')->get()
            ->filter(fn (Domain $d) => ! $split || self::isEnterpriseDomain($d) === $edge)
            ->filter(function (Domain $d) use ($server, $dedicated) {
                if ($d->application_id) {
                    return $d->application && ($dedicated || $d->application->server_id === $server->id);
                }
                // Adopted from a hand-written file: a fixed upstream on the server the file was on.
                $up = self::upstream($d);

                return $up && ($dedicated || $up['server_id'] === $server->id);
            })->values();
    }

    /** An adopted domain's upstream ({server_id, url, file, state}) while it is managed, else null. */
    public static function upstream(Domain $domain): ?array
    {
        $up = $domain->options['upstream'] ?? null;

        return ! $domain->application_id && is_array($up) && in_array($up['state'] ?? null, ['adopting', 'active'], true) && ! empty($up['url']) ? $up : null;
    }

    /** @return array{http: array}|array{} Dynamic configuration for one ingress server; empty when it routes nothing. */
    public function render(Server $server, bool $dedicated = true): array
    {
        $routers = [];
        $middlewares = [];
        $suffix = config('platform.traefik.docker_service_suffix');
        $upstreams = [];
        foreach ($this->domainsFor($server, $dedicated) as $domain) {
            $app = $domain->application;
            $name = self::routerName($domain);
            if ($up = self::upstream($domain)) {
                $service = $name.'-upstream';
                $upstreams[$service] = ['loadBalancer' => ['passHostHeader' => true, 'servers' => [['url' => $up['url']]]]];
            } else {
                $service = 'app-'.preg_replace('/[^a-z0-9-]/', '-', strtolower($app->name)).$suffix;
            }
            $base = ltrim($domain->name, '*.');
            if ($domain->wildcard) {
                $rule = 'HostRegexp(`^[a-z0-9-]+\\.'.str_replace('.', '\\.', $base).'$`) || Host(`'.$base.'`)';
                $tlsDomains = [['main' => $base, 'sans' => ['*.'.$base]]];
            } else {
                $hosts = $domain->www_redirect ? [$domain->name, 'www.'.$domain->name] : [$domain->name];
                $rule = implode(' || ', array_map(fn ($h) => "Host(`{$h}`)", $hosts));
                $tlsDomains = [['main' => $domain->name] + ($domain->www_redirect ? ['sans' => ['www.'.$domain->name]] : [])];
            }
            $routers[$name] = [
                'rule' => $rule, 'entryPoints' => [config('platform.traefik.entrypoint')], 'service' => $service,
                'tls' => ['certResolver' => $this->resolverFor($domain), 'domains' => $tlsDomains],
            ];
            if ($domain->www_redirect) {
                $middlewares[$name.'-www'] = ['redirectRegex' => ['regex' => '^https?://www\\.'.preg_quote($domain->name).'/(.*)', 'replacement' => "https://{$domain->name}/\${1}", 'permanent' => true]];
                $routers[$name]['middlewares'] = [$name.'-www'];
            }
            // FW-001: firewall rules for this domain. Path-scoped rules need
            // their own higher-priority router, since a middleware cannot match
            // a path; site-wide ones attach to the domain's router.
            $fw = $this->firewall->renderFor($domain, $name, $service, $rule);
            // IP access first: a blocked or non-allowed address never reaches a rate limit.
            $access = $this->firewall->accessFor($domain, $name, $service, $rule, $routers[$name]['tls'] ?? null);
            $middlewares += $access['middlewares'];
            $routers += $access['routers'];
            $fw['site'] = array_merge($access['site'], $fw['site']);
            if ($access['site']) {
                foreach (array_keys($fw['routers']) as $pr) {
                    $fw['routers'][$pr]['middlewares'] = array_merge($access['site'], $fw['routers'][$pr]['middlewares'] ?? []);
                }
            }
            $middlewares += $fw['middlewares'];
            $fw['routers'] && $routers += $fw['routers'];
            if ($fw['site']) {
                $routers[$name]['middlewares'] = array_merge($routers[$name]['middlewares'] ?? [], $fw['site']);
            }
            // Rate-limit exemptions: exempt IPs and paths (MCP) get a router above the domain's own and its
            // path rules, with every middleware except the rate limits. Locks (99000) and IP blocks (900000)
            // still sit above it, and CrowdSec / WAF are added to it below like any of the domain's routers.
            $limits = array_values(array_filter(array_keys($fw['middlewares']), fn ($m) => isset($fw['middlewares'][$m]['rateLimit'])));
            if ($limits && ($clause = FirewallConfigService::exemptClause($this->firewall->exemptFor($domain)))) {
                $keep = array_values(array_diff($routers[$name]['middlewares'] ?? [], $limits));
                $routers[$name.'-nolimit'] = array_filter([
                    'rule' => '('.$rule.') && ('.$clause.')',
                    'entryPoints' => [config('platform.traefik.entrypoint')], 'service' => $service,
                    'priority' => 50000, 'middlewares' => $keep ?: null, 'tls' => $routers[$name]['tls'] ?? null,
                ]);
                $fw['routers'][$name.'-nolimit'] = $routers[$name.'-nolimit'];
            }
            // FW-001 via CrowdSec: the bouncer runs first on the domain's router and on
            // every path router, so a banned IP never reaches a rate limit or the app.
            if (CrowdSecConfigService::enabled() && ($org = \App\Models\Organization::find($domain->organization_id))) {
                $bouncer = CrowdSecConfigService::middlewareName($org->id);
                $middlewares[$bouncer] ??= $this->crowdsec->middleware($org);
                foreach (array_merge([$name], array_keys($fw['routers'])) as $r) {
                    $routers[$r]['middlewares'] = array_values(array_unique(array_merge([$bouncer], $routers[$r]['middlewares'] ?? [])));
                }
            }
        }
        // AV-9: the WAF runs after the CrowdSec bouncer, so banned sources never cost a rule evaluation.
        foreach ($this->domainsFor($server, $dedicated) as $domain) {
            $waf = self::wafMiddleware($domain);
            if (! $waf) {
                continue;
            }
            $name = self::routerName($domain);
            $middlewares[$name.'-waf'] = $waf;
            foreach (array_keys($routers) as $r) {
                if ($r === $name || str_starts_with($r, $name.'-')) {
                    $mw = $routers[$r]['middlewares'] ?? [];
                    $at = (CrowdSecConfigService::enabled() && $mw && str_starts_with($mw[0], 'dmp-crowdsec-')) ? 1 : 0;
                    array_splice($mw, $at, 0, [$name.'-waf']);
                    $routers[$r]['middlewares'] = array_values(array_unique($mw));
                }
            }
        }
        // SCL-6/7: copies on other servers and canaries need a file-provider service in front of the app.
        [$services, $swap, $dead] = $this->scalingServices($this->domainsFor($server, $dedicated)->pluck('application')->filter()->unique('id'), $server);
        $services += $upstreams;
        // XNODE-3: a remote app on a node with no public IP has nowhere to send traffic; drop its
        // routers rather than publish them pointing at a container name that cannot resolve.
        foreach ($routers as $r => $router) {
            if (in_array($router['service'] ?? null, $dead, true)) {
                unset($routers[$r]);
            }
        }
        foreach ($routers as $r => $router) {
            if (isset($router['service'], $swap[$router['service']])) {
                $routers[$r]['service'] = $swap[$router['service']];
            }
        }
        // PUB-1..4: maintenance, suspended, expired and welcome pages take over a domain; down apps get the busy page.
        $pages = app(PublicPagesService::class);
        [$pageRouters, $pageMiddlewares, $pageServices] = $pages->traefik($this->domainsFor($server, $dedicated)->concat($pages->domains()), $routers);
        $routers = array_replace($routers, $pageRouters);
        $middlewares += $pageMiddlewares;
        // Empty unless the pages service has to be declared here rather than
        // discovered by Traefik's docker provider.
        $services += $pageServices;
        // EDGE-SCAN: bots probing enterprise domains for /.env, /.git, wp-login.php and the like
        // are answered 403 by the edge itself instead of costing the app node a request. Edges
        // only, so panel-01's render is unchanged.
        if (self::isEdge($server) && ($block = self::scannerPathRule())) {
            foreach ($this->domainsFor($server, $dedicated) as $domain) {
                $name = self::routerName($domain);
                if (! self::isEnterpriseDomain($domain) || ! isset($routers[$name]['service'], $routers[$name]['rule'])) {
                    continue;
                }
                $middlewares[self::SCANNER_DENY] ??= ['ipAllowList' => ['sourceRange' => ['127.0.0.1/32']]];
                $routers[$name.'-scanners'] = array_filter([
                    'rule' => '('.$routers[$name]['rule'].') && '.$block,
                    'entryPoints' => $routers[$name]['entryPoints'] ?? [config('platform.traefik.entrypoint')],
                    'service' => $routers[$name]['service'], 'priority' => self::SCANNER_PRIORITY,
                    'middlewares' => [self::SCANNER_DENY], 'tls' => $routers[$name]['tls'] ?? null,
                ]);
            }
        }
        // CF-PROXY: a domain proxied by the customer's Cloudflare gets a router for the panel's
        // check path, above everything else (the scanner block included), so the panel can prove a
        // request goes through Cloudflare to us and spot a Flexible redirect loop. Only that one
        // path, rewritten to the panel hook, which answers an HMAC and nothing else.
        if (config('platform.domains.proxy_probe', true)) {
            foreach ($this->domainsFor($server, $dedicated) as $domain) {
                $name = self::routerName($domain);
                if ($domain->dns_mode !== 'proxied' || ! isset($routers[$name]['service'], $routers[$name]['rule'])) {
                    continue;
                }
                $middlewares[self::PROXY_CHECK_REWRITE] ??= ['replacePathRegex' => ['regex' => '^/\\.well-known/livezen-check/([A-Za-z0-9]{16,64})$', 'replacement' => '/api/v1/hooks/livezen-check/${1}']];
                $bouncer = collect($routers[$name]['middlewares'] ?? [])->first(fn ($m) => str_starts_with($m, 'dmp-crowdsec-'));
                $routers[$name.'-livezen-check'] = array_filter([
                    'rule' => '('.$routers[$name]['rule'].') && PathPrefix(`/.well-known/livezen-check/`)',
                    'entryPoints' => $routers[$name]['entryPoints'] ?? [config('platform.traefik.entrypoint')],
                    'service' => FirewallConfigService::PANEL_PAGES_SERVICE, 'priority' => self::PROXY_CHECK_PRIORITY,
                    'middlewares' => array_values(array_filter([$bouncer, self::PROXY_CHECK_REWRITE])), 'tls' => $routers[$name]['tls'] ?? null,
                ]);
            }
        }
        // Traefik rejects an empty routers map ("routers cannot be a standalone
        // element") and drops the whole file-provider configuration when it sees
        // one - taking every other site on the ingress down with it. With nothing
        // to route, emit no dynamic section at all.
        if (! $routers && ! $middlewares) {
            return [];
        }

        $http = ['routers' => (object) $routers];
        $panel = ['loadBalancer' => ['passHostHeader' => false, 'servers' => [['url' => rtrim((string) config('app.url'), '/')]]]];
        if (collect($routers)->contains(fn ($r) => ($r['service'] ?? null) === 'dmp-panel-wake')) {
            $services['dmp-panel-wake'] = $panel;
        }
        // Locked apps' maintenance pages: a takeover router or an errors middleware names this service.
        $pagesSvc = FirewallConfigService::PANEL_PAGES_SERVICE;
        if (collect($routers)->contains(fn ($r) => ($r['service'] ?? null) === $pagesSvc)
            || collect($middlewares)->contains(fn ($m) => ($m['errors']['service'] ?? null) === $pagesSvc)) {
            $services[$pagesSvc] = $panel;
        }
        if ($services) {
            $http['services'] = $services;
        }
        if ($middlewares) {
            $http['middlewares'] = $middlewares;
        }
        if ($this->transports) {
            ksort($this->transports);
            $http['serversTransports'] = $this->transports;
        }

        return ['http' => $http];
    }

    /**
     * SCL-6: an app with copies on other servers gets `<app>-pool` (every copy's URL,
     * health-checked, optionally sticky). SCL-7: a running canary gets `<app>-split`,
     * a weighted service over the live app and `<app>-canary`.
     *
     * @return array{0: array, 1: array<string,string>} services, and router service → replacement
     */
    private function scalingServices(Collection $apps, ?Server $ingress = null): array
    {
        $this->unroutable = [];
        $this->transports = [];
        $dead = [];
        $scaling = app(ScalingService::class);
        $suffix = config('platform.traefik.docker_service_suffix');
        $services = [];
        $swap = [];
        foreach ($apps as $app) {
            $base = 'app-'.preg_replace('/[^a-z0-9-]/', '-', strtolower($app->name));
            $s = ScalingService::settings($app);
            $live = $base.$suffix;
            if ($urls = $scaling->pool($app)) {
                $lb = ['servers' => array_map(fn ($u) => ['url' => $u], $urls), 'healthCheck' => ['path' => (string) $s['health']['path'], 'interval' => (int) $s['health']['interval'].'s', 'timeout' => (int) $s['health']['timeout'].'s']];
                if ($s['sticky']) {
                    $lb['sticky'] = ['cookie' => ['name' => 'ws_affinity', 'secure' => true, 'httpOnly' => true]];
                }
                if (($s['strategy'] ?? 'round_robin') === 'least_connections') {
                    $lb['strategy'] = 'p2c';
                }
                $services[$base.'-pool'] = ['loadBalancer' => $lb];
                $live = $base.'-pool';
            }
            // Without a docker provider there is nothing to turn the app's container labels
            // into `<app>@docker`, so the service its routers name has to be declared here or
            // Traefik drops every one of them. A pool already replaced it, so only the plain
            // case needs it.
            // A pool (SCL-6) already routes remote copies via mesh_ip:hostPort.
            $remote = $ingress && $app->server_id !== $ingress->id && $live === $base.$suffix;
            if ($remote) {
                // XNODE-3: the docker provider cannot see another node's containers either,
                // so a remote app always gets a file service at its node's public IP.
                if (! ($lb = $this->appService($app, '', $ingress))) {
                    $dead[] = $base.$suffix;

                    continue;
                }
                $services[$base] = $lb;
                if ($suffix === '@docker') {
                    $swap[$base.$suffix] = $base;
                }
            } elseif ($suffix !== '@docker' && $live === $base.$suffix && $lb = $this->appService($app)) {
                $services[$base] = $lb;
            }
            if (! empty($s['canary']['image'])) {
                $w = max(0, min(100, (int) $s['canary']['weight']));
                if ($remote) {
                    // A canary publishes no host port of its own: keep serving the live release.
                    $this->unroutable[$app->id] ??= "{$app->name}: canary on another node is not reachable from the ingress";
                } elseif ($suffix !== '@docker' && $lb = $this->appService($app, '-canary')) {
                    $services[$base.'-canary'] = $lb;
                }
                if (! $remote) {
                    $services[$base.'-split'] = ['weighted' => ['services' => [['name' => $live, 'weight' => 100 - $w], ['name' => $base.'-canary'.$suffix, 'weight' => $w]]]];
                    $live = $base.'-split';
                }
            }
            if ($live !== $base.$suffix) {
                $swap[$base.$suffix] = $live;
            }
        }

        return [$services, $swap, $dead];
    }

    /** @var array<string,array> XNODE-3b: serversTransports the last render's services name. */
    private array $transports = [];

    /** @var array<string,string> XNODE-1: app id → why its domains were left out of the last render. */
    private array $unroutable = [];

    /** XNODE-3: apps the last render could not route (remote node without a public IP, TLS asked but missing). */
    public function unroutable(): array
    {
        return $this->unroutable;
    }

    /**
     * The app's own containers on its own server as a file-provider load balancer, for an
     * ingress with no docker provider. Replicas on that server are all listed, as the docker
     * provider would have done from their shared label; copies on other servers belong to
     * `<app>-pool` instead. Falls back to the name the panel gives the container when the
     * inventory has not reported one yet, so a fresh app still routes.
     */
    private function appService(Application $app, string $part = '', ?Server $ingress = null): ?array
    {
        $port = Release::find($app->current_release_id)?->config['port'] ?? $app->port;
        if (! $port) {
            return null;
        }
        if ($ingress && $app->server_id !== $ingress->id) {
            // XNODE-3: another node's container, reached at that node's public IP on the host port
            // it publishes for this app (filtered there to the ingress IPs by edge.ports).
            $home = Server::allTenants()->find($app->server_id);
            $why = ! $home ? 'its server is unknown' : (! $home->ip ? "its server {$home->name} has no public IP" : null);
            $tls = app(EdgeTlsService::class);
            $https = ! $why && EdgeRoutingService::tlsEnabled() && $tls->live($app);
            if (! $why && EdgeRoutingService::tlsEnabled() && ! $https && ! $tls->plainStillPublished($app)) {
                // XNODE-3b: no confirmed terminator yet and no plain port to fall back on.
                $why = "waiting for ws-edge-tls on {$home->name}";
            }
            if ($why) {
                $this->unroutable[$app->id] = "{$app->name}: {$why}";
                \Illuminate\Support\Facades\Log::warning("Traefik: not routing {$app->name} from {$ingress->name}: {$why}.");

                return null;
            }
            if ($https) {
                // XNODE-3b: the node's terminator, verified against the panel CA by serverName.
                $this->transports[EdgeTlsService::transportName($home)] = $tls->transport($home);
                $url = "https://{$home->ip}:".app(EdgeRoutingService::class)->tlsPort($app);
            } else {
                // Flag off, or (migration) on but the terminator is not confirmed yet while the
                // container still publishes the filtered plain port.
                $url = "http://{$home->ip}:".app(EdgeRoutingService::class)->port($app);
            }
            $lb = [
                'servers' => [['url' => $url]],
                // A dead backend is marked down instead of answering every request with a timeout.
                'healthCheck' => [
                    'path' => (string) config('platform.edge.health_path', '/'),
                    'interval' => (string) config('platform.edge.health_interval', '10s'),
                    'timeout' => (string) config('platform.edge.health_timeout', '3s'),
                ],
            ];
            if ($https) {
                $lb['serversTransport'] = EdgeTlsService::transportName($home);
            }

            return ['loadBalancer' => $lb];
        }
        $names = Container::allTenants()->where('application_id', $app->id)
            ->where('server_id', $app->server_id)
            ->whereNotIn('state', ['removing', 'removed'])
            ->orderBy('name')   // stable order: an unchanged app must not rewrite the proxy config
            ->pluck('name')
            ->filter(fn ($n) => str_ends_with((string) $n, '-canary') === ($part === '-canary'))
            ->values();
        if ($names->isEmpty()) {
            $names = collect([$app->containerName().$part]);
        }

        return ['loadBalancer' => ['servers' => $names->map(fn ($n) => ['url' => "http://{$n}:{$port}"])->all()]];
    }

    public function yaml(Server $server, bool $dedicated = true): string
    {
        $config = $this->render($server, $dedicated);
        $header = "# Managed by Docker Manager Portal (proxy.config). Do not edit.\n";

        return $config === [] ? $header : $header.Yaml::dump(json_decode(json_encode($config), true), 8, 2);
    }

    /** DNS-01 credentials from encrypted secrets, as {VAR: value} for *_FILE files on the ingress. */
    public function dnsSecrets(): array
    {
        $out = [];
        // DNS-013: domains without their own token use the credentials of the zone that holds them.
        // Lego reads one set of variables per provider, so a token given on a domain wins.
        foreach (Domain::allTenants()->where('challenge', 'dns-01')->whereNull('dns_secret_id')->get() as $domain) {
            // ACME-DLG: a delegated domain uses the delegation zone's token (lego follows the CNAME there).
            $zone = DnsZone::forDomain($domain->name, $domain->organization_id) ?? AcmeDelegation::zoneFor($domain);
            $c = $zone?->provider?->credentials ?? [];
            $out += match ($zone?->provider?->type) {
                'cloudflare' => ['CF_DNS_API_TOKEN' => (string) ($c['token'] ?? '')],
                'powerdns' => ['PDNS_API_URL' => (string) ($c['api_url'] ?? ''), 'PDNS_API_KEY' => (string) ($c['api_key'] ?? ''), 'PDNS_SERVER_NAME' => (string) ($c['server_id'] ?? 'localhost')],
                default => [],
            };
        }
        foreach (Domain::allTenants()->where('challenge', 'dns-01')->whereNotNull('dns_secret_id')->get() as $domain) {
            $secret = Secret::allTenants()->find($domain->dns_secret_id);
            $vars = self::DNS_PROVIDERS[$domain->dns_provider ?: 'cloudflare'] ?? [];
            if (! $secret || ! $vars) {
                continue;
            }
            $values = count($vars) > 1 ? (json_decode($secret->value, true) ?: []) : [$vars[0] => $secret->value];
            foreach ($vars as $var) {
                if (isset($values[$var])) {
                    $explicit[$var] = (string) $values[$var];
                }
            }
        }

        return ($explicit ?? []) + $out;
    }

    /** Whether ingress is dedicated (configured or tagged servers) rather than each app server's own Traefik. */
    private static function dedicated(): bool
    {
        return (bool) config('platform.traefik.ingress_server_ids') || Server::allTenants()->get()->contains(fn ($s) => in_array('ingress', $s->tags ?? [], true) || self::isEdge($s));
    }

    /** Pushes the rendered config to every ingress server whose content changed. Returns commands queued. */
    public function push(bool $force = false): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $dedicated = self::dedicated();
        $secrets = $this->dnsSecrets();
        $count = 0;
        foreach ($this->ingressServers() as $server) {
            $files = [config('platform.traefik.file_name') => $this->yaml($server, $dedicated)];
            $cs = CrowdSecConfigService::enabled() ? $this->crowdsec->render($this->domainsFor($server, $dedicated)) : null;
            $pages = $cs !== null ? app(PublicPagesService::class)->bouncerPages() : null;
            $hash = hash('sha256', json_encode([$files, $secrets, $cs, $pages]));
            $key = 'traefik-config:'.$server->id;
            if (! $force && Cache::get($key) === $hash) {
                continue;
            }
            $this->bus->dispatch($server, 'proxy.config', array_filter(['files' => $files, 'prune_prefix' => 'dmp-', 'secrets' => $secrets ? (object) $secrets : null, 'pages' => $pages]));
            if ($cs !== null) {
                $this->bus->dispatch($server, 'crowdsec.apply', ['scenarios' => (object) $cs['scenarios'], 'profiles' => $cs['profiles'], 'whitelist' => $cs['whitelist']]);
            }
            Cache::put($key, $hash, now()->addDays(30));
            Cache::forever('traefik-config:servers', array_values(array_unique(array_merge(Cache::get('traefik-config:servers', []), [$server->id]))));
            $count++;
        }
        // XNODE-3: keep the app nodes' host-port filters in step with the ingress set.
        if ($dedicated) {
            app(EdgeRoutingService::class)->syncAll();
            // XNODE-3b: and the app nodes' TLS terminators with their routed apps.
            app(EdgeTlsService::class)->syncAll();
        }

        return $count;
    }

    /** Queues proxy.certs on every ingress server (scheduled). */
    public function syncCertificates(): int
    {
        $count = 0;
        foreach ($this->ingressServers() as $server) {
            $job = $this->jobs->create('proxy.certs', ['read_acme'], null, [], null, $server->organization_id);
            $this->bus->dispatch($server, 'proxy.certs', [], $job);
            $count++;
        }

        return $count;
    }

    public function onCommandFinished(AgentCommand $command, Job $job): void
    {
        if ($command->status !== 'succeeded') {
            $this->jobs->fail($job, $command->message ?: 'Reading acme.json failed', 'read_acme');

            return;
        }
        $updated = $this->applyCertificates($command->output['certificates'] ?? [], $command->server_id);
        $this->jobs->succeed($job, ['certificates' => count($command->output['certificates'] ?? []), 'updated' => $updated]);
    }

    /**
     * Matches acme.json entries to domains and records expiry (no key material ever arrives here).
     *
     * Every ingress orders and holds its own certificate, so the two enterprise edges report
     * different certificates for the same domain (expiries seconds apart). One row stands for the
     * domain's certificate set: `observations` keeps what each ingress holds, `expires_at` is the
     * earliest of them, and a new row is written only when an ingress's certificate is renewed
     * (a later expiry than the one it held). An ingress that no longer routes the domain (an old
     * copy left in panel-01's acme.json after the domain moved to the edges) is ignored.
     *
     * @return int rows created or whose expiry changed
     */
    public function applyCertificates(array $certs, ?string $serverId = null): int
    {
        // One certificate per domain per report: the newest among the entries naming it (a
        // domain may sit in several resolvers' stores, or under its own and a wildcard name).
        $best = [];
        foreach ($certs as $cert) {
            if (empty($cert['domain']) || empty($cert['not_after'])) {
                continue;
            }
            $names = array_merge([$cert['domain']], $cert['sans'] ?? []);
            $domains = Domain::allTenants()->whereIn('name', array_merge($names, array_map(fn ($n) => '*.'.ltrim($n, '*.'), $names)))->get();
            foreach ($domains as $domain) {
                $expires = Carbon::parse($cert['not_after']);
                if (! isset($best[$domain->id]) || $expires->gt($best[$domain->id][2])) {
                    $best[$domain->id] = [$domain, $cert + ['_names' => $names], $expires];
                }
            }
        }
        $routedBy = $serverId && $best ? $this->routedBy() : [];
        $key = $serverId ?? 'ingress';
        $updated = 0;
        foreach ($best as [$domain, $cert, $expires]) {
            $servers = $routedBy[$domain->id] ?? null;
            if ($servers !== null && ! in_array($serverId, $servers, true)) {
                continue;   // a stale copy on an ingress that does not serve this domain
            }
            app(Tenant::class)->as($domain->organization_id, function () use ($domain, $cert, $expires, $key, $servers, &$updated) {
                $names = $cert['_names'];
                // Renewal normally happens 30 days out; one still this close has not renewed.
                if ($expires->isFuture() && now()->diffInDays($expires) <= 14) {
                    app(EmailTemplateService::class)->notifyOrganization($domain->organization_id, 'certificate_expiring', [
                        'domain' => $domain->name, 'days' => (string) (int) now()->diffInDays($expires),
                        'reason' => 'Automatic renewal has not replaced it yet. Check that DNS still points at the platform.',
                    ], $domain->id, 1440);
                }
                $seen = [
                    'fingerprint' => (string) ($cert['fingerprint'] ?? sha1(json_encode([$cert['not_before'] ?? null, $cert['not_after'], $cert['issuer'] ?? null]))),
                    'not_before' => isset($cert['not_before']) ? Carbon::parse($cert['not_before'])->toIso8601ZuluString() : null,
                    'not_after' => $expires->toIso8601ZuluString(),
                    'seen_at' => now()->toIso8601ZuluString(),
                ];
                $current = Certificate::where('domain_id', $domain->id)->whereIn('status', ['active', 'expired'])->latest()->first();
                // The "issuing" placeholder is superseded by any real certificate.
                Certificate::where('domain_id', $domain->id)->where('status', 'issuing')->delete();
                $observed = $current ? $this->liveObservations((array) ($current->observations ?? []), $key, $servers) : [];
                $renewed = ! $current || $this->isRenewal($current, $observed, $key, $seen, $expires);
                $observed[$key] = $seen;
                $attrs = $this->certificateAttributes($observed) + [
                    'issuer' => $cert['issuer'] ?? $current?->issuer ?? 'letsencrypt',
                    'names' => $names, 'resolver' => $cert['resolver'] ?? $current?->resolver, 'checked_at' => now(),
                ];
                if ($renewed) {
                    Certificate::where('domain_id', $domain->id)->whereIn('status', ['active', 'expired'])->update(['status' => 'replaced']);
                    Certificate::create(['domain_id' => $domain->id] + $attrs);
                    $updated++;
                } else {
                    if (! $current->expires_at?->equalTo($attrs['expires_at'])) {
                        $updated++;
                    }
                    $current->update($attrs);
                }
                $https = $attrs['status'] === 'expired' ? 'failed' : 'active';
                if ($domain->https_status !== $https) {
                    $domain->update(['https_status' => $https]);
                }
            });
        }

        return $updated;
    }

    /** Domain id => the ingress server ids whose rendered config routes it. */
    private function routedBy(): array
    {
        $dedicated = self::dedicated();
        $map = [];
        foreach ($this->ingressServers() as $server) {
            foreach ($this->domainsFor($server, $dedicated) as $domain) {
                $map[$domain->id][] = $server->id;
            }
        }

        return $map;
    }

    /** A row's observations minus ingresses that stopped routing the domain or went quiet. */
    private function liveObservations(array $observed, string $key, ?array $servers): array
    {
        $stale = now()->subHours(max(1, (int) config('platform.traefik.cert_observation_stale_hours', 72)));

        return array_filter($observed, fn ($o, $k) => $k === $key || (
            is_array($o) && ! empty($o['not_after']) && ($servers === null || in_array($k, $servers, true))
            && ! empty($o['seen_at']) && Carbon::parse($o['seen_at'])->gte($stale)
        ), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether this report is a new certificate rather than one the row already stands for: the
     * ingress held a different one that expired earlier. An ingress reporting for the first time
     * joins the row while other ingresses' copies are on it. A row with no live observations (one
     * written before they existed, or every ingress quiet) counts as the same certificate when the
     * expiry is at most a day later (the edges' copies are seconds apart), so the first sync after
     * the upgrade adopts the active row instead of adding one.
     */
    private function isRenewal(Certificate $current, array $observed, string $key, array $seen, Carbon $expires): bool
    {
        if ($before = $observed[$key] ?? null) {
            return $before['fingerprint'] !== $seen['fingerprint'] && Carbon::parse($before['not_after'])->lt($expires);
        }
        if ($observed) {
            return false;
        }

        return ! $current->expires_at || $current->expires_at->copy()->addDay()->lt($expires);
    }

    /** expires_at / issued_at / status from the earliest-expiring certificate any ingress holds. */
    private function certificateAttributes(array $observed): array
    {
        $first = collect($observed)->sortBy(fn ($o) => $o['not_after'])->first();
        $expires = Carbon::parse($first['not_after']);

        return [
            'observations' => $observed, 'expires_at' => $expires,
            'issued_at' => $first['not_before'] ? Carbon::parse($first['not_before']) : null,
            'status' => $expires->isPast() ? 'expired' : 'active',
        ];
    }
}
