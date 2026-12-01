<?php

namespace Tests\Feature;

use App\Contracts\DnsResolver;
use App\Contracts\DomainProbe;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\DnsProviderAccount;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\Organization;
use App\Models\Server;
use App\Services\AcmeDelegation;
use App\Services\CloudflareProxyCheck;
use App\Services\CrowdSecConfigService;
use App\Services\DnsValidationService;
use App\Services\DomainService;
use App\Services\TraefikConfigService;
use App\Support\CloudflareIps;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * CF-PROXY + DNS-GRACE, from onesource.pmm.lk (2026-11-30): the customer turned the Cloudflare
 * proxy on for their manual-DNS record, the check saw Cloudflare's addresses instead of the
 * edges', set the domain pending, and its router vanished although the certificate was valid.
 *
 * A proxied record now verifies when the ownership TXT proves control, and a live domain keeps its
 * router through a failing check until a grace runs out.
 */
class ProxiedCustomDomainTest extends TestCase
{
    private const EDGES = ['51.254.220.203', '51.254.213.183'];

    private const CF = ['104.21.32.1', '172.67.140.2'];

    private Organization $org;

    private string $token;

    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        [, $platform] = $this->org();
        $provider = DnsProviderAccount::allTenants()->create(['organization_id' => $platform->id, 'name' => 'CF', 'type' => 'cloudflare', 'credentials' => ['token' => 'platform-zone-token']]);
        DnsZone::allTenants()->create(['organization_id' => $platform->id, 'dns_provider_id' => $provider->id, 'name' => 'worksuite.lk', 'remote_id' => 'z1', 'status' => 'active']);
        config(['platform.acme_delegation_zone' => 'worksuite.lk', 'platform.drivers.certificates' => 'traefik']);
        [, $this->org, $this->token] = $this->org();
        $this->node = $this->server($this->org, ['name' => 'node-05', 'ip' => '203.0.113.5']);
        $this->server($this->org, ['name' => 'frontdoor-01', 'ip' => self::EDGES[0], 'tags' => ['ingress', 'enterprise-edge']]);
        $this->server($this->org, ['name' => 'frontdoor-02', 'ip' => self::EDGES[1], 'tags' => ['ingress', 'enterprise-edge']]);
    }

    /** A manual-DNS domain of an Enterprise app on the edges, like onesource.pmm.lk. */
    private function domain(string $name = 'onesource.pmm.test', bool $enterprise = true, bool $ownership = true): Domain
    {
        $app = app(Tenant::class)->as($this->org->id, fn () => Application::create(['name' => 'a'.substr(md5($name), 0, 8), 'kind' => 'customer', 'source_type' => 'image', 'image' => 'nginx',
            'server_id' => $this->node->id, 'port' => 8080, 'source' => $enterprise ? ['enterprise_deployment_id' => 'dep-1'] : []]));
        $id = $this->api($this->token)->postJson('/api/v1/domains', ['name' => $name, 'application_id' => $app->id, 'target_port' => 8080])->assertCreated()->json('data.id');
        if ($ownership) {
            Domain::allTenants()->whereKey($id)->update(['dns_method' => 'manual', 'ownership_token' => 'tok'.substr(md5($name), 0, 8)]);
        }

        return Domain::allTenants()->findOrFail($id);
    }

    private function dns(): \App\Drivers\FakeDnsResolver
    {
        return app(DnsResolver::class);
    }

    private function probe(): \App\Drivers\FakeDomainProbe
    {
        return app(DomainProbe::class);
    }

    /** Ownership TXT and delegation CNAME in place; A records as given. */
    private function publish(Domain $d, array $a, bool $txt = true): void
    {
        $this->dns()->set($d->name, 'A', $a);
        $this->dns()->set('_livezen-verify.'.$d->name, 'TXT', $txt && $d->ownership_token ? ['livezen-verify='.$d->ownership_token] : []);
        $this->dns()->set(AcmeDelegation::recordName($d), 'CNAME', [AcmeDelegation::target($d).'.']);
    }

    private function verify(Domain $d, bool $probe = false): array
    {
        return app(Tenant::class)->as($d->organization_id, fn () => app(DomainService::class)->verify($d->fresh(), $probe));
    }

    private function edgeRouters(): array
    {
        $edge = Server::allTenants()->where('name', 'frontdoor-01')->first();

        return Yaml::parse(app(TraefikConfigService::class)->yaml($edge))['http']['routers'] ?? [];
    }

    private function audits(string $action): int
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', $action)->count();
    }

    // ---- verification ----

    public function test_a_proxied_record_verifies_when_the_ownership_txt_proves_control(): void
    {
        $d = $this->domain();
        $this->publish($d, self::CF);

        $out = $this->verify($d);

        $this->assertSame('verified', $out['dns_status']);
        $this->assertSame('proxied', $out['dns_mode']);
        $routing = collect($out['records'])->where('type', 'A')->pluck('status')->unique()->all();
        $this->assertSame(['proxied'], $routing, 'each edge record shows as proxied, not missing');
        $this->assertSame('proxied', $d->fresh()->dns_mode);
        $api = app(DomainService::class)->toApi($d->fresh());
        $this->assertSame('proxied', $api['dns_mode']);
        $this->assertSame(['proxied'], collect($api['records'])->where('type', 'A')->pluck('status')->unique()->values()->all());
    }

    public function test_domainsFor_routes_a_proxied_verified_domain_with_the_check_path_above_everything(): void
    {
        $d = $this->domain();
        $this->publish($d, self::CF);
        $this->verify($d);

        $routers = $this->edgeRouters();
        $this->assertArrayHasKey('dmp-onesource-pmm-test', $routers, 'the router is back');
        $check = $routers['dmp-onesource-pmm-test-livezen-check'];
        $this->assertSame('(Host(`onesource.pmm.test`)) && PathPrefix(`/.well-known/livezen-check/`)', $check['rule']);
        $this->assertSame(TraefikConfigService::PROXY_CHECK_PRIORITY, $check['priority']);
        $this->assertGreaterThan(TraefikConfigService::SCANNER_PRIORITY, $check['priority']);
        $this->assertSame(\App\Services\FirewallConfigService::PANEL_PAGES_SERVICE, $check['service']);
        $this->assertContains(TraefikConfigService::PROXY_CHECK_REWRITE, $check['middlewares']);
        $this->assertSame('le-dns-cloudflare', $check['tls']['certResolver']);

        $edge = Server::allTenants()->where('name', 'frontdoor-01')->first();
        $http = Yaml::parse(app(TraefikConfigService::class)->yaml($edge))['http'];
        $this->assertSame('/api/v1/hooks/livezen-check/${1}', $http['middlewares'][TraefikConfigService::PROXY_CHECK_REWRITE]['replacePathRegex']['replacement']);
        $this->assertArrayHasKey(\App\Services\FirewallConfigService::PANEL_PAGES_SERVICE, $http['services']);

        config(['platform.domains.proxy_probe' => false]);
        $this->assertArrayNotHasKey('dmp-onesource-pmm-test-livezen-check', $this->edgeRouters());
    }

    public function test_a_proxied_record_without_the_ownership_txt_stays_pending(): void
    {
        $d = $this->domain();
        $this->publish($d, self::CF, txt: false);

        $this->assertSame('pending', $this->verify($d)['dns_status']);
        $this->assertSame('pending', $this->verify($d)['dns_status'], 'and keeps doing so');
        $this->assertSame('proxied', $d->fresh()->dns_mode, 'the tab can still say it is proxied');
        $this->assertArrayNotHasKey('dmp-onesource-pmm-test', $this->edgeRouters());

        // A TXT with the wrong value proves nothing either.
        $this->dns()->set('_livezen-verify.'.$d->name, 'TXT', ['livezen-verify=someone-else']);
        $this->assertSame('pending', $this->verify($d)['dns_status']);
    }

    public function test_a_domain_without_an_ownership_token_is_proven_by_its_delegation_cname(): void
    {
        $d = $this->domain('legacy.pmm.test', ownership: false);
        $this->assertSame('dns-01', $d->challenge);
        $this->publish($d, self::CF);
        $this->assertSame('verified', $this->verify($d)['dns_status']);

        $other = $this->domain('nocname.pmm.test', ownership: false);
        $this->dns()->set($other->name, 'A', self::CF);
        $this->assertSame('pending', $this->verify($other)['dns_status'], 'neither TXT nor CNAME: nothing proves control');
    }

    public function test_http01_without_a_certificate_stays_held_back_behind_the_proxy(): void
    {
        // Not Enterprise: HTTP-01 on the ingress, whose address is the node's.
        $d = $this->domain('shop.example.test', enterprise: false);
        $this->assertSame('http-01', $d->challenge);
        $this->dns()->set($d->name, 'A', self::CF);
        $this->dns()->set('_livezen-verify.'.$d->name, 'TXT', ['livezen-verify='.$d->ownership_token]);

        $this->assertSame('pending', $this->verify($d)['dns_status'], 'the first HTTP-01 order must not run through the proxy');
        $check = collect(app(DnsValidationService::class)->validate($d->fresh())['checks'])->firstWhere('key', 'ingress_ip');
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('DNS only (grey cloud) until HTTPS shows active', $check['message']);

        // Once a certificate is active, renewals are Traefik's business: the proxy may stay on.
        $d->update(['https_status' => 'active']);
        $this->assertSame('verified', $this->verify($d)['dns_status']);
        $this->assertSame('http-01', $d->fresh()->challenge, 'nothing about the challenge changes');
    }

    public function test_direct_mode_is_unchanged(): void
    {
        $d = $this->domain();
        $this->publish($d, self::EDGES);

        $out = $this->verify($d);
        $this->assertSame('verified', $out['dns_status']);
        $this->assertSame('direct', $out['dns_mode']);
        $this->assertSame(['verified'], collect($out['records'])->pluck('status')->unique()->values()->all());
        $this->assertArrayNotHasKey('proxy_check', $out);
        $routers = $this->edgeRouters();
        $this->assertArrayHasKey('dmp-onesource-pmm-test', $routers);
        $this->assertArrayNotHasKey('dmp-onesource-pmm-test-livezen-check', $routers, 'no check path for a direct domain');
        $this->assertSame([], $this->probe()->fetched, 'nothing is fetched for a direct domain');

        // Pointing somewhere else entirely is still pending for a domain that is not live yet.
        $new = $this->domain('new.pmm.test');
        $this->publish($new, ['198.51.100.9']);
        $this->assertSame('pending', $this->verify($new)['dns_status']);
        $this->assertNull($new->fresh()->dns_failing_since, 'no grace without a live certificate');
    }

    public function test_a_proxied_www_cname_counts_too(): void
    {
        $d = $this->domain();
        $d->update(['www_redirect' => true]);
        $this->publish($d->fresh(), self::CF);
        $this->assertSame('pending', $this->verify($d)['dns_status'], 'www does not resolve at all yet');

        $this->dns()->set('www.'.$d->name, 'A', [self::CF[1]]);   // Cloudflare flattens the proxied CNAME
        $out = $this->verify($d);
        $this->assertSame('verified', $out['dns_status']);
        $this->assertSame('proxied', collect($out['records'])->firstWhere('name', 'www.'.$d->name)['status']);
    }

    public function test_a_mixed_answer_is_not_treated_as_proxied(): void
    {
        $d = $this->domain();
        $this->publish($d, [self::CF[0], '198.51.100.9']);
        $this->assertSame('pending', $this->verify($d)['dns_status']);
        $this->assertNotSame('proxied', $d->fresh()->dns_mode);

        $this->dns()->set($d->name, 'A', self::CF);
        $this->dns()->set($d->name, 'AAAA', ['2001:db8::1']);
        $this->assertSame('pending', $this->verify($d)['dns_status'], 'an IPv6 address that is not Cloudflare\'s spoils it');

        $this->dns()->set($d->name, 'AAAA', ['2606:4700:3030::6815:2001']);
        $this->assertSame('verified', $this->verify($d)['dns_status']);
    }

    // ---- grace ----

    private function live(): Domain
    {
        $d = $this->domain();
        $this->publish($d, self::EDGES);
        $this->verify($d);
        $d->refresh()->update(['https_status' => 'active']);
        config(['platform.domains.dns_grace_hours' => 24, 'platform.domains.dns_grace_min_failures' => 3]);

        return $d->fresh();
    }

    public function test_a_flap_keeps_the_router_within_the_grace_and_recovery_clears_it(): void
    {
        $d = $this->live();
        $this->dns()->set($d->name, 'A', []);   // a resolver hiccup

        $out = $this->verify($d);
        $this->assertSame('verified', $out['dns_status'], 'kept verified, so the router stays');
        $this->assertSame(1, $out['dns_grace']['failures']);
        $this->assertNotNull($d->fresh()->dns_failing_since);
        $this->assertArrayHasKey('dmp-onesource-pmm-test', $this->edgeRouters());
        $this->assertSame(1, $this->audits('domain.dns_grace_started'));
        $this->assertSame('DNS failing (kept online)', app(\App\Services\ProjectDomainService::class)->status($d->fresh()));

        $this->travel(2)->hours();
        $this->verify($d);
        $this->assertSame(2, $d->fresh()->dns_failures);
        $this->assertSame(1, $this->audits('domain.dns_grace_started'), 'told once, not every check');

        $this->publish($d, self::EDGES);
        $out = $this->verify($d);
        $this->assertSame('verified', $out['dns_status']);
        $this->assertArrayNotHasKey('dns_grace', $out);
        $this->assertNull($d->fresh()->dns_failing_since);
        $this->assertSame(0, $d->fresh()->dns_failures);
        $this->assertSame(1, $this->audits('domain.dns_grace_recovered'));
    }

    public function test_after_the_grace_the_domain_is_dropped(): void
    {
        $d = $this->live();
        $this->publish($d, ['198.51.100.9']);   // clearly not us, not Cloudflare

        $this->verify($d);
        $this->travel(23)->hours();
        $this->verify($d);
        $this->verify($d);
        $this->assertSame('verified', $d->fresh()->dns_status, 'three failures, but the 24 h are not up');

        $this->travel(2)->hours();
        $out = $this->verify($d);
        $this->assertSame('pending', $out['dns_status']);
        $this->assertNull($d->fresh()->dns_failing_since);
        $this->assertArrayNotHasKey('dmp-onesource-pmm-test', $this->edgeRouters());
        $this->assertSame(1, $this->audits('domain.dns_grace_dropped'));
        $detail = AuditLog::query()->withoutGlobalScopes()->where('action', 'domain.dns_grace_dropped')->first()->meta['detail'] ?? '';
        $this->assertStringContainsString('resolves to 198.51.100.9', json_encode($detail));
    }

    public function test_the_grace_also_needs_enough_failed_checks(): void
    {
        $d = $this->live();
        $this->publish($d, ['198.51.100.9']);
        $this->verify($d);
        $this->travel(30)->hours();
        $this->verify($d);
        $this->assertSame('verified', $d->fresh()->dns_status, 'only 2 checks failed so far');
        $this->verify($d);
        $this->assertSame('pending', $d->fresh()->dns_status);
    }

    public function test_removing_the_ownership_txt_of_a_proxied_domain_drops_it_after_the_grace(): void
    {
        $d = $this->domain();
        $this->publish($d, self::CF);
        $this->verify($d);
        $d->refresh()->update(['https_status' => 'active']);
        config(['platform.domains.dns_grace_hours' => 24, 'platform.domains.dns_grace_min_failures' => 3]);

        $this->dns()->set('_livezen-verify.'.$d->name, 'TXT', []);
        $this->verify($d);
        $this->assertSame('verified', $d->fresh()->dns_status, 'inside the grace');
        $this->assertStringContainsString('ownership TXT record', AuditLog::query()->withoutGlobalScopes()->where('action', 'domain.dns_grace_started')->first()->meta['detail']);
        $this->verify($d);
        $this->travel(25)->hours();
        $this->verify($d);
        $this->assertSame('pending', $d->fresh()->dns_status);
    }

    public function test_grace_zero_restores_the_old_behaviour(): void
    {
        $d = $this->live();
        config(['platform.domains.dns_grace_hours' => 0]);
        $this->dns()->set($d->name, 'A', []);
        $this->assertSame('pending', $this->verify($d)['dns_status']);
    }

    public function test_the_scheduled_check_keeps_rechecking_a_domain_in_grace(): void
    {
        // Not a project domain, verified, HTTPS active: normally never re-checked.
        $d = $this->live();
        $this->assertNull($d->project_id);
        $this->dns()->set($d->name, 'A', []);
        $this->verify($d);
        $checked = $d->fresh()->dns_checked_at;

        $this->travel(5)->minutes();
        $this->artisan('domains:check-dns')->assertSuccessful();
        $this->assertTrue($d->fresh()->dns_checked_at->gt($checked));
        $this->assertSame(2, $d->fresh()->dns_failures);
    }

    // ---- the request through Cloudflare ----

    private function proxiedLive(): Domain
    {
        $d = $this->domain();
        $this->publish($d, self::CF);
        $this->verify($d);

        return $d->fresh();
    }

    public function test_the_panel_hook_answers_the_hmac_of_the_nonce(): void
    {
        $nonce = str_repeat('a1', 16);
        $this->get('/api/v1/hooks/livezen-check/'.$nonce)->assertOk()->assertSee(CloudflareProxyCheck::answer($nonce));
        $this->get('/api/v1/hooks/livezen-check/short')->assertNotFound();
        $this->assertNotSame(CloudflareProxyCheck::answer('x'), CloudflareProxyCheck::answer('y'));
    }

    public function test_a_request_through_cloudflare_that_reaches_us_is_ok(): void
    {
        $this->probe()->fetches['onesource.pmm.test'] = fn (string $url) => ['ok' => true, 'status' => 200, 'cf_ray' => '8f-CMB',
            'body' => CloudflareProxyCheck::answer(basename($url))];
        $d = $this->proxiedLive();

        $out = $this->verify($d, probe: true);
        $this->assertSame('ok', $out['proxy_check']['status']);
        $this->assertTrue($out['proxy_check']['via_cloudflare']);
        $this->assertStringContainsString('Full (strict)', $out['proxy_check']['message']);
        $this->assertStringStartsWith('https://onesource.pmm.test/.well-known/livezen-check/', end($this->probe()->fetched));

        // Not due again for 30 minutes unless forced.
        $n = count($this->probe()->fetched);
        $this->verify($d);
        $this->assertCount($n, $this->probe()->fetched);
    }

    public function test_flexible_ssl_is_detected_as_a_redirect_loop(): void
    {
        $this->probe()->fetches['onesource.pmm.test'] = fn (string $url) => ['ok' => true, 'status' => 308, 'location' => $url, 'server' => 'cloudflare'];
        $d = $this->proxiedLive();

        $res = app(DnsValidationService::class)->validate($d->fresh());
        $this->assertSame('flexible', $d->fresh()->proxy_check['status']);
        $check = collect($res['checks'])->firstWhere('key', 'cloudflare');
        $this->assertSame('fail', $check['status']);
        $this->assertSame('Flexible (redirect loop)', $check['actual']);
        $this->assertStringContainsString('Full (strict)', $check['message']);
        $this->assertSame('pass', collect($res['checks'])->firstWhere('key', 'ingress_ip')['status'], 'proxied and verified passes the address check');
        $this->assertSame('skip', collect($res['checks'])->firstWhere('key', 'propagation')['status']);
        $this->assertSame('verified', $d->fresh()->dns_status, 'the probe reports; it never takes the domain down');
        $this->assertSame(1, $this->audits('domain.cloudflare_flexible'));
        $this->assertSame(['proxied'], collect($res['records'])->where('type', 'A')->pluck('status')->unique()->values()->all());
    }

    public function test_other_answers_through_cloudflare_are_named(): void
    {
        $d = $this->proxiedLive();
        $cases = [
            [['ok' => true, 'status' => 200, 'body' => 'some other site'], 'elsewhere'],
            [['ok' => true, 'status' => 526], 'origin_tls'],
            [['ok' => true, 'status' => 522], 'origin_down'],
            [['ok' => true, 'status' => 404], 'not_routed'],
            [['ok' => true, 'status' => 301, 'location' => 'https://www.onesource.pmm.test/'], 'unexpected'],
            [['ok' => false, 'error' => 'timed out'], 'unreachable'],
        ];
        foreach ($cases as [$response, $status]) {
            $this->probe()->fetches['onesource.pmm.test'] = $response;
            $this->assertSame($status, app(CloudflareProxyCheck::class)->run($d->fresh())['status']);
        }
    }

    public function test_switching_back_to_direct_clears_the_proxy_check(): void
    {
        $this->probe()->fetches['onesource.pmm.test'] = ['ok' => true, 'status' => 308, 'location' => 'x'];
        $d = $this->proxiedLive();
        $this->verify($d, probe: true);
        $this->assertNotNull($d->fresh()->proxy_check);

        $this->publish($d, self::EDGES);
        $this->verify($d);
        $this->assertSame('direct', $d->fresh()->dns_mode);
        $this->assertNull($d->fresh()->proxy_check);
    }

    // ---- ranges and client IPs ----

    public function test_cloudflare_ranges_match_ipv4_and_ipv6(): void
    {
        CloudflareIps::forget();
        $this->assertTrue(CloudflareIps::contains('104.21.32.1'));
        $this->assertTrue(CloudflareIps::contains('2606:4700:3030::6815:2001'));
        $this->assertFalse(CloudflareIps::contains(self::EDGES[0]));
        $this->assertFalse(CloudflareIps::contains('not-an-ip'));
        $this->assertFalse(CloudflareIps::allProxied([]));
        $this->assertFalse(CloudflareIps::valid(['ipv4' => ['10.0.0.0/8'], 'ipv6' => []]));
    }

    public function test_the_refresh_command_stores_a_sane_list_and_refuses_junk(): void
    {
        @unlink(CloudflareIps::path());
        CloudflareIps::forget();
        $v4 = implode("\n", array_merge(config('platform.cloudflare.ipv4'), ['203.0.113.0/24']));
        $v6 = implode("\n", config('platform.cloudflare.ipv6'));
        $junk = false;
        Http::fake(function ($request) use (&$junk, $v4, $v6) {
            return Http::response(str_ends_with($request->url(), 'ips-v6') ? $v6 : ($junk ? '<html>oops</html>' : $v4));
        });
        try {
            $this->artisan('dns:refresh-cloudflare-ips')->assertSuccessful();
            $this->assertTrue(CloudflareIps::contains('203.0.113.7'), 'the new range is used');

            $junk = true;
            $this->artisan('dns:refresh-cloudflare-ips')->assertFailed();
            $this->assertTrue(CloudflareIps::contains('203.0.113.7'), 'junk never replaces the list in use');
        } finally {
            @unlink(CloudflareIps::path());
            CloudflareIps::forget();
        }
    }

    public function test_crowdsec_takes_the_visitor_from_cf_connecting_ip_only_when_asked(): void
    {
        config(['platform.crowdsec.enabled' => true, 'platform.crowdsec.bouncer_key' => 'k', 'platform.crowdsec.trusted_proxies' => []]);
        $svc = app(CrowdSecConfigService::class);
        $plain = $svc->middleware($this->org)['plugin'][config('platform.crowdsec.plugin')];
        $this->assertArrayNotHasKey('forwardedHeadersCustomName', $plain);
        $this->assertArrayNotHasKey('forwardedHeadersTrustedIPs', $plain);

        config(['platform.crowdsec.trust_cloudflare' => true, 'platform.crowdsec.trusted_proxies' => ['10.0.0.5']]);
        $cf = $svc->middleware($this->org)['plugin'][config('platform.crowdsec.plugin')];
        $this->assertSame('CF-Connecting-IP', $cf['forwardedHeadersCustomName']);
        $this->assertContains('10.0.0.5', $cf['forwardedHeadersTrustedIPs']);
        $this->assertContains('173.245.48.0/20', $cf['forwardedHeadersTrustedIPs']);
        $this->assertContains('2606:4700::/32', $cf['forwardedHeadersTrustedIPs']);
    }
}
