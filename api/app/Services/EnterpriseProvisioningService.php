<?php

namespace App\Services;

use App\Contracts\HandlesCommandResults;
use App\Exceptions\ApiException;
use App\Models\AgentCommand;
use App\Models\Application;
use App\Models\Container;
use App\Models\Database;
use App\Models\Domain;
use App\Models\EnterpriseDeployment;
use App\Models\EnterpriseWebhook;
use App\Models\EnvVar;
use App\Models\Job;
use App\Models\Project;
use App\Models\Secret;
use App\Models\Server;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enterprise provisioning (docs/ENTERPRISE_API.md). A deployment is a project
 * "Enterprise · <customer>" holding a managed MariaDB, a managed Redis, the
 * WorkSuite Server app (public, <slug>.<enterprise domain>, TLS) and its worker,
 * all on one node. It is built from the same database, deployment, domain and
 * container services the panel uses everywhere else; this class only orders
 * them (a step machine advanced by `enterprise:sync`) and reports to Cloud Admin.
 *
 * 1.75.0: a deployment has a `kind`. `server` (the default) is the above; `cms` is a WorkSuite CMS hosting site
 * (config enterprise.kinds.cms): the same machine with the worksuite-cms image, one web container, no worker and
 * no Redis, and a hosting `plan` (basic / pro / ultimate) the CMS reads from its environment. profile() gives the
 * template of a kind; everything below reads it instead of the server's config keys.
 */
class EnterpriseProvisioningService implements HandlesCommandResults
{
    public const ACTIONS = ['restart', 'stop', 'start', 'redeploy'];

    private ?Application $pendingRedeploy = null;

    public const STEPS = [
        'placement' => 'Choose a node',
        'image' => 'WorkSuite Server image on the node',
        'database' => 'MariaDB',
        'redis' => 'Redis',
        'app' => 'WorkSuite Server',
        'worker' => 'Queue worker',
        'domain' => 'Address and TLS',
        'setup' => 'Waiting for the setup wizard',
    ];

    public function __construct(
        private Tenant $tenant,
        private DatabaseService $databases,
        private DeploymentService $deployments,
        private DomainService $domains,
        private ContainerService $containers,
        private CommandBus $bus,
        private JobService $jobs,
        private Scheduler $scheduler,
        private AuditLogger $audit,
    ) {}

    public static function hostFor(string $slug): string
    {
        return $slug.'.'.config('enterprise.domain');
    }

    public static function image(string $version): string
    {
        return config('enterprise.image').':'.$version;
    }

    public const KINDS = ['server', 'cms'];

    /** The deployment's image reference: its kind's image at the deployment's (or the given) version. */
    public static function imageOf(EnterpriseDeployment $dep, ?string $version = null): string
    {
        return self::profile($dep)['image'].':'.($version ?? $dep->version);
    }

    /**
     * The template of a kind: the server's config keys, with config enterprise.kinds.<kind> laid over them
     * (env and volumes are replaced whole, not merged, so a CMS never gets a server variable).
     */
    public static function profile(EnterpriseDeployment|string|null $kind): array
    {
        $k = $kind instanceof EnterpriseDeployment ? ($kind->kind ?: 'server') : ($kind ?: 'server');
        $base = [
            'kind' => 'server', 'label' => 'WorkSuite Server', 'image' => (string) config('enterprise.image'),
            'port' => (int) config('enterprise.port'), 'health_path' => (string) config('enterprise.health_path'),
            'app_cmd' => config('enterprise.app_cmd'), 'worker_cmd' => config('enterprise.worker_cmd'), 'worker' => true, 'redis' => true,
            'bootstrap_command' => (string) config('enterprise.bootstrap_command'), 'status_command' => (string) config('enterprise.status_command'),
            'volumes' => (array) config('enterprise.volumes'), 'database' => (array) config('enterprise.database'),
            'env' => (array) config('enterprise.env'), 'static_env' => [], 'cap_add' => array_values((array) config('enterprise.cap_add')),
        ];
        if ($k === 'server') {
            return $base;
        }

        return array_merge($base, (array) config("enterprise.kinds.{$k}", []), ['kind' => $k]);
    }

    /** The variable the deployment's image reads its public address from (APP_URL, app_baseURL …). */
    public static function baseUrlKey(EnterpriseDeployment $dep): string
    {
        return (string) (self::profile($dep)['env']['base_url'] ?? config('enterprise.env.base_url'));
    }

    /** A CMS hosting plan: the plan code's defaults (config enterprise.kinds.cms.plans) with what Cloud sent laid over. */
    public static function cmsPlan(array $in): array
    {
        $code = in_array($in['code'] ?? null, array_keys((array) config('enterprise.kinds.cms.plans')), true) ? $in['code'] : 'basic';
        $d = (array) config("enterprise.kinds.cms.plans.{$code}");
        $l = (array) ($in['limits'] ?? []);

        return ['code' => $code, 'label' => (string) ($in['label'] ?? $d['label'] ?? ucfirst($code)), 'ecommerce' => (bool) ($in['ecommerce'] ?? $d['ecommerce'] ?? false),
            'pages' => (int) ($l['pages'] ?? $d['pages'] ?? 0), 'products' => (int) ($l['products'] ?? $d['products'] ?? 0), 'storage_gb' => (int) ($l['storage_gb'] ?? $d['storage_gb'] ?? 0)];
    }

    /** The environment the CMS reads its plan from (App\Libraries\HostingPlan in worksuite-cms). */
    public static function cmsPlanEnv(array $plan): array
    {
        return ['WSCMS_PLAN' => $plan['code'], 'WSCMS_FEATURE_STORE' => $plan['ecommerce'] ? '1' : '0', 'WSCMS_LIMIT_PAGES' => (string) $plan['pages'],
            'WSCMS_LIMIT_PRODUCTS' => (string) $plan['products'], 'WSCMS_LIMIT_STORAGE_MB' => (string) ($plan['storage_gb'] * 1024)];
    }

    /** A CMS plan's container limits, as a size array (no worker, no Redis). */
    public static function cmsSize(array $plan, ?array $package = null): array
    {
        $d = (array) config("enterprise.kinds.cms.plans.{$plan['code']}");
        $s = $package ? self::packageLimits($package) : ['label' => 'CMS '.$plan['label'], 'package' => 'cms-'.$plan['code'],
            'app_cpus' => (float) $d['app_cpus'], 'app_ram_mb' => (int) $d['app_ram_mb'], 'db_ram_mb' => (int) $d['db_ram_mb'],
            'fpm_max_children' => (int) $d['fpm_max_children'], 'disk_gb' => (int) $d['disk_gb']];

        return array_merge($s, ['worker_cpus' => 0.0, 'worker_ram_mb' => 0, 'redis_ram_mb' => 0]);
    }

    /** The step list a new deployment of this kind starts with. */
    public static function stepsFor(string $kind): array
    {
        if ($kind !== 'cms') {
            return self::STEPS;
        }
        $steps = collect(self::STEPS)->except(['redis', 'worker'])->all();
        $steps['image'] = 'WorkSuite CMS image on the node';
        $steps['app'] = 'WorkSuite CMS';

        return $steps;
    }

    public function slugAvailable(string $slug, ?string $ignoreId = null): bool
    {
        if (in_array($slug, (array) config('enterprise.reserved_slugs'), true)) {
            return false;
        }
        if (EnterpriseDeployment::where('slug', $slug)->whereNull('purged_at')->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            return false;
        }

        if (Domain::allTenants()->where('name', self::hostFor($slug))->exists()) {
            return false;
        }

        return ! $this->zoneHasName(self::hostFor($slug));
    }

    /** The enterprise domain's managed DNS zone (any organisation; worksuite.lk lives in the staff org). */
    public function enterpriseZone(): ?\App\Models\DnsZone
    {
        return \App\Models\DnsZone::allTenants()->where('name', (string) config('enterprise.domain'))->first();
    }

    /** True when the zone already carries a record at that name or below it (app, demo, desk…). */
    public function zoneHasName(string $host): bool
    {
        $zone = $this->enterpriseZone();

        return $zone && $zone->records()->withoutGlobalScope('organization')
            ->where(fn ($q) => $q->where('name', $host)->orWhere('name', 'like', '%.'.addcslashes($host, '%_\\')))->exists();
    }

    /** Publish results summarised for a step message: "DNS: A acme.worksuite.lk created; …". */
    public static function zoneSummary(array $published): ?string
    {
        if (! $published) {
            return null;
        }

        return 'DNS: '.collect($published)->map(fn ($r) => $r['type'].' '.$r['name'].' '.$r['status'].(in_array($r['status'], ['conflict', 'failed'], true) && ! empty($r['message']) ? ' ('.$r['message'].')' : ''))->implode('; ');
    }

    /** Keep the zone publish result on the step, so later checks still show it. */
    private function stepDns(EnterpriseDeployment $dep, string $name, array $published): void
    {
        $steps = $dep->steps ?? [];
        foreach ($steps as &$st) {
            if ($st['name'] === $name) {
                $st['dns'] = $published;
            }
        }
        unset($st);
        $dep->update(['steps' => $steps]);
    }

    /** Validate, record and start a deployment. Repeating the same external_id returns the existing one. */
    public function create(User $user, array $in): array
    {
        if ($existing = EnterpriseDeployment::where('external_id', $in['external_id'])->first()) {
            return [$existing, null, false];
        }
        if (! $this->slugAvailable($in['slug'])) {
            throw ApiException::validation(['slug' => [self::hostFor($in['slug']).' is taken or reserved. Pick another slug.']]);
        }
        $orgId = $this->tenant->id() ?? $user->current_organization_id;
        $kind = in_array($in['kind'] ?? 'server', self::KINDS, true) ? ($in['kind'] ?? 'server') : 'server';
        $plan = $kind === 'cms' ? self::cmsPlan((array) ($in['plan'] ?? [])) : null;
        $limits = $kind === 'cms' ? self::cmsSize($plan, $in['package'] ?? null) : (! empty($in['package']) ? self::packageLimits($in['package']) : null);
        $size = $limits ?? config('enterprise.sizes')[$in['size']];
        $server = $this->place($orgId, $size, $in['node_id'] ?? null, $in['region'] ?? null);
        $secret = ! empty($in['callback_secret']) ? (string) $in['callback_secret'] : Str::random(48);

        $dep = DB::transaction(function () use ($in, $orgId, $server, $secret, $limits, $kind, $plan) {
            $cms = $kind === 'cms';
            $project = Project::create([
                'organization_id' => $orgId,
                'name' => Str::limit(($cms ? 'CMS · ' : 'Enterprise · ').$in['customer_name'], 120, ''),
                'description' => ($cms ? 'WorkSuite CMS website ('.$plan['label'].' plan)' : 'WorkSuite Server').' for '.$in['customer_name'].' ('.self::hostFor($in['slug']).'), managed by Cloud Admin.',
                'color' => $cms ? 'blue' : 'purple', 'tags' => $cms ? ['enterprise', 'cms'] : ['enterprise'], 'webhook_secret' => Str::random(40),
            ]);
            $dep = EnterpriseDeployment::create([
                'organization_id' => $orgId, 'project_id' => $project->id, 'server_id' => $server->id,
                'external_id' => $in['external_id'], 'customer_name' => $in['customer_name'], 'slug' => $in['slug'],
                'kind' => $kind, 'plan' => $plan,
                'version' => $in['version'], 'size' => $limits ? 'package' : $in['size'], 'limits' => $limits, 'status' => 'queued',
                'hostname' => self::hostFor($in['slug']), 'callback_url' => $in['callback_url'] ?? null, 'callback_secret' => $secret,
                'steps' => collect(self::stepsFor($kind))->map(fn ($label, $name) => ['name' => $name, 'label' => $label, 'status' => 'pending', 'started_at' => null, 'finished_at' => null, 'message' => null])->values()->all(),
            ]);
            $this->step($dep, 'placement', 'succeeded', "Node {$server->name}".($server->region ? " ({$server->region})" : ''));

            return $dep;
        });
        $this->log('enterprise.deployment.create', $dep, ['slug' => $dep->slug, 'kind' => $kind, 'plan' => $plan['code'] ?? null, 'version' => $dep->version, 'size' => $dep->size, 'server' => $server->name]);
        $this->setStatus($dep, 'provisioning');
        try {
            $this->advance($dep);
        } catch (\Throwable $e) {
            report($e);
        }

        return [$dep->fresh(), $secret, true];
    }

    /** The least-loaded eligible node: tagged nodes first (config enterprise.node_tag), else any app node. */
    public function place(string $orgId, array $size, ?string $nodeId, ?string $region): Server
    {
        $ram = (int) ($size['app_ram_mb'] + $size['worker_ram_mb'] + $size['db_ram_mb'] + $size['redis_ram_mb']);
        $cpu = (float) ($size['app_cpus'] + $size['worker_cpus']);
        $candidates = $this->candidateNodes($orgId);
        if ($nodeId) {
            $candidates = $candidates->where('id', $nodeId);
            if ($candidates->isEmpty()) {
                throw ApiException::validation(['node_id' => ['Unknown node, or it does not take workloads.']]);
            }
        }
        if ($region) {
            $candidates = $candidates->where('region', $region);
        }
        if (! $nodeId) {
            $candidates = $this->preferTagged($candidates);
        }
        $scored = [];
        $rejected = [];
        foreach ($candidates as $s) {
            // XNODE-3: the edges reach a node other than themselves at its public IP.
            if (EdgeRoutingService::offIngress($s) && ! $s->ip) {
                $rejected[] = "{$s->name}: has no public IP, so the edges cannot route to it";

                continue;
            }
            $c = $this->scheduler->capacity($s);
            if ($why = $this->scheduler->ineligible($s, $c, $ram, $cpu, (bool) $nodeId)) {
                $rejected[] = "{$s->name}: {$why}";

                continue;
            }
            $scored[] = ['s' => $s, 'score' => ($c['free_ram_mb'] - $ram) / max(1, $c['allocatable_ram_mb']) + ($c['free_cpu'] - $cpu) / max(0.1, $c['allocatable_cpu'])];
        }
        if (! $scored) {
            throw ApiException::conflict('No node can take this deployment right now ('.($rejected ? implode('; ', array_slice($rejected, 0, 6)) : 'no nodes').').', ['reason' => 'no_capacity', 'nodes' => $rejected]);
        }

        return collect($scored)->sortByDesc('score')->first()['s'];
    }

    /** App nodes the organisation may place on (its own and the shared pool). */
    public function candidateNodes(string $orgId)
    {
        return Server::allTenants()
            ->where(fn ($q) => $q->where('organization_id', $orgId)->orWhere('shared_pool', true))
            ->get()->filter(fn (Server $s) => $s->hasRole('app'))->values();
    }

    /** Nodes tagged config enterprise.node_tag when there are any, else all of them. */
    public function preferTagged($candidates)
    {
        $tag = (string) config('enterprise.node_tag');
        $tagged = $candidates->filter(fn (Server $s) => in_array($tag, (array) ($s->tags ?? []), true))->values();

        return $tagged->isNotEmpty() ? $tagged : $candidates;
    }

    /** A Cloud Admin package's explicit limits, as a size array (label + package code kept for the view). */
    public static function packageLimits(array $p): array
    {
        return ['label' => (string) ($p['label'] ?? $p['code']), 'package' => (string) $p['code'],
            'app_cpus' => (float) $p['app_cpus'], 'app_ram_mb' => (int) $p['app_ram_mb'],
            'worker_cpus' => (float) $p['worker_cpus'], 'worker_ram_mb' => (int) $p['worker_ram_mb'],
            'db_ram_mb' => (int) $p['db_ram_mb'], 'redis_ram_mb' => (int) $p['redis_ram_mb'],
            'fpm_max_children' => (int) $p['fpm_max_children'], 'disk_gb' => (int) $p['disk_gb']];
    }

    /** The deployment's effective size: custom limits after a resize, else its preset. */
    public function sizeOf(EnterpriseDeployment $dep): array
    {
        return $dep->limits ?: (config('enterprise.sizes')[$dep->size] ?? config('enterprise.sizes.small'));
    }

    /** One step of the machine: start what is due, record what finished. Safe to call repeatedly. */
    public function advance(EnterpriseDeployment $dep): void
    {
        if (! in_array($dep->status, ['provisioning', 'awaiting_setup', 'configuring', 'active'], true)) {
            return;
        }
        $this->tenant->as($dep->organization_id, function () use ($dep) {
            if ($dep->status === 'awaiting_setup') {
                // 1.75.1: keep checking the address while the customer has not run the wizard. A deployment reaches
                // awaiting_setup as soon as its containers run, often with TLS still issuing; returning here left the
                // "Address and TLS" step at "TLS issuing" for good once the certificate was out.
                $this->checkDomain($dep, $dep->hostname, 'domain');
                if ($dep->custom_domain) {
                    $this->checkDomain($dep, $dep->custom_domain, 'custom_domain');
                }
                // 1.41.0: an install set up outside the wizard (data migrated in) never finishes it, so ask the app
                // itself (`enterprise:status`) on the usual cadence; onCommandFinished adopts it once bootstrapped.
                if ($dep->app_application_id && $this->statusDue($dep)) {
                    $this->exec($dep, 'status', self::profile($dep)['status_command']);
                }

                return;
            }
            $size = $this->sizeOf($dep);
            $p = self::profile($dep);
            $base = 'ent-'.$dep->slug;
            if ($dep->status === 'provisioning') {
                if (! $dep->database_id) {
                    $db = $this->databases->create([
                        'name' => $base.'-db', 'engine' => $p['database']['engine'], 'version' => $p['database']['version'],
                        'server_id' => $dep->server_id, 'any_tenant_server' => true, 'project_id' => $dep->project_id,
                        'database' => $p['database']['name'], 'memory_mb' => $size['db_ram_mb'],
                    ]);
                    $dep->update(['database_id' => $db['database']['id']]);
                    $this->step($dep, 'database', 'running', 'Creating MariaDB '.$p['database']['version']);
                }
                if ($p['redis'] && ! $dep->redis_id) {
                    $r = $this->databases->create([
                        'name' => $base.'-redis', 'engine' => config('enterprise.redis.engine'), 'version' => config('enterprise.redis.version'),
                        'server_id' => $dep->server_id, 'any_tenant_server' => true, 'project_id' => $dep->project_id, 'memory_mb' => $size['redis_ram_mb'],
                    ]);
                    $dep->update(['redis_id' => $r['database']['id']]);
                    $this->step($dep, 'redis', 'running', 'Creating Redis');
                }
                $db = Database::allTenants()->find($dep->database_id);
                $redis = $p['redis'] ? Database::allTenants()->find($dep->redis_id) : null;
                foreach (array_filter(['database' => $db, 'redis' => $redis], fn ($row, $step) => $step === 'database' || $p['redis'], ARRAY_FILTER_USE_BOTH) as $step => $row) {
                    if ($row?->status === 'running') {
                        $this->step($dep, $step, 'succeeded', 'Running');
                    } elseif (! $row || $row->status === 'failed') {
                        $this->fail($dep, $step, ucfirst($step).' container failed to start.', ['code' => 'DB_CONTAINER_FAILED', 'hint' => self::HINTS['DB_CONTAINER_FAILED']]);

                        return;
                    }
                }
                if ($db?->status !== 'running' || ($p['redis'] && $redis?->status !== 'running')) {
                    return;
                }
                if (! $dep->app_application_id) {
                    if (! $this->imageReady($dep)) {
                        return;
                    }
                    $this->createApps($dep, $db, $redis, $size);
                }
                foreach (array_filter(['app' => $dep->app_application_id, 'worker' => $dep->worker_application_id], fn ($id, $step) => $step === 'app' || $p['worker'], ARRAY_FILTER_USE_BOTH) as $step => $id) {
                    $app = Application::allTenants()->find($id);
                    $last = $app ? \App\Models\Deployment::where('application_id', $app->id)->latest()->first() : null;
                    if ($app?->status === 'running') {
                        $this->step($dep, $step, 'succeeded', 'Running '.self::imageOf($dep));
                    } elseif (! $app || $app->status === 'failed' || in_array($last?->status, ['failed', 'rolled_back'], true)) {
                        $err = (string) (Job::find($last?->job_id)?->error ?? 'The container did not become healthy.');
                        $this->fail($dep, $step, Str::limit($this->redact($dep, $err), 250), $this->containerDiag($dep, $step, $err));

                        return;
                    }
                }
                $this->checkDomain($dep, $dep->hostname, 'domain');
                if ($this->stepStatus($dep, 'app') === 'succeeded' && (! $p['worker'] || $this->stepStatus($dep, 'worker') === 'succeeded')) {
                    $this->step($dep, 'setup', 'running', 'Ready for the setup wizard');
                    $this->setStatus($dep, 'awaiting_setup');
                }

                return;
            }
            // configuring / active: the address and the optional custom domain keep being checked.
            $this->checkDomain($dep, $dep->hostname, 'domain');
            if ($dep->custom_domain) {
                $this->checkDomain($dep, $dep->custom_domain, 'custom_domain');
            }
            if ($dep->status === 'active' && $this->statusDue($dep)) {
                $this->exec($dep, 'status', $p['status_command']);
            }
            if ($this->stepStatus($dep, 'redeploy') === 'running') {
                $apps = Application::allTenants()->whereIn('id', [$dep->app_application_id, $dep->worker_application_id])->get();
                if ($apps->every(fn ($a) => $a->status === 'running')) {
                    $this->step($dep, 'redeploy', 'succeeded', 'Running '.self::imageOf($dep));
                } elseif ($apps->contains(fn ($a) => $a->status === 'failed')) {
                    $this->step($dep, 'redeploy', 'failed', 'A container did not become healthy after the redeploy.');
                }
            }
        });
    }

    private function statusDue(EnterpriseDeployment $dep): bool
    {
        return ! $dep->status_checked_at || $dep->status_checked_at->lt(now()->subMinutes((int) config('enterprise.status_every_minutes')));
    }

    /** What the app's last `enterprise:status --json` said about being set up: true / false, or null when unknown. */
    public static function bootstrapped(?array $appStatus): ?bool
    {
        return is_array($appStatus) && is_bool($appStatus['bootstrapped'] ?? null) ? $appStatus['bootstrapped'] : null;
    }

    /**
     * A licence can go to the server while it runs (active / configuring), or while it is still awaiting set-up
     * when the app reports it is bootstrapped (an existing install migrated in). Refused otherwise, saying why.
     */
    private function licenceAllowed(EnterpriseDeployment $dep, string $what): void
    {
        if (self::profile($dep)['kind'] === 'cms') {
            throw ApiException::conflict('A WorkSuite CMS site has no WorkSuite Server licence; its hosting plan is set with POST …/plan.');
        }
        if (! $dep->app_application_id) {
            throw ApiException::conflict("The deployment is {$dep->status} and has no app yet; {$what} once it is active.");
        }
        if (in_array($dep->status, ['active', 'configuring'], true)) {
            return;
        }
        if ($dep->status === 'awaiting_setup') {
            $b = self::bootstrapped($dep->app_status);
            if ($b === true) {
                return;
            }
            throw ApiException::conflict($b === false
                ? "The deployment is awaiting_setup and WorkSuite reports it is not set up yet (enterprise:status bootstrapped=false); {$what} once the setup wizard has finished."
                : "The deployment is awaiting_setup and WorkSuite has not reported its set-up state yet (enterprise:status runs every ".(int) config('enterprise.status_every_minutes')." minutes); {$what} once it reports bootstrapped.");
        }
        throw ApiException::conflict("The deployment is {$dep->status}; {$what} once it is active.");
    }

    /**
     * 1.41.0: an awaiting_setup deployment whose app says it is bootstrapped (data migrated in, the wizard never ran)
     * is adopted — the same end state as finishing the wizard: setup + live succeeded, activated, active.
     */
    private function adoptBootstrapped(EnterpriseDeployment $dep): void
    {
        $this->step($dep, 'setup', 'succeeded', 'Already set up (enterprise:status reports bootstrapped)');
        $dep->update(['activated_at' => $dep->activated_at ?? now()]);
        $this->step($dep, 'live', 'succeeded', 'https://'.($dep->custom_domain ?: $dep->hostname), 'Live');
        $this->setStatus($dep, 'active');
        $this->log('enterprise.deployment.adopted', $dep, ['reason' => 'bootstrapped']);
    }

    /**
     * No registry: the image is `docker load`ed onto the node (LHCP docker/enterprise/build.sh --save),
     * so the deploy waits until the node's agent reports worksuite-server:<version>.
     */
    public function imageReady(EnterpriseDeployment $dep): bool
    {
        if (! config('enterprise.require_loaded_image')) {
            $this->step($dep, 'image', 'succeeded', self::imageOf($dep).' (pulled on deploy)');

            return true;
        }
        $ref = self::imageOf($dep);
        $repo = (string) self::profile($dep)['image'];
        $present = \App\Models\Image::allTenants()->where('server_id', $dep->server_id)->get(['repository', 'tags'])
            ->contains(fn ($i) => in_array($ref, (array) ($i->tags ?? []), true) || ($i->repository === $repo && in_array($dep->version, (array) ($i->tags ?? []), true)));
        $server = Server::allTenants()->find($dep->server_id);
        if (! $present && $server) {
            // The heartbeat inventory can lag on a busy node: ask the node directly too.
            $present = in_array($ref, $this->scannedTags($server), true);
            $present || $this->scanImages($server, 120);
        }
        $node = $server?->name ?? 'the node';
        $this->step($dep, 'image', $present ? 'succeeded' : 'running', $present ? "{$ref} is on {$node}" : "Waiting for {$ref} on {$node}: load it with docker load (build.sh --save)");

        return $present;
    }

    /** The notice URL the app polls for scheduled maintenance. Returns true when it was added or changed. */
    /** IMAGE_MISSING when the pull/run said so, otherwise CONTAINER_UNHEALTHY with the container's last log lines. */
    private function containerDiag(EnterpriseDeployment $dep, string $role, string $error): array
    {
        if (preg_match('/No such image|manifest unknown|pull access denied|not found: manifest|repository does not exist|image .* not found/i', $error)) {
            return ['code' => 'IMAGE_MISSING', 'hint' => self::HINTS['IMAGE_MISSING'], 'detail' => $this->tail($dep, $error, 20)];
        }
        $lines = rescue(fn () => $this->logs($dep, $role, 40)['lines'] ?? [], [], false);

        return ['code' => 'CONTAINER_UNHEALTHY', 'hint' => self::HINTS['CONTAINER_UNHEALTHY'], 'detail' => $this->tail($dep, trim($error."\n".implode("\n", (array) $lines)), 40)];
    }

    public static function ensureNoticeUrl(Application $app): bool
    {
        $key = (string) config('enterprise.env.maintenance_notice_url');
        $url = rtrim((string) config('app.url'), '/').'/api/v1/hooks/maintenance-notice/'.$app->id;
        $existing = EnvVar::allTenants()->where('application_id', $app->id)->where('key', $key)->first();
        if ($existing && $existing->value === $url) {
            return false;
        }
        app(\App\Support\Tenant::class)->as($app->organization_id, fn () => EnvVar::updateOrCreate(['application_id' => $app->id, 'key' => $key], ['value' => $url, 'secret' => false]));

        return true;
    }

    private function createApps(EnterpriseDeployment $dep, Database $db, ?Database $redis, array $size): void
    {
        $p = self::profile($dep);
        $env = $p['env'];
        $dbPass = Secret::allTenants()->find($db->secret_id)?->value;
        $vars = [
            [$env['base_url'], 'https://'.$dep->hostname, false],
            [$env['db_host'], 'db-'.Str::slug($db->name), false],
            [$env['db_port'], (string) $p['database']['port'], false],
            [$env['db_name'], (string) $p['database']['name'], false],
            [$env['db_user'], (string) $p['database']['user'], false],
            [$env['db_password'], (string) $dbPass, true],
            [$env['deployment_id'], $dep->id, false],
        ];
        if ($p['redis'] && $redis) {
            $vars[] = [$env['redis_host'], 'db-'.Str::slug($redis->name), false];
            $vars[] = [$env['redis_port'], (string) config('enterprise.redis.port'), false];
            $vars[] = [$env['redis_password'], (string) Secret::allTenants()->find($redis->secret_id)?->value, true];
        }
        if (isset($env['fpm_max_children'])) {
            $vars[] = [$env['fpm_max_children'], (string) ($size['fpm_max_children'] ?? 10), false];
        }
        foreach ((array) $p['static_env'] as $k => $v) {
            $vars[] = [$k, (string) $v, false];
        }
        if ($p['kind'] === 'cms') {
            foreach (self::cmsPlanEnv(self::cmsPlan((array) $dep->plan)) as $k => $v) {
                $vars[] = [$k, $v, false];
            }
        }
        $mounts = collect($p['volumes'])->map(fn ($target, $suffix) => ['source' => 'ent-'.$dep->slug.'-'.$suffix, 'target' => $target])->values()->all();
        // Cloud Admin is the approver: no second-person approval on these deploys.
        $environment = \App\Models\Environment::where('project_id', $dep->project_id)->where('kind', 'production')->first()
            ?? app(EnvironmentService::class)->createEnvironment(Project::findOrFail($dep->project_id), ['name' => 'Production', 'kind' => 'production', 'requires_approval' => false]);
        $service = User::find(auth()->id()) ?? User::whereHas('memberships', fn ($q) => $q->where('organization_id', $dep->organization_id))->first();

        foreach (array_filter(['app' => true, 'worker' => false], fn ($pub, $role) => $role === 'app' || $p['worker'], ARRAY_FILTER_USE_BOTH) as $role => $public) {
            $app = Application::create([
                'name' => 'ent-'.$dep->slug.($public ? '' : '-worker'), 'kind' => 'customer', 'source_type' => 'image',
                'image' => self::imageOf($dep), 'strategy' => 'recreate',
                'project_id' => $dep->project_id, 'environment_id' => $environment->id, 'environment' => 'production',
                'server_id' => $dep->server_id, 'size' => 'small', 'status' => 'deploying',
                'port' => $public ? (int) $p['port'] : null,
                'health_path' => $public ? (string) $p['health_path'] : null,
                'memory_limit_mb' => $size[$role.'_ram_mb'], 'cpu_limit' => $size[$role.'_cpus'],
                'source' => array_filter([
                    'image' => self::imageOf($dep), 'database_id' => $db->id, 'enterprise_deployment_id' => $dep->id,
                    'cmd' => $p[$role.'_cmd'] ?? null, 'mounts' => $mounts, 'pull' => config('enterprise.pull'),
                    // The entrypoint starts as root to prepare the uid-33 volumes: it needs these back from cap_drop ALL.
                    'cap_add' => array_values((array) $p['cap_add']),
                ]),
            ]);
            foreach ($vars as [$k, $v, $secret]) {
                EnvVar::create(['application_id' => $app->id, 'key' => $k, 'value' => $v, 'secret' => $secret]);
            }
            $public && $p['kind'] === 'server' && self::ensureNoticeUrl($app);
            if ($public) {
                $platform = config('enterprise.domain') === config('platform.domain');
                // XNODE-2: several edges answer for one host, so HTTP-01 (served by whichever edge
                // the CA reaches) cannot work there; the certificate comes by DNS-01 instead.
                $edge = TraefikConfigService::edgeServers()->isNotEmpty();
                $domain = $this->domains->create(array_filter(['name' => $dep->hostname, 'application_id' => $app->id, 'target_port' => $app->port, 'platform_subdomain' => $platform, 'is_primary' => true,
                    'challenge' => $edge ? 'dns-01' : null, 'dns_provider' => $edge ? config('enterprise.edge_dns_provider') : null], fn ($v) => $v !== null), $platform);
                $published = (array) ($domain->publishedRecords ?? []);
                $dep->update(['app_application_id' => $app->id]);
            } else {
                $dep->update(['worker_application_id' => $app->id]);
            }
            $this->deployments->start($app, $service, 'manual');
            $this->step($dep, $role, 'running', 'Deploying '.self::imageOf($dep));
        }
        $published ??= [];
        $bad = collect($published)->contains(fn ($r) => in_array($r['status'], ['conflict', 'failed'], true));
        $this->step($dep, 'domain', $bad ? 'failed' : 'running',
            trim($dep->hostname.' '.(self::zoneSummary($published) ?? '')), null, $bad ? ['code' => 'DNS_CONFLICT', 'hint' => self::HINTS['DNS_CONFLICT'], 'detail' => self::zoneSummary($published)] : []);
        $this->stepDns($dep, 'domain', $published);
    }

    /** DNS → certificate for one of the deployment's domains; the step follows it. */
    private function checkDomain(EnterpriseDeployment $dep, ?string $name, string $step): void
    {
        $domain = $name ? Domain::allTenants()->where('name', $name)->first() : null;
        if (! $domain) {
            return;
        }
        if ($domain->dns_status !== 'verified' || $domain->https_status !== 'active') {
            rescue(fn () => $this->domains->verify($domain), report: false);
            $domain->refresh();
        }
        $done = $domain->dns_status === 'verified' && $domain->https_status === 'active';
        $published = (array) (collect($dep->steps ?? [])->firstWhere('name', $step)['dns'] ?? []);
        $conflict = collect($published)->contains(fn ($r) => in_array($r['status'], ['conflict', 'failed'], true));
        $zone = self::zoneSummary($published);
        $tlsFailed = ! $done && self::tlsState($domain->https_status) === 'failed';
        $diag = $conflict ? ['code' => 'DNS_CONFLICT', 'hint' => self::HINTS['DNS_CONFLICT'], 'detail' => $zone]
            : ($tlsFailed ? ['code' => 'TLS_FAILED', 'hint' => self::HINTS['TLS_FAILED'], 'detail' => "DNS {$domain->dns_status}, TLS {$domain->https_status}"] : []);
        $this->step($dep, $step, $done ? 'succeeded' : ($conflict || $tlsFailed ? 'failed' : 'running'), $done ? "https://{$domain->name} is live" : "DNS {$domain->dns_status}, TLS ".($domain->https_status ?? 'pending').($zone ? '. '.$zone : ''), null, $diag);
    }

    /** Runs the wizard's bootstrap inside the app container; attaches the customer's own domain when given. */
    public function configure(EnterpriseDeployment $dep, array $bootstrap, ?string $customDomain): EnterpriseDeployment
    {
        if (! in_array($dep->status, ['awaiting_setup', 'failed'], true) || ($dep->status === 'failed' && $this->stepStatus($dep, 'bootstrap') !== 'failed')) {
            throw ApiException::conflict("The deployment is {$dep->status}; it can be configured once it is awaiting setup.");
        }
        $this->tenant->as($dep->organization_id, function () use ($dep, $bootstrap, $customDomain) {
            if ($customDomain && $customDomain !== $dep->custom_domain) {
                $app = Application::findOrFail($dep->app_application_id);
                try {
                    // XNODE-2: on the edges a custom domain inside one of our managed zones goes DNS-01;
                    // outside them it stays HTTP-01 (see CHANGELOG: one edge may fail the challenge).
                    $edge = TraefikConfigService::edgeServers()->isNotEmpty() && \App\Models\DnsZone::forDomain($customDomain, $dep->organization_id);
                    $published = (array) ($this->domains->create(array_filter(['name' => $customDomain, 'application_id' => $app->id, 'target_port' => $app->port, 'challenge' => $edge ? 'dns-01' : null]))->publishedRecords ?? []);
                } catch (ApiException $e) {
                    throw ApiException::validation(['custom_domain' => [$e->getMessage()]]);
                }
                $dep->update(['custom_domain' => $customDomain]);
                // The image takes its address from APP_URL: point it at the customer's domain and redeploy web.
                EnvVar::where('application_id', $app->id)->where('key', self::baseUrlKey($dep))->get()->each->update(['value' => 'https://'.$customDomain]);
                $this->pendingRedeploy = $app;
                $this->step($dep, 'custom_domain', 'running', trim('Waiting for DNS: '.$customDomain.' '.(self::zoneSummary($published) ?? '')), 'Your own domain');
                $this->stepDns($dep, 'custom_domain', $published);
            }
            $json = json_encode((object) $bootstrap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $command = 'cd '.escapeshellarg((string) config('enterprise.workdir')).' && printf %s '.base64_encode($json).' | base64 -d | '.self::profile($dep)['bootstrap_command'];
            if (strlen(self::execPayload(str_repeat('x', 64), $command)['command']) > 4000) {
                throw ApiException::validation(['bootstrap' => ['The bootstrap settings are too large.']]);
            }
            $this->step($dep, 'setup', 'succeeded', 'Setup wizard finished');
            $cms = self::profile($dep)['kind'] === 'cms';
            $this->step($dep, 'bootstrap', 'running', $cms ? 'Running cms:bootstrap' : 'Running enterprise:bootstrap', $cms ? 'Set up the website' : 'Configure WorkSuite');
            $this->setStatus($dep, 'configuring');
            $this->exec($dep, 'bootstrap', $command);
        });
        // After the bootstrap command is queued, so it runs in the container that is up now.
        if ($this->pendingRedeploy) {
            $this->tenant->as($dep->organization_id, fn () => $this->deployments->start($this->pendingRedeploy->fresh(), User::find(auth()->id()), 'redeploy'));
            $this->pendingRedeploy = null;
        }
        $this->log('enterprise.deployment.configure', $dep, ['custom_domain' => $customDomain]);

        return $dep->fresh();
    }

    /** `docker exec` in the running app container through the agent's cron.exec. */
    private function exec(EnterpriseDeployment $dep, string $kind, string $command): Job
    {
        $app = Application::allTenants()->findOrFail($dep->app_application_id);
        $container = Container::allTenants()->where('application_id', $app->id)->where('state', 'running')->first();
        $server = Server::allTenants()->findOrFail($dep->server_id);
        $job = $this->jobs->create('enterprise.exec', ['execute'], $dep, ['kind' => $kind, 'deployment_id' => $dep->id], null, $dep->organization_id);
        $this->bus->dispatch($server, 'cron.exec', self::execPayload($container?->name ?? $app->containerName(), $command), $job);
        $kind === 'licence' || $dep->update([$kind === 'bootstrap' ? 'bootstrap_job_id' : 'status_job_id' => $job->id] + ($kind === 'status' ? ['status_checked_at' => now()] : []));

        return $job;
    }

    /**
     * The cron.exec payload. The image's entrypoint must start as root (it writes .env and chowns,
     * then drops to www-data for spark); the agent's container mode refuses root, so a root user
     * runs as `docker exec -u 0:0` in host mode. Any other numeric user keeps the container mode.
     */
    public static function execPayload(string $container, string $command): array
    {
        $user = (string) config('enterprise.exec_user');
        $timeout = (int) config('enterprise.exec_timeout');
        if (preg_match('/^0(:0)?$/', $user)) {
            return ['mode' => 'host', 'command' => 'docker exec -u '.$user.' '.escapeshellarg($container).' sh -c '.escapeshellarg($command), 'timeout' => $timeout, 'user' => $user];
        }

        return ['mode' => 'container', 'container' => $container, 'user' => $user, 'command' => $command, 'timeout' => $timeout];
    }

    public function onCommandFinished(AgentCommand $command, Job $job): void
    {
        // The command carried the administrator's password: keep only that it ran.
        $payload = (array) $command->payload;
        $payload['command'] = '[redacted]';
        if ($row = AgentCommand::allTenants()->find($command->id)) {
            $row->payload = $payload;
            $row->saveQuietly();
        }

        $out = (array) ($command->output ?? []);
        if (($job->payload['kind'] ?? null) === 'images') {
            $this->imagesScanned($command, $job, $out);

            return;
        }
        $dep = EnterpriseDeployment::find($job->payload['deployment_id'] ?? null);
        $text = (string) ($out['output'] ?? '');
        $result = self::lastJson($text);
        $exit = $out['exit_code'] ?? ($command->status === 'succeeded' ? 0 : null);
        $kind = $job->payload['kind'] ?? null;
        $codes = (array) config('enterprise.bootstrap_exit_codes');
        $licenceFailed = $kind === 'bootstrap' && $exit !== null && in_array((int) $exit, (array) ($codes['licence_failed'] ?? []), true);
        $ok = $exit !== null && ($kind === 'bootstrap' ? in_array((int) $exit, (array) ($codes['ok'] ?? [0]), true) || $licenceFailed : (int) $exit === 0);
        $ok ? $this->jobs->succeed($job, ['exit_code' => $exit]) : $this->jobs->fail($job, $this->diagnose($dep, (string) $kind, $exit, $text, $result, $command->message)['message']);
        if (! $dep) {
            return;
        }
        if (($job->payload['kind'] ?? null) === 'status') {
            $result !== null && $dep->update(['app_status' => $result]);
            if ($ok && $dep->status === 'awaiting_setup' && self::bootstrapped($result) === true) {
                $this->tenant->as($dep->organization_id, fn () => $this->adoptBootstrapped($dep->fresh()));
            }

            return;
        }
        if (($job->payload['kind'] ?? null) === 'licence') {
            $diag = $ok ? [] : $this->diagnose($dep, 'licence', $exit, $text, $result, $command->message);
            $this->step($dep, 'licence_refresh', $ok ? 'succeeded' : 'failed', $ok ? 'Licence refreshed' : $diag['message'], 'Licence refresh', $diag);
            $this->stepResult($dep, 'licence_refresh', $result);
            if ($ok && $this->stepStatus($dep, 'licence') === 'failed') {
                $this->step($dep, 'licence', 'succeeded', 'Licence active', 'Licence');
            }
            $ok && $this->exec($dep->fresh(), 'status', self::profile($dep)['status_command']);

            return;
        }
        $dep->update(['bootstrap_result' => $result ? array_diff_key($result, array_flip(['password', 'set_password_url', 'token'])) : ['exit_code' => $exit]]);
        if ($ok) {
            $what = self::profile($dep)['kind'] === 'cms' ? 'The website' : 'WorkSuite';
            $this->step($dep, 'bootstrap', 'succeeded', (int) $exit === 3 ? "{$what} was already configured" : "{$what} configured");
            if ($licenceFailed) {
                // Set up and usable; the licence is retried with `license:activate`.
                $diag = $this->diagnose($dep, 'bootstrap', $exit, $text, $result, $command->message);
                $this->step($dep, 'licence', 'failed', $diag['message'], 'Licence', $diag);
            }
            $dep->update(['activated_at' => now()]);
            $this->step($dep, 'live', 'succeeded', 'https://'.($dep->custom_domain ?: $dep->hostname), 'Live');
            $this->setStatus($dep, 'active');
            $this->exec($dep->fresh(), 'status', self::profile($dep)['status_command']);
        } else {
            $diag = $this->diagnose($dep, 'bootstrap', $exit, $text, $result, $command->message);
            $this->fail($dep, 'bootstrap', $diag['message'], $diag);
        }
    }

    /** Fixing-guide text per diagnostic code, shown with errors[]. */
    public const HINTS = [
        'EXEC_PERMISSION' => 'The command ran without root inside the container; the panel now runs it as root — press Retry.',
        'EXEC_USER_REFUSED' => 'The node agent refused the exec user. Set ENTERPRISE_EXEC_USER=0:0 on the panel (the default) and press Retry.',
        'INVALID_INPUT' => 'The setup wizard sent settings WorkSuite rejected (see fields). Ask the customer to correct them and finish the setup wizard again.',
        'ALREADY_BOOTSTRAPPED' => 'WorkSuite is already configured in this deployment; sign in with the existing administrator or reset the deployment.',
        'MIGRATION_FAILED' => 'The database migrations failed (see detail). Check the database container and its logs, then finish the setup wizard again.',
        'ROLES_MISSING' => 'The image has no seeded roles. Redeploy a complete WorkSuite image, then finish the setup wizard again.',
        'BOOTSTRAP_FAILED' => 'enterprise:bootstrap failed (see detail). Check the app container logs, then finish the setup wizard again.',
        'LICENCE_FAILED' => 'WorkSuite is set up but the licence did not activate. Check the licence in Cloud Admin, then retry the licence step.',
        'DB_UNREACHABLE' => 'The database did not answer. Check that the database container is running (retry the database step), then retry.',
        'TIMEOUT' => 'The command ran past its time limit. Check the app container logs and the node load, then retry.',
        'CONTAINER_NOT_RUNNING' => 'The app container is not running. Retry the app step, wait for it to be healthy, then retry.',
        'IMAGE_MISSING' => 'The WorkSuite image is not on the node. Load it with docker load (build.sh --save) or pick a version the node has, then retry the step.',
        'CONTAINER_UNHEALTHY' => 'The container did not become healthy (see the last log lines in detail). Fix the cause, then retry the step.',
        'DB_CONTAINER_FAILED' => 'The database or Redis container failed to start. Check the node disk and memory, then retry the step.',
        'DNS_CONFLICT' => 'A DNS record for this name conflicts or could not be published. Remove the conflicting record in the zone, then retry the domain step.',
        'TLS_FAILED' => 'The certificate could not be issued. Check that DNS points at the node and port 80 is reachable, then retry the domain step.',
        'EXEC_FAILED' => 'The command failed (see detail). Check the app container logs, then retry.',
        'RESTIC_MISSING' => 'restic is not installed on the node. Install it there (apt install restic), then run the backup or the update again.',
        'BACKUP_FAILED' => 'A backup did not complete (see the error). Check the node disk and the backup destination, then run it again.',
    ];

    /** JSON error codes enterprise:bootstrap prints. */
    private const BOOTSTRAP_CODES = ['INVALID_INPUT', 'ALREADY_BOOTSTRAPPED', 'MIGRATION_FAILED', 'ROLES_MISSING', 'BOOTSTRAP_FAILED'];

    /**
     * Turns a failed exec into {message, code, hint, detail[, fields]}: the redacted output tail is kept
     * so an empty error never reaches the deployment again. Never carries the bootstrap payload.
     */
    public function diagnose(?EnterpriseDeployment $dep, string $kind, $exit, string $text, ?array $result, ?string $agentMessage): array
    {
        $exit = $exit === null ? null : (int) $exit;
        $all = $text."\n".$agentMessage;
        $jsonCode = strtoupper((string) ($result['code'] ?? ''));
        if (! in_array($jsonCode, self::BOOTSTRAP_CODES, true) && preg_match('/^[A-Z_]+$/', (string) ($result['error'] ?? ''))) {
            $jsonCode = (string) $result['error'];
        }
        $code = match (true) {
            str_contains((string) $agentMessage, 'non-root user') => 'EXEC_USER_REFUSED',
            in_array($jsonCode, self::BOOTSTRAP_CODES, true) => $jsonCode,
            in_array($exit, [2, 126], true) && stripos($all, 'permission denied') !== false => 'EXEC_PERMISSION',
            $kind === 'bootstrap' && $exit === 5 => 'LICENCE_FAILED',
            (bool) preg_match('/SQLSTATE\[HY000\] \[(2002|2003|2006|1045)\]|Connection refused|Unable to connect to (the )?database|Can.t connect to (local )?(MySQL|MariaDB)|getaddrinfo .*db-/i', $all) => 'DB_UNREACHABLE',
            $exit === 124 => 'TIMEOUT',
            (bool) preg_match('/No such container|is not running/i', $all) => 'CONTAINER_NOT_RUNNING',
            $kind === 'licence' => 'LICENCE_FAILED',
            default => $kind === 'bootstrap' ? 'BOOTSTRAP_FAILED' : 'EXEC_FAILED',
        };
        $label = ['bootstrap' => 'enterprise:bootstrap', 'licence' => 'license:refresh', 'status' => 'enterprise:status'][$kind] ?? $kind;
        $said = trim((string) ($result['message'] ?? $result['error'] ?? ''));
        $message = $said !== '' && $said !== $jsonCode ? $said : $label.' failed (exit '.($exit ?? '?').')';
        if ($code === 'DB_UNREACHABLE') {
            $message = $label.' failed: the database did not answer';
        } elseif ($said === '' || $said === $jsonCode) {
            $lines = collect(explode("\n", trim($this->tail($dep, $all, 60))))->filter(fn ($l) => trim($l) !== '');
            $last = $lines->last(fn ($l) => preg_match('/denied|error|fail|exception|fatal|cannot|refused/i', $l)) ?? $lines->last();
            $last && $message .= ': '.trim($last);
        }
        $diag = ['message' => Str::limit($this->redact($dep, $message), 250), 'code' => $code, 'hint' => self::HINTS[$code], 'detail' => $this->tail($dep, $all, 60)];
        if (! empty($result['fields']) && is_array($result['fields'])) {
            $diag['fields'] = json_decode($this->redact($dep, (string) json_encode($result['fields'])), true) ?? [];
        }

        return $diag;
    }

    /** The last lines of command output, redacted: secrets, key=… pairs and base64 blobs (the bootstrap payload) removed. */
    public function tail(?EnterpriseDeployment $dep, string $text, int $lines = 60): string
    {
        $text = (string) preg_replace('/printf %s \S+/', 'printf %s [payload]', $text);
        $text = (string) preg_replace('#[A-Za-z0-9+/]{60,}={0,2}#', '[redacted]', $text);
        $text = (string) preg_replace('/(\b[\w.-]*(?:key|password|passwd|secret|token)[\w.-]*["\']?\s*[:=]\s*["\']?)[^\s"\',}]+/i', '$1[redacted]', $text);
        $out = implode("\n", array_slice(explode("\n", rtrim($text)), -$lines));

        return Str::limit($this->redact($dep, $out), 8000);
    }

    /** The last JSON object a command printed (spark may print warnings first). */
    public static function lastJson(string $text): ?array
    {
        $text = trim($text);
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        foreach (array_reverse(explode("\n", $text)) as $line) {
            $d = json_decode(trim($line), true);
            if (is_array($d)) {
                return $d;
            }
        }
        $start = strpos($text, '{');

        return $start !== false && is_array($d = json_decode(substr($text, $start), true)) ? $d : null;
    }

    public function act(EnterpriseDeployment $dep, string $action, array $params = []): array
    {
        if (in_array($dep->status, ['deleted', 'purged', 'queued'], true) || ! $dep->app_application_id) {
            throw ApiException::conflict("The deployment is {$dep->status}; {$action} is not possible.");
        }

        return $this->tenant->as($dep->organization_id, function () use ($dep, $action, $params) {
            $jobs = [];
            if ($action === 'redeploy') {
                if (! empty($params['version'])) {
                    $dep->update(['version' => $params['version']]);
                }
                foreach (array_filter([$dep->app_application_id, $dep->worker_application_id]) as $id) {
                    $app = Application::findOrFail($id);
                    $app->update(['image' => self::imageOf($dep), 'source' => array_merge((array) $app->source, ['image' => self::imageOf($dep)])]);
                    $jobs[] = $this->deployments->start($app->fresh(), User::find(auth()->id()), 'redeploy')->job_id;
                }
                $this->step($dep, 'redeploy', 'running', 'Redeploying '.self::imageOf($dep), 'Redeploy');
                $this->reviveAfterRedeploy($dep);
            } else {
                $roles = $action === 'restart' ? (! empty($params['container']) ? [$params['container']] : ['app', 'worker']) : ['database', 'redis', 'app', 'worker'];
                $containers = $this->containersOf($dep);
                if ($action === 'stop') {
                    $containers = array_reverse($containers, true);
                }
                foreach ($containers as $role => $c) {
                    if ($c && in_array($role, $roles, true)) {
                        $jobs[] = $this->containers->perform($c, $action)->id;
                    }
                }
                if ($action === 'stop') {
                    $this->setStatus($dep, 'stopped');
                } elseif ($action === 'start' && $dep->status === 'stopped') {
                    $this->setStatus($dep, $dep->activated_at ? 'active' : ($this->stepStatus($dep, 'setup') === 'running' ? 'awaiting_setup' : 'provisioning'));
                }
            }
            $this->log("enterprise.deployment.{$action}", $dep, $params);

            return ['action' => $action, 'job_ids' => $jobs, 'status' => $dep->fresh()->status];
        });
    }

    /** DELETE: stop everything, keep every volume. Purge is a separate, explicit call. */
    public function delete(EnterpriseDeployment $dep): EnterpriseDeployment
    {
        if (in_array($dep->status, ['deleted', 'purged'], true)) {
            return $dep;
        }
        $this->tenant->as($dep->organization_id, function () use ($dep) {
            foreach (array_reverse($this->containersOf($dep), true) as $c) {
                $c && $this->containers->perform($c, 'stop');
            }
        });
        $dep->update(['deleted_at' => now()]);
        $this->setStatus($dep, 'deleted');
        $this->log('enterprise.deployment.delete', $dep, []);

        return $dep->fresh();
    }

    /** Irreversible: containers, volumes (data!), databases, domains and the project go. */
    public function purge(EnterpriseDeployment $dep): EnterpriseDeployment
    {
        if ($dep->status !== 'deleted') {
            throw ApiException::conflict('Delete the deployment first; purge removes the data of a deleted deployment only.');
        }
        $this->tenant->as($dep->organization_id, function () use ($dep) {
            $server = Server::allTenants()->find($dep->server_id);
            foreach ($this->containersOf($dep) as $c) {
                $c && $this->containers->perform($c, 'remove', ['keep_volumes' => false]);
            }
            if ($server) {
                $volumes = collect(self::profile($dep)['volumes'])->keys()->map(fn ($s) => 'ent-'.$dep->slug.'-'.$s)
                    ->merge(Database::whereIn('id', array_filter([$dep->database_id, $dep->redis_id]))->get()->map(fn ($d) => 'db-'.Str::slug($d->name).'-data'));
                foreach ($volumes as $v) {
                    $this->bus->dispatch($server, 'volume.remove', ['name' => $v, 'force' => true]);
                }
            }
            foreach (array_filter([$dep->app_application_id, $dep->worker_application_id]) as $id) {
                if ($app = Application::find($id)) {
                    Domain::where('application_id', $app->id)->get()->each->delete();
                    $app->update(['status' => 'deleted']);
                    $app->delete();
                }
            }
            Database::whereIn('id', array_filter([$dep->database_id, $dep->redis_id]))->get()->each(function (Database $d) {
                Secret::whereKey($d->secret_id)->delete();
                $d->delete();
            });
            Project::whereKey($dep->project_id)->delete();
        });
        $dep->update(['purged_at' => now()]);
        $this->setStatus($dep, 'purged');
        $this->log('enterprise.deployment.purge', $dep, []);

        return $dep->fresh();
    }

    /** @return array<string, ?Container> role => container */
    public function containersOf(EnterpriseDeployment $dep): array
    {
        $db = Database::allTenants()->whereIn('id', array_filter([$dep->database_id, $dep->redis_id]))->get()->keyBy('id');
        $byApp = fn ($id) => $id ? Container::allTenants()->where('application_id', $id)->orderByDesc('updated_at')->first() : null;

        return [
            'database' => isset($db[$dep->database_id]) ? $db[$dep->database_id]->resolveContainer() : null,
            'redis' => isset($db[$dep->redis_id]) ? $db[$dep->redis_id]->resolveContainer() : null,
            'app' => $byApp($dep->app_application_id),
            'worker' => $byApp($dep->worker_application_id),
        ];
    }

    public function logs(EnterpriseDeployment $dep, string $role, int $tail): array
    {
        $c = $this->containersOf($dep)[$role] ?? null;
        if (! $c) {
            throw ApiException::conflict("The deployment has no {$role} container yet.");
        }
        $out = $this->tenant->as($dep->organization_id, fn () => $this->containers->logs($c, max(1, min(2000, $tail))));

        return ['container' => $role, 'name' => $c->name, 'lines' => array_map(fn ($l) => $this->redact($dep, (string) $l), $out['lines']), 'fetched_at' => $out['fetched_at']];
    }

    /** Known secret values and obvious credentials never leave in logs or errors. */
    public function redact(?EnterpriseDeployment $dep, string $text): string
    {
        $values = [];
        if ($dep) {
            foreach (array_filter([$dep->database_id, $dep->redis_id]) as $id) {
                $values[] = Secret::allTenants()->find(Database::allTenants()->find($id)?->secret_id)?->value;
            }
            foreach (EnvVar::whereIn('application_id', array_filter([$dep->app_application_id, $dep->worker_application_id]))->where('secret', true)->get() as $v) {
                $values[] = (string) $v->value;
            }
        }
        foreach (array_filter(array_unique($values), fn ($v) => is_string($v) && strlen($v) >= 6) as $v) {
            $text = str_replace($v, '[redacted]', $text);
        }

        return (string) preg_replace('/((?:password|passwd|secret|token|api[_-]?key|licen[cs]e[_-]?key)["\']?\s*[:=]\s*["\']?)[^\s"\',}]+/i', '$1[redacted]', $text);
    }

    public function present(EnterpriseDeployment $dep): array
    {
        $server = Server::allTenants()->find($dep->server_id);
        $containers = collect($this->containersOf($dep))->map(fn (?Container $c, $role) => $c ? [
            'role' => $role, 'name' => $c->name, 'state' => $c->state, 'health' => $c->health,
            'cpu_pct' => $c->cpu_pct, 'mem_mb' => $c->mem_mb, 'started_at' => $c->started_at?->toIso8601ZuluString(),
        ] : ['role' => $role, 'name' => null, 'state' => 'absent', 'health' => null, 'cpu_pct' => null, 'mem_mb' => null, 'started_at' => null])->values();
        $size = $this->sizeOf($dep);
        $domainView = function (?string $name) {
            $d = $name ? Domain::allTenants()->where('name', $name)->first() : null;

            return $d ? ['name' => $d->name, 'dns_status' => self::dnsState($d->dns_status), 'https_status' => self::tlsState($d->https_status),
                'dns_raw' => $d->dns_status, 'https_raw' => $d->https_status ?? 'pending',
                'records' => $d->platform_subdomain ? [] : rescue(fn () => $this->domains->recordsWithStatus($d), [], false)] : null;
        };
        $custom = $domainView($dep->custom_domain);
        $customLive = $custom && $custom['dns_status'] === 'ok' && $custom['https_status'] === 'ok';

        return [
            'id' => $dep->id,
            'external_id' => $dep->external_id,
            'customer_name' => $dep->customer_name,
            'slug' => $dep->slug,
            'kind' => $dep->kind ?: 'server',
            'plan' => ($dep->kind ?: 'server') === 'cms' ? self::cmsPlan((array) $dep->plan) : null,
            'version' => $dep->version,
            'image' => self::imageOf($dep),
            'size' => $dep->size,
            'status' => $dep->status,
            'status_reason' => $dep->status_reason,
            'project_id' => $dep->project_id,
            'node' => $server ? ['id' => $server->id, 'name' => $server->name, 'region' => $server->region] : null,
            'urls' => [
                'app' => 'https://'.($customLive ? $dep->custom_domain : $dep->hostname),
                'platform' => 'https://'.$dep->hostname,
                'custom' => $dep->custom_domain ? 'https://'.$dep->custom_domain : null,
                'login' => 'https://'.($customLive ? $dep->custom_domain : $dep->hostname).'/login',
                'panel' => rtrim((string) config('platform.panel_url'), '/').'/admin/projects/'.$dep->project_id,
            ],
            'health' => $this->health($containers->all(), $dep->kind ?: 'server'),
            'domain' => $domainView($dep->hostname),
            'custom_domain' => $custom,
            'steps' => $dep->steps ?? [],
            'errors' => collect($dep->steps ?? [])->where('status', 'failed')->map(fn ($s) => ['step' => $s['name'], 'message' => $s['message'],
                'detail' => $s['detail'] ?? null, 'code' => $s['code'] ?? null, 'hint' => $s['hint'] ?? (isset($s['code']) ? (self::HINTS[$s['code']] ?? null) : null),
                'at' => $s['finished_at']] + (isset($s['fields']) ? ['fields' => $s['fields']] : []))->values(),
            'containers' => $containers,
            'resources' => [
                'cpu_pct' => round((float) $containers->sum('cpu_pct'), 1),
                'ram_mb' => (int) $containers->sum('mem_mb'),
                'ram_limit_mb' => (int) (($size['app_ram_mb'] ?? 0) + ($size['worker_ram_mb'] ?? 0) + ($size['db_ram_mb'] ?? 0) + ($size['redis_ram_mb'] ?? 0)),
                'cpu_limit' => (float) (($size['app_cpus'] ?? 0) + ($size['worker_cpus'] ?? 0)),
                'disk_gb' => $size['disk_gb'] ?? null,
                'node_disk_pct' => $server?->disk_pct,
            ],
            'limits' => [
                'size' => $dep->limits ? (isset($dep->limits['package']) ? 'package' : 'custom') : $dep->size,
                'package' => $dep->limits['package'] ?? null,
                'cpus' => (float) ($size['app_cpus'] ?? 0), 'ram_mb' => (int) ($size['app_ram_mb'] ?? 0),
                'worker_cpus' => (float) ($size['worker_cpus'] ?? 0), 'worker_ram_mb' => (int) ($size['worker_ram_mb'] ?? 0),
                'disk_gb' => $size['disk_gb'] ?? null, 'fpm_max_children' => (int) ($size['fpm_max_children'] ?? 0),
            ],
            'login' => [
                'url' => 'https://'.($customLive ? $dep->custom_domain : $dep->hostname).'/login',
                'admin_email' => $dep->bootstrap_result['admin_email'] ?? $dep->bootstrap_result['administrator']['email'] ?? null,
            ],
            'domains' => $this->domainList($dep),
            'app_status' => $dep->app_status,
            'bootstrapped' => self::bootstrapped($dep->app_status),
            'bootstrap' => $dep->bootstrap_result,
            'created_at' => $dep->created_at?->toIso8601ZuluString(),
            'updated_at' => $dep->updated_at?->toIso8601ZuluString(),
            'activated_at' => $dep->activated_at?->toIso8601ZuluString(),
            'deleted_at' => $dep->deleted_at?->toIso8601ZuluString(),
            'purged_at' => $dep->purged_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * ok: every container running and none unhealthy; down: the web container is not running;
     * degraded: anything in between.
     */
    public function health(array $containers, string $kind = 'server'): string
    {
        $by = collect($containers)->keyBy('role');
        if (($by['app']['state'] ?? null) !== 'running') {
            return 'down';
        }
        $roles = $kind === 'cms' ? ['app', 'database'] : ['app', 'worker', 'database', 'redis'];
        $ok = collect($roles)->every(fn ($r) => ($by[$r]['state'] ?? null) === 'running' && ! in_array($by[$r]['health'] ?? null, ['unhealthy', 'starting'], true));

        return $ok ? 'ok' : 'degraded';
    }

    /** Periodic (`enterprise:sync`): advance every deployment that is still moving. */
    public function sync(): int
    {
        $n = 0;
        EnterpriseDeployment::whereIn('status', ['provisioning', 'awaiting_setup', 'configuring', 'active'])->chunkById(50, function ($deps) use (&$n) {
            foreach ($deps as $dep) {
                try {
                    $this->advance($dep);
                    $n++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
        rescue(fn () => app(EnterpriseRunReportService::class)->sweep());

        return $n;
    }

    // --- part E: versions, nodes, resize, metrics, domains, licence refresh, retry -----------

    /** Tags of the enterprise image the node reported through a direct `docker images` (cached). */
    public function scannedTags(Server $server): array
    {
        return (array) (\Illuminate\Support\Facades\Cache::get('enterprise.images.'.$server->id)['tags'] ?? []);
    }

    /**
     * Ask the node for its images through the agent (host-mode cron.exec), at most once per
     * $every seconds. Independent of the heartbeat inventory, which can lag on a busy node.
     * A scan still waiting for the agent is returned instead of queueing another one, so a node
     * that is offline does not collect a pile of scans to run when it comes back.
     */
    public function scanImages(Server $server, int $every = 0): ?Job
    {
        $pendingKey = 'enterprise.images.pending.'.$server->id;
        if ($pendingId = \Illuminate\Support\Facades\Cache::get($pendingKey)) {
            $pending = Job::allTenants()->find($pendingId);
            if ($pending && ! $pending->isFinished() && $pending->created_at?->gt(now()->subSeconds((int) config('enterprise.images_pending_ttl', 600)))) {
                return $pending;
            }
        }
        $lock = 'enterprise.images.scan.'.$server->id;
        if ($every > 0 && ! \Illuminate\Support\Facades\Cache::add($lock, 1, $every)) {
            return null;
        }
        $job = $this->jobs->create('enterprise.exec', ['execute'], $server, ['kind' => 'images', 'server_id' => $server->id], null, $server->organization_id);
        $this->bus->dispatch($server, 'cron.exec', [
            'mode' => 'host', 'command' => (string) config('enterprise.images_command').' '.escapeshellarg((string) config('enterprise.image')), 'timeout' => 60,
        ], $job);
        \Illuminate\Support\Facades\Cache::put($pendingKey, $job->id, (int) config('enterprise.images_pending_ttl', 600));

        return $job;
    }

    private function imagesScanned(AgentCommand $command, Job $job, array $out): void
    {
        $exit = $out['exit_code'] ?? ($command->status === 'succeeded' ? 0 : null);
        if ($exit === null || (int) $exit !== 0) {
            $this->jobs->fail($job, Str::limit((string) ($command->message ?: ($out['output'] ?? 'docker images failed')), 250));

            return;
        }
        $repo = (string) config('enterprise.image');
        $tags = collect(preg_split('/\R/', (string) ($out['output'] ?? '')))->map(fn ($l) => trim($l))
            ->filter(fn ($l) => str_starts_with($l, $repo.':') && ! str_ends_with($l, ':<none>'))->unique()->values()->all();
        \Illuminate\Support\Facades\Cache::put('enterprise.images.'.$job->payload['server_id'], ['tags' => $tags, 'checked_at' => now()->toIso8601ZuluString()], now()->addDay());
        $this->jobs->succeed($job, ['tags' => count($tags)]);
    }

    /**
     * Scan these nodes now and wait (bounded) for their agents to answer: the Updates tab's Refresh.
     * Returns one row per node: state scanned | failed | timeout (the scan stays queued and its
     * answer still lands in the cache when the agent picks it up).
     */
    public function refreshImages(iterable $servers, ?int $timeout = null): array
    {
        $timeout ??= (int) config('enterprise.images_refresh_timeout', 20);
        $interval = max(50, (int) config('enterprise.images_refresh_poll_ms', 500));
        $jobs = [];
        $rows = [];
        foreach ($servers as $server) {
            $job = rescue(fn () => $this->scanImages($server), report: true);
            $rows[$server->id] = ['id' => $server->id, 'name' => $server->name, 'state' => $job ? 'pending' : 'failed', 'error' => $job ? null : 'The scan could not be queued.'];
            $job && $jobs[$server->id] = $job->id;
        }
        for ($i = (int) ceil($timeout * 1000 / $interval); $jobs && $i > 0; $i--) {
            \Illuminate\Support\Sleep::for($interval)->milliseconds();
            foreach (Job::allTenants()->whereIn('id', array_values($jobs))->get() as $job) {
                if ($job->isFinished()) {
                    $sid = array_search($job->id, $jobs, true);
                    $rows[$sid]['state'] = $job->status === 'succeeded' ? 'scanned' : 'failed';
                    $rows[$sid]['error'] = $job->status === 'succeeded' ? null : ($job->error ?? 'docker images failed');
                    unset($jobs[$sid]);
                }
            }
        }
        foreach ($jobs as $sid => $_) {
            $rows[$sid]['state'] = 'timeout';
            $rows[$sid]['error'] = "The node's agent did not answer within {$timeout}s; the list updates when it does.";
        }
        foreach ($rows as $sid => $row) {
            $rows[$sid]['scanned_at'] = \Illuminate\Support\Facades\Cache::get('enterprise.images.'.$sid)['checked_at'] ?? null;
        }

        return array_values($rows);
    }

    /**
     * Periodic (`enterprise:images`): scan every node an enterprise deployment runs on, plus the
     * tagged enterprise nodes, so a newly `docker load`ed tag shows without anyone asking.
     * Nodes whose agent has not been heard from recently are skipped.
     */
    public function scanDeploymentNodes(): int
    {
        $ids = EnterpriseDeployment::whereNotIn('status', ['deleted', 'purged'])->whereNotNull('server_id')->distinct()->pluck('server_id');
        $tag = (string) config('enterprise.node_tag');
        $servers = Server::allTenants()->whereIn('id', $ids->all())->get()
            ->concat(Server::allTenants()->get()->filter(fn (Server $s) => $tag !== '' && in_array($tag, (array) ($s->tags ?? []), true) && $s->hasRole('app')))
            ->unique('id');
        $offline = now()->subSeconds((int) config('enterprise.images_offline_after', 600));
        $n = 0;
        foreach ($servers as $server) {
            if (! $server->last_heartbeat_at || $server->last_heartbeat_at->lt($offline)) {
                continue;
            }
            rescue(function () use ($server, &$n) {
                $this->scanImages($server, max(30, (int) config('enterprise.images_scan_every', 110))) && $n++;
            }, report: true);
        }

        return $n;
    }

    /** Enterprise nodes for the organisation (tagged first, as placement does). */
    public function enterpriseNodes(string $orgId)
    {
        return $this->preferTagged($this->candidateNodes($orgId));
    }

    /**
     * Nodes whose images make up the version list: the enterprise nodes plus every node an
     * enterprise deployment of the organisation runs on (a deployment placed on an untagged node
     * by node_id, e.g. node-05, gets its images from there, not from the tagged node).
     */
    public function versionNodes(string $orgId, ?EnterpriseDeployment $dep = null)
    {
        $ids = EnterpriseDeployment::where('organization_id', $orgId)->whereNotIn('status', ['deleted', 'purged'])
            ->whereNotNull('server_id')->distinct()->pluck('server_id');
        $dep?->server_id && $ids->push($dep->server_id);
        $own = $ids->isEmpty() ? collect() : Server::allTenants()->whereIn('id', $ids->unique()->all())->get();
        $nodes = $this->enterpriseNodes($orgId)->concat($own)->unique('id');

        // The deployment's own node first: its tags are the ones it can update to.
        return $dep?->server_id ? $nodes->sortBy(fn (Server $s) => $s->id === $dep->server_id ? 0 : 1)->values() : $nodes->values();
    }

    /**
     * GET versions: worksuite-server tags on the enterprise nodes and the deployments' nodes, from the
     * heartbeat inventory merged with the direct scan. A node whose scan is older than images_stale_after
     * is scanned again (the answer then arrives on a later call; `enterprise:images` keeps it fresh and
     * the Updates tab's Refresh waits for it). With $dep, each version says whether it is on that
     * deployment's node (on_node) — only those can be deployed there.
     */
    public function versions(string $orgId, ?EnterpriseDeployment $dep = null): array
    {
        $repo = (string) config('enterprise.image');
        $stale = (int) config('enterprise.images_stale_after', 300);
        $byTag = [];
        $nodes = [];
        foreach ($this->versionNodes($orgId, $dep) as $server) {
            $inventory = \App\Models\Image::allTenants()->where('server_id', $server->id)->get(['repository', 'tags', 'size_mb', 'docker_created_at'])
                ->flatMap(fn ($i) => collect((array) ($i->tags ?? []))->map(fn ($t) => ['tag' => $t, 'size_mb' => $i->size_mb, 'created' => $i->docker_created_at?->toIso8601ZuluString()]))
                ->filter(fn ($t) => str_starts_with($t['tag'], $repo.':'));
            $scan = \Illuminate\Support\Facades\Cache::get('enterprise.images.'.$server->id);
            $inventoryStale = ! $server->last_heartbeat_at || $server->last_heartbeat_at->lt(now()->subSeconds($stale)) || $server->docker_error;
            $scanStale = ! $scan || \Illuminate\Support\Carbon::parse($scan['checked_at'])->lt(now()->subSeconds($stale));
            if ($scanStale) {
                rescue(fn () => $this->scanImages($server, 60), report: true);
            }
            $tags = $inventory->keyBy('tag');
            foreach ((array) ($scan['tags'] ?? []) as $t) {
                $tags[$t] ??= ['tag' => $t, 'size_mb' => null, 'created' => null];
            }
            foreach ($tags as $t) {
                $version = substr($t['tag'], strlen($repo) + 1);
                $byTag[$version] ??= ['version' => $version, 'published_at' => $t['created'], 'image' => $t['tag'], 'created' => $t['created'], 'size_mb' => $t['size_mb'], 'nodes' => [], 'node_ids' => []];
                $byTag[$version]['nodes'][] = $server->name;
                $byTag[$version]['node_ids'][] = $server->id;
                $byTag[$version]['created'] ??= $t['created'];
                $byTag[$version]['published_at'] ??= $t['created'];
                $byTag[$version]['size_mb'] ??= $t['size_mb'];
            }
            $nodes[] = ['id' => $server->id, 'name' => $server->name, 'inventory_at' => $server->last_heartbeat_at?->toIso8601ZuluString(),
                'inventory_stale' => (bool) $inventoryStale, 'scanned_at' => $scan['checked_at'] ?? null,
                'deployment_node' => $dep?->server_id === $server->id];
        }
        $node = $dep?->server_id ? collect($nodes)->firstWhere('id', $dep->server_id) : null;
        if ($dep) {
            foreach ($byTag as $v => $row) {
                // No known node (never placed): any node counts, as before.
                $on = ! $dep->server_id || in_array($dep->server_id, $row['node_ids'], true);
                $byTag[$v]['on_node'] = $on;
                $byTag[$v]['not_on_node'] = $on ? null : 'Not on '.($node['name'] ?? 'this deployment\'s node').' yet: load it there (docker load), then Refresh.';
            }
        }
        $versions = collect($byTag)->sortByDesc(fn ($v) => [$v['version'] === 'latest' ? 0 : 1, $v['created'] ?? '', $v['version']])->values()->all();

        return ['image' => $repo, 'versions' => $versions, 'nodes' => $nodes] + ($dep ? ['deployment_node' => $node ? ['id' => $node['id'], 'name' => $node['name']] : null] : []);
    }

    /** GET nodes: eligible enterprise nodes with free CPU / RAM / disk. */
    public function nodes(string $orgId): array
    {
        return $this->enterpriseNodes($orgId)->map(function (Server $s) {
            $c = $this->scheduler->capacity($s);
            $why = $this->scheduler->ineligible($s, $c, 0, 0.0, false);

            return ['id' => $s->id, 'name' => $s->name, 'region' => $s->region, 'tags' => array_values((array) ($s->tags ?? [])),
                'status' => $s->status, 'eligible' => ! $why, 'reason' => $why ?: null,
                'cpu' => ['allocatable' => $c['allocatable_cpu'], 'free' => $c['free_cpu'], 'used_pct' => $s->cpu_pct],
                'ram_mb' => ['allocatable' => $c['allocatable_ram_mb'], 'free' => $c['free_ram_mb'], 'used_pct' => $s->ram_pct],
                'disk_gb' => ['total' => $s->disk_gb, 'free' => $c['free_disk_gb'], 'used_pct' => $s->disk_pct],
                'free' => ['cpus' => (float) $c['free_cpu'], 'ram_mb' => (int) $c['free_ram_mb'], 'disk_gb' => $c['free_disk_gb']],
                'containers' => $c['containers'], 'enterprise_deployments' => EnterpriseDeployment::where('server_id', $s->id)->whereNotIn('status', ['deleted', 'purged'])->count()];
        })->values()->all();
    }

    /** POST resize: a preset size, or custom web limits. Updates limits + FPM_MAX_CHILDREN and redeploys web + worker. */
    public function resize(EnterpriseDeployment $dep, array $in): EnterpriseDeployment
    {
        if (in_array($dep->status, ['deleted', 'purged', 'queued', 'stopped'], true) || ! $dep->app_application_id) {
            throw ApiException::conflict("The deployment is {$dep->status}; it cannot be resized now.");
        }
        $from = $this->sizeOf($dep);
        if (! empty($in['package'])) {
            $size = self::packageLimits($in['package']);
            if (($from['disk_gb'] ?? 0) > $size['disk_gb']) {
                throw ApiException::validation(['package' => ["Disk cannot shrink below {$from['disk_gb']} GB."]]);
            }
            $changes = ['size' => 'package', 'limits' => $size];
        } elseif (! empty($in['size'])) {
            $size = config('enterprise.sizes')[$in['size']];
            $changes = ['size' => $in['size'], 'limits' => null];
        } else {
            $size = $from;
            $b = (array) config('enterprise.custom_limits');
            isset($in['cpus']) && $size['app_cpus'] = (float) $in['cpus'];
            if (isset($in['ram_mb'])) {
                $size['app_ram_mb'] = (int) $in['ram_mb'];
                $size['fpm_max_children'] = max(4, intdiv((int) $in['ram_mb'], (int) ($b['mb_per_fpm_child'] ?? 80)));
            }
            isset($in['disk_gb']) && $size['disk_gb'] = (int) $in['disk_gb'];
            $size['label'] = 'Custom';
            $changes = ['limits' => $size];
        }
        $extraRam = ($size['app_ram_mb'] + $size['worker_ram_mb']) - ($from['app_ram_mb'] + $from['worker_ram_mb']);
        $extraCpu = ($size['app_cpus'] + $size['worker_cpus']) - ($from['app_cpus'] + $from['worker_cpus']);
        $server = Server::allTenants()->findOrFail($dep->server_id);
        if ($extraRam > 0 || $extraCpu > 0) {
            $c = $this->scheduler->capacity($server);
            if ($c['free_ram_mb'] < $extraRam || $c['free_cpu'] < $extraCpu) {
                throw ApiException::conflict("{$server->name} has {$c['free_ram_mb']} MB RAM and {$c['free_cpu']} CPU free; this resize needs {$extraRam} MB and {$extraCpu} CPU more.", ['reason' => 'no_capacity']);
            }
        }
        $dep->update($changes);
        $this->tenant->as($dep->organization_id, function () use ($dep, $size) {
            foreach (['app' => $dep->app_application_id, 'worker' => $dep->worker_application_id] as $role => $id) {
                if (! $id || ! ($app = Application::find($id))) {
                    continue;
                }
                $app->update(['memory_limit_mb' => $size[$role.'_ram_mb'], 'cpu_limit' => $size[$role.'_cpus']]);
                EnvVar::where('application_id', $app->id)->where('key', config('enterprise.env.fpm_max_children'))->get()->each->update(['value' => (string) ($size['fpm_max_children'] ?? 10)]);
                $this->deployments->start($app->fresh(), User::find(auth()->id()), 'redeploy');
            }
        });
        $label = ($size['label'] ?? 'Custom').": web {$size['app_cpus']} CPU / {$size['app_ram_mb']} MB, worker {$size['worker_cpus']} CPU / {$size['worker_ram_mb']} MB, {$size['disk_gb']} GB disk";
        $this->step($dep, 'resize', 'running', 'Resizing to '.$label, 'Resize');
        $this->step($dep, 'redeploy', 'running', 'Redeploying with the new limits', 'Redeploy');
        $this->reviveAfterRedeploy($dep);
        $this->log('enterprise.deployment.resize', $dep, ['size' => $dep->size, 'limits' => $dep->limits]);

        return $dep->fresh();
    }

    /**
     * 1.75.0 POST plan: move a WorkSuite CMS site to another hosting plan (Cloud's upgrade / downgrade between Basic,
     * Pro and Ultimate). The plan's variables (WSCMS_*) are rewritten on the web app and it is redeployed, so the CMS
     * turns the store on or off at its next request; a package (or the plan's own limits) resizes it in the same go.
     * The data volumes are untouched, so a downgrade hides the store but keeps its products and orders.
     */
    public function plan(EnterpriseDeployment $dep, array $in, ?array $package = null): EnterpriseDeployment
    {
        if (self::profile($dep)['kind'] !== 'cms') {
            throw ApiException::conflict('Only a WorkSuite CMS site has a hosting plan.');
        }
        if (in_array($dep->status, ['deleted', 'purged', 'queued'], true) || ! $dep->app_application_id) {
            throw ApiException::conflict("The site is {$dep->status}; its plan can change once it is provisioned.");
        }
        $plan = self::cmsPlan($in);
        $from = $this->sizeOf($dep);
        $size = self::cmsSize($plan, $package);
        if (($from['disk_gb'] ?? 0) > $size['disk_gb']) {
            // A downgrade never shrinks the disk: the data on it stays.
            $size['disk_gb'] = (int) $from['disk_gb'];
        }
        $server = Server::allTenants()->findOrFail($dep->server_id);
        $extraRam = $size['app_ram_mb'] - ($from['app_ram_mb'] ?? 0);
        $extraCpu = $size['app_cpus'] - ($from['app_cpus'] ?? 0);
        if ($extraRam > 0 || $extraCpu > 0) {
            $c = $this->scheduler->capacity($server);
            if ($c['free_ram_mb'] < $extraRam || $c['free_cpu'] < $extraCpu) {
                throw ApiException::conflict("{$server->name} has {$c['free_ram_mb']} MB RAM and {$c['free_cpu']} CPU free; this plan needs {$extraRam} MB and {$extraCpu} CPU more.", ['reason' => 'no_capacity']);
            }
        }
        $before = self::cmsPlan((array) $dep->plan);
        $dep->update(['plan' => $plan, 'size' => 'package', 'limits' => $size]);
        $this->tenant->as($dep->organization_id, function () use ($dep, $plan, $size) {
            $app = Application::findOrFail($dep->app_application_id);
            $app->update(['memory_limit_mb' => $size['app_ram_mb'], 'cpu_limit' => $size['app_cpus']]);
            foreach (self::cmsPlanEnv($plan) as $k => $v) {
                EnvVar::updateOrCreate(['application_id' => $app->id, 'key' => $k], ['value' => $v, 'secret' => false]);
            }
            $this->deployments->start($app->fresh(), User::find(auth()->id()), 'redeploy');
        });
        $this->step($dep, 'plan', 'succeeded', "{$before['label']} → {$plan['label']}".($plan['ecommerce'] ? ', online store on' : ', online store off'), 'Hosting plan');
        $this->step($dep, 'redeploy', 'running', 'Redeploying for the '.$plan['label'].' plan', 'Redeploy');
        $this->reviveAfterRedeploy($dep);
        $this->log('enterprise.deployment.plan', $dep, ['from' => $before['code'], 'to' => $plan['code'], 'ecommerce' => $plan['ecommerce']]);
        $this->enqueue($dep->fresh(), 'deployment.plan_changed', ['plan' => $plan]);

        return $dep->fresh();
    }

    /** A redeploy of a failed deployment puts it back on the step machine. */
    private function reviveAfterRedeploy(EnterpriseDeployment $dep): void
    {
        $dep->refresh();
        if ($dep->status !== 'failed') {
            return;
        }
        if ($dep->activated_at) {
            $this->setStatus($dep, 'active');

            return;
        }
        Application::allTenants()->whereIn('id', array_filter([$dep->app_application_id, $dep->worker_application_id]))->where('status', 'failed')->update(['status' => 'deploying']);
        foreach (self::profile($dep)['worker'] ? ['app', 'worker'] : ['app'] as $step) {
            $this->step($dep, $step, 'running', 'Redeploying '.self::imageOf($dep));
        }
        $this->setStatus($dep, 'provisioning');
    }

    /** GET metrics: CPU / RAM series of the deployment's containers and its volumes' disk use. */
    public function metrics(EnterpriseDeployment $dep, string $range): array
    {
        $range = isset(MetricsService::RANGES[$range]) ? $range : '1h';
        $since = MetricsService::since($range);
        $series = [];
        foreach ($this->containersOf($dep) as $role => $c) {
            $points = $c ? \App\Models\Metric::where('container_id', $c->id)->where('recorded_at', '>=', $since)->orderBy('recorded_at')->get(['cpu_pct', 'mem_mb', 'recorded_at']) : collect();
            $series[] = ['role' => $role, 'name' => $c?->name,
                'cpu' => $points->map(fn ($p) => ['t' => $p->recorded_at->toIso8601ZuluString(), 'v' => $p->cpu_pct])->values(),
                'ram' => $points->map(fn ($p) => ['t' => $p->recorded_at->toIso8601ZuluString(), 'v' => $p->mem_mb])->values()];
        }
        $names = collect(self::profile($dep)['volumes'])->keys()->map(fn ($s) => 'ent-'.$dep->slug.'-'.$s)
            ->merge(Database::allTenants()->whereIn('id', array_filter([$dep->database_id, $dep->redis_id]))->get()->map(fn ($d) => 'db-'.Str::slug($d->name).'-data'));
        $volumes = \App\Models\Volume::allTenants()->where('server_id', $dep->server_id)->whereIn('name', $names->all())->get(['name', 'size_gb'])
            // volumes.size_gb is what the agent reports; Cloud Admin wants megabytes.
            ->map(fn ($v) => (object) ['name' => $v->name, 'size_mb' => round((float) $v->size_gb * 1024, 1)]);
        $size = $this->sizeOf($dep);

        // Cloud Admin's combined series: one point per heartbeat, summed over the containers.
        $disk = round((float) $volumes->sum('size_mb') / 1024, 2);
        $combined = [];
        foreach ($series as $c) {
            foreach ($c['cpu'] as $i => $pt) {
                $at = $pt['t'];
                $combined[$at] ??= ['at' => $at, 'cpu_percent' => 0.0, 'memory_mb' => 0.0, 'disk_gb' => $disk];
                $combined[$at]['cpu_percent'] = round($combined[$at]['cpu_percent'] + (float) $pt['v'], 1);
                $combined[$at]['memory_mb'] = round($combined[$at]['memory_mb'] + (float) ($c['ram'][$i]['v'] ?? 0), 1);
            }
        }
        ksort($combined);

        return [
            'range' => $range,
            'series' => array_values($combined),
            'containers' => $series,
            'disk' => ['used_mb' => round((float) $volumes->sum('size_mb'), 1), 'limit_gb' => $size['disk_gb'] ?? null,
                'volumes' => $volumes->map(fn ($v) => ['name' => $v->name, 'size_mb' => $v->size_mb])->values()],
        ];
    }

    /** Every domain of the web app: the platform address first. */
    public function domainList(EnterpriseDeployment $dep): array
    {
        if (! $dep->app_application_id) {
            return [];
        }
        $primary = $dep->custom_domain ?: $dep->hostname;

        return Domain::allTenants()->where('application_id', $dep->app_application_id)->orderBy('created_at')->get()
            ->sortBy(fn ($d) => $d->name === $dep->hostname ? 0 : 1)->map(fn (Domain $d) => $this->domainShape($dep, $d, $primary))->values()->all();
    }

    public static function dnsState(?string $s): string
    {
        return $s === 'verified' ? 'ok' : (in_array($s, ['failed', 'error', 'conflict'], true) ? 'failed' : 'pending');
    }

    public static function tlsState(?string $s): string
    {
        return $s === 'active' ? 'ok' : (in_array($s, ['failed', 'error'], true) ? 'failed' : 'pending');
    }

    /** Cloud Admin's domain shape: {domain, status, primary, tls_status, kind, records[{type,name,value,ttl}], checked_at, error}. */
    private function domainShape(EnterpriseDeployment $dep, Domain $d, string $primary): array
    {
        $kind = $d->name === $dep->hostname ? 'platform' : 'custom';
        $published = (array) (collect($dep->steps ?? [])->firstWhere('name', $kind === 'platform' ? 'domain' : 'custom_domain')['dns'] ?? []);
        $bad = collect($published)->first(fn ($r) => in_array($r['status'] ?? '', ['conflict', 'failed'], true) && ($r['name'] ?? '') === $d->name);
        $records = $d->platform_subdomain ? [] : rescue(fn () => $this->domains->recordsWithStatus($d), [], false);

        return [
            'domain' => $d->name, 'name' => $d->name, 'kind' => $kind, 'primary' => $d->name === $primary,
            'status' => $bad ? 'failed' : self::dnsState($d->dns_status), 'tls_status' => self::tlsState($d->https_status),
            'dns_raw' => $d->dns_status, 'https_raw' => $d->https_status ?? 'pending',
            // purpose: routing | ownership | www | certificate; status: verified | missing | unchecked.
            'records' => collect($records)->map(fn ($r) => ['type' => $r['type'], 'name' => $r['name'], 'value' => $r['value'], 'ttl' => $r['ttl'] ?? 300,
                'purpose' => $r['purpose'], 'status' => $r['status']])->values()->all(),
            'checked_at' => $d->updated_at?->toIso8601ZuluString(),
            'error' => $bad['message'] ?? null,
        ];
    }

    private function appDomain(EnterpriseDeployment $dep, string $name): Domain
    {
        $d = $dep->app_application_id ? Domain::allTenants()->where('application_id', $dep->app_application_id)->where('name', $name)->first() : null;
        if (! $d) {
            throw new ApiException('domain_not_found', "No domain {$name} on this deployment.", 404);
        }

        return $d;
    }

    public function addDomain(EnterpriseDeployment $dep, string $name): array
    {
        if (! $dep->app_application_id || in_array($dep->status, ['deleted', 'purged'], true)) {
            throw ApiException::conflict("The deployment is {$dep->status}; domains can be added once the server is up.");
        }
        $published = $this->tenant->as($dep->organization_id, function () use ($dep, $name) {
            $app = Application::findOrFail($dep->app_application_id);
            try {
                $d = $this->domains->create(['name' => $name, 'application_id' => $app->id, 'target_port' => $app->port]);
            } catch (ApiException $e) {
                throw ApiException::validation(['domain' => [$e->getMessage()]]);
            }

            return (array) ($d->publishedRecords ?? []);
        });
        $this->step($dep, 'custom_domain', 'running', trim('Waiting for DNS: '.$name.' '.(self::zoneSummary($published) ?? '')), 'Your own domain');
        $this->stepDns($dep, 'custom_domain', $published);
        $this->log('enterprise.domain.add', $dep, ['domain' => $name]);

        return $this->domainView($dep, $name);
    }

    public function verifyDomain(EnterpriseDeployment $dep, string $name): array
    {
        $d = $this->appDomain($dep, $name);
        $this->tenant->as($dep->organization_id, fn () => rescue(fn () => $this->domains->verify($d), report: false));
        $d->refresh();
        if ($name !== $dep->hostname) {
            $live = $d->dns_status === 'verified' && $d->https_status === 'active';
            $this->step($dep, 'custom_domain', $live ? 'succeeded' : 'running', $live ? "https://{$name} is live" : "DNS {$d->dns_status}, TLS ".($d->https_status ?? 'pending'), 'Your own domain');
        }

        return $this->domainView($dep, $name);
    }

    public function removeDomain(EnterpriseDeployment $dep, string $name): EnterpriseDeployment
    {
        if ($name === $dep->hostname) {
            throw ApiException::conflict('The platform address cannot be removed.');
        }
        $d = $this->appDomain($dep, $name);
        if ($dep->custom_domain === $name) {
            $this->switchPrimary($dep, null);
        }
        $d->delete();
        $this->log('enterprise.domain.remove', $dep, ['domain' => $name]);

        return $dep->fresh();
    }

    /** Make a domain the address: APP_URL follows and web is redeployed. */
    public function primaryDomain(EnterpriseDeployment $dep, string $name): EnterpriseDeployment
    {
        $d = $this->appDomain($dep, $name);
        if ($name !== $dep->hostname && ($d->dns_status !== 'verified' || $d->https_status !== 'active')) {
            throw ApiException::conflict("{$name} is not live yet (DNS {$d->dns_status}, TLS ".($d->https_status ?? 'pending').'); verify it first.');
        }
        $this->switchPrimary($dep, $name === $dep->hostname ? null : $name);
        $this->log('enterprise.domain.primary', $dep, ['domain' => $name]);

        return $dep->fresh();
    }

    private function switchPrimary(EnterpriseDeployment $dep, ?string $custom): void
    {
        $dep->update(['custom_domain' => $custom]);
        $this->tenant->as($dep->organization_id, function () use ($dep, $custom) {
            Domain::where('application_id', $dep->app_application_id)->get()->each(fn ($x) => $x->update(['is_primary' => $x->name === ($custom ?: $dep->hostname)]));
            // The queue worker (and any other app of the deployment) builds links in mail and
            // notifications from its own APP_URL: every app that carries it moves with the web app
            // and is redeployed, or queued e-mails keep pointing at the old host.
            $url = 'https://'.($custom ?: $dep->hostname);
            foreach ($this->baseUrlApps($dep) as $app) {
                EnvVar::where('application_id', $app->id)->where('key', self::baseUrlKey($dep))->get()->each->update(['value' => $url]);
                $this->deployments->start($app->fresh(), User::find(auth()->id()), 'redeploy');
            }
        });
        $this->step($dep, 'redeploy', 'running', 'Redeploying for https://'.($custom ?: $dep->hostname), 'Redeploy');
    }

    /**
     * The deployment's apps that carry the base URL (APP_URL): the web app first, then the worker and
     * any other app created for this deployment. The web app is always included.
     *
     * @return \Illuminate\Support\Collection<int, Application>
     */
    public function baseUrlApps(EnterpriseDeployment $dep)
    {
        $key = self::baseUrlKey($dep);
        // source is encrypted at rest, so the deployment id is matched after decryption.
        $others = Application::allTenants()->where('organization_id', $dep->organization_id)->where('id', '!=', $dep->app_application_id)->orderBy('created_at')->get()
            ->filter(fn (Application $a) => $a->id === $dep->worker_application_id || (($a->source['enterprise_deployment_id'] ?? null) === $dep->id))
            ->filter(fn (Application $a) => EnvVar::allTenants()->where('application_id', $a->id)->where('key', $key)->exists());

        return collect([Application::allTenants()->findOrFail($dep->app_application_id)])->concat($others)->unique('id')->values();
    }

    /**
     * Deployments whose other apps' APP_URL differs from the web app's (left behind by "Make primary"
     * before it updated the worker). Read-only: `enterprise:app-url-drift` lists them, `--fix` aligns
     * and redeploys.
     *
     * @return array<int, array{deployment: string, slug: string, app_url: ?string, drift: array<int, array{application_id: string, name: string, app_url: ?string}>}>
     */
    public function appUrlDrift(): array
    {
        $out = [];
        foreach (EnterpriseDeployment::query()->whereNotNull('app_application_id')->where('status', '!=', 'purged')->orderBy('slug')->get() as $dep) {
            $key = self::baseUrlKey($dep);
            $value = fn (string $appId) => EnvVar::allTenants()->where('application_id', $appId)->where('key', $key)->value('value');
            $web = $value($dep->app_application_id);
            $drift = $this->baseUrlApps($dep)->skip(1)->map(fn (Application $a) => ['application_id' => $a->id, 'name' => $a->name, 'app_url' => $value($a->id)])
                ->filter(fn ($a) => $a['app_url'] !== $web)->values()->all();
            if ($drift) {
                $out[] = ['deployment' => $dep->id, 'slug' => $dep->slug, 'app_url' => $web, 'drift' => $drift];
            }
        }

        return $out;
    }

    /** Sets the drifted apps' APP_URL to the web app's and redeploys each. Returns how many apps changed. */
    public function fixAppUrlDrift(EnterpriseDeployment $dep): int
    {
        $key = self::baseUrlKey($dep);
        $web = EnvVar::allTenants()->where('application_id', $dep->app_application_id)->where('key', $key)->value('value');
        $n = 0;
        $this->tenant->as($dep->organization_id, function () use ($dep, $key, $web, &$n) {
            foreach ($this->baseUrlApps($dep)->skip(1) as $app) {
                // The value is encrypted at rest, so it is compared after decryption, not in SQL.
                $vars = EnvVar::where('application_id', $app->id)->where('key', $key)->get()->filter(fn ($v) => $v->value !== $web);
                if ($vars->isEmpty() || $web === null) {
                    continue;
                }
                $vars->each->update(['value' => $web]);
                $this->deployments->start($app->fresh(), null, 'redeploy');
                $n++;
            }
        });
        $n && $this->log('enterprise.deployment.app_url_aligned', $dep, ['app_url' => $web, 'apps' => $n]);

        return $n;
    }

    private function domainView(EnterpriseDeployment $dep, string $name): array
    {
        return collect($this->domainList($dep))->firstWhere('domain', $name) ?? ['domain' => $name];
    }

    /** POST licence-refresh: re-read the licence inside the web container. */
    public function refreshLicence(EnterpriseDeployment $dep): array
    {
        $this->licenceAllowed($dep, 'the licence can be refreshed');
        $command = 'cd '.escapeshellarg((string) config('enterprise.workdir')).' && '.config('enterprise.licence_refresh_command');
        $job = $this->tenant->as($dep->organization_id, fn () => $this->exec($dep, 'licence', $command));
        $this->step($dep, 'licence_refresh', 'running', 'Refreshing the licence', 'Licence refresh');
        $this->log('enterprise.deployment.licence_refresh', $dep, []);

        return ['job_id' => $job->id, 'status' => $dep->fresh()->status];
    }

    /**
     * POST licence-activate {key}: activate a WorkSuite Server key (WS-XXXX-XXXX-XXXX-XXXX-XXXX) inside the web
     * container, then re-pull it — `license:refresh` with the key in WORKSUITE_LICENSE_KEY (base64 in the command, decoded in the
     * container), so it is in no log (the command is redacted once it has run).
     */
    public function activateLicence(EnterpriseDeployment $dep, string $key): array
    {
        $key = strtoupper(trim($key));
        if (! preg_match('/^WS(-[A-Z0-9]{4}){5}$/', $key)) {
            throw ApiException::validation(['key' => ['A WorkSuite Server licence key looks like WS-XXXX-XXXX-XXXX-XXXX-XXXX.']]);
        }
        $this->licenceAllowed($dep, 'a licence can be activated');
        // The key travels as WORKSUITE_LICENSE_KEY (decoded inside the container), not `--key -`: CodeIgniter's CLI
        // parser drops a bare "-" option value, so license:refresh saw no key and answered LICENSE_NONE.
        $command = 'cd '.escapeshellarg((string) config('enterprise.workdir')).' && WORKSUITE_LICENSE_KEY="$(printf %s '.base64_encode($key).' | base64 -d)" '.config('enterprise.licence_refresh_command');
        $job = $this->tenant->as($dep->organization_id, fn () => $this->exec($dep, 'licence', $command));
        $this->step($dep, 'licence_refresh', 'running', 'Activating the licence', 'Licence refresh');
        $this->log('enterprise.deployment.licence_activate', $dep, ['key_last4' => substr($key, -4)]);

        return ['job_id' => $job->id, 'status' => $dep->fresh()->status];
    }

    /** The app's license:refresh JSON (never the key: only the masked form), kept on the step for Cloud's Licence tab. */
    private function stepResult(EnterpriseDeployment $dep, string $name, ?array $result): void
    {
        if (! is_array($result)) {
            return;
        }
        $keep = array_intersect_key($result, array_flip(['ok', 'action', 'status', 'license_status', 'license_id', 'key_masked', 'edition', 'organization', 'expires_at', 'max_users', 'update_eligible', 'last_validated_at', 'grace_ends_at', 'error', 'message']));
        $steps = $dep->fresh()->steps ?? [];
        foreach ($steps as &$st) {
            if ($st['name'] === $name) {
                $st['result'] = $keep;
            }
        }
        unset($st);
        $dep->update(['steps' => $steps]);
    }

    public const RETRYABLE = ['image', 'database', 'redis', 'app', 'worker', 'domain', 'custom_domain', 'bootstrap', 'licence', 'licence_refresh', 'redeploy', 'resize'];

    /** POST steps/{step}/retry: re-run one failed step. */
    public function retryStep(EnterpriseDeployment $dep, string $step): EnterpriseDeployment
    {
        if (! in_array($step, self::RETRYABLE, true)) {
            throw ApiException::validation(['step' => ["{$step} cannot be retried."]]);
        }
        if ($this->stepStatus($dep, $step) !== 'failed') {
            throw ApiException::conflict("The {$step} step has not failed.");
        }
        if (in_array($dep->status, ['deleted', 'purged', 'stopped'], true)) {
            throw ApiException::conflict("The deployment is {$dep->status}.");
        }
        $this->tenant->as($dep->organization_id, function () use ($dep, $step) {
            switch ($step) {
                case 'database':
                case 'redis':
                    // Drop the failed container record; advance creates it again on the same data volume.
                    $col = $step === 'database' ? 'database_id' : 'redis_id';
                    if ($db = Database::find($dep->{$col})) {
                        if ($c = $db->resolveContainer()) {
                            $c->delete();
                        }
                        Secret::whereKey($db->secret_id)->delete();
                        $db->delete();
                    }
                    $dep->update([$col => null]);
                    $this->step($dep, $step, 'running', 'Retrying');
                    break;
                case 'app':
                case 'worker':
                case 'redeploy':
                case 'resize':
                    foreach (array_filter([$dep->app_application_id, $dep->worker_application_id]) as $id) {
                        if (in_array($step, ['redeploy', 'resize'], true) || $id === ($step === 'app' ? $dep->app_application_id : $dep->worker_application_id)) {
                            Application::whereKey($id)->where('status', 'failed')->update(['status' => 'deploying']);
                            $this->deployments->start(Application::findOrFail($id), User::find(auth()->id()), 'redeploy');
                        }
                    }
                    $this->step($dep, $step, 'running', 'Retrying: redeploying '.self::imageOf($dep));
                    break;
                case 'bootstrap':
                    // The panel never keeps the bootstrap payload (it carries the administrator's password).
                    throw new ApiException('bootstrap_needs_payload', 'The setup settings are not kept by the panel, so the bootstrap cannot be re-run from here; Cloud re-posts configure with the wizard settings.', 409, [], [
                        'hint' => 'Ask the customer to finish the setup wizard again (Cloud Admin → Restart setup).',
                    ]);
                case 'licence':
                case 'licence_refresh':
                    $this->exec($dep, 'licence', 'cd '.escapeshellarg((string) config('enterprise.workdir')).' && '.config('enterprise.licence_refresh_command'));
                    $this->step($dep, 'licence_refresh', 'running', 'Refreshing the licence', 'Licence refresh');
                    $step === 'licence' && $this->step($dep, 'licence', 'running', 'Retrying the licence', 'Licence');
                    break;
                default: // image, domain, custom_domain: the machine re-checks them
                    $this->step($dep, $step, 'running', 'Retrying');
            }
        });
        $dep->refresh();
        if ($dep->status === 'failed') {
            $this->setStatus($dep, $dep->activated_at ? 'active' : 'provisioning');
        }
        $this->log('enterprise.deployment.retry', $dep, ['step' => $step]);
        rescue(fn () => $this->advance($dep->fresh()), report: true);

        return $dep->fresh();
    }

    // --- steps, status, webhooks -------------------------------------------------------------

    public function stepStatus(EnterpriseDeployment $dep, string $name): ?string
    {
        return collect($dep->steps ?? [])->firstWhere('name', $name)['status'] ?? null;
    }

    public function step(EnterpriseDeployment $dep, string $name, string $status, ?string $message = null, ?string $label = null, array $diag = []): void
    {
        $steps = $dep->steps ?? [];
        $now = now()->toIso8601ZuluString();
        $i = collect($steps)->search(fn ($s) => $s['name'] === $name);
        if ($i === false) {
            $steps[] = ['name' => $name, 'label' => $label ?? self::STEPS[$name] ?? ucfirst($name), 'status' => 'pending', 'started_at' => null, 'finished_at' => null, 'message' => null];
            $i = count($steps) - 1;
        } elseif (in_array($steps[$i]['status'], ['succeeded', 'failed'], true) && $status === 'running' && in_array($name, ['redeploy', 'bootstrap', 'custom_domain'], true)) {
            $steps[$i]['finished_at'] = null;
            $steps[$i]['started_at'] = null;
        }
        $diag = $status === 'failed' ? array_intersect_key($diag, array_flip(['code', 'hint', 'detail', 'fields'])) : [];
        $had = array_intersect_key($steps[$i], array_flip(['code', 'hint', 'detail', 'fields']));
        if ($steps[$i]['status'] === $status && $steps[$i]['message'] === $message && ($diag === [] || $had == $diag)) {
            return;
        }
        $steps[$i] = array_diff_key($steps[$i], $had) + $diag;
        $steps[$i]['status'] = $status;
        $steps[$i]['message'] = $message;
        $steps[$i]['started_at'] ??= $now;
        $steps[$i]['finished_at'] = in_array($status, ['succeeded', 'failed'], true) ? $now : null;
        $dep->update(['steps' => $steps]);
    }

    private function fail(EnterpriseDeployment $dep, string $step, string $message, array $diag = []): void
    {
        $this->step($dep, $step, 'failed', $message, null, $diag);
        $dep->update(['status_reason' => $message]);
        $this->setStatus($dep, 'failed');
    }

    public function setStatus(EnterpriseDeployment $dep, string $status): void
    {
        if ($dep->status === $status) {
            return;
        }
        $from = $dep->status;
        $dep->update(['status' => $status] + (in_array($status, ['active', 'awaiting_setup', 'provisioning'], true) ? ['status_reason' => null] : []));
        $this->enqueue($dep->fresh(), 'deployment.status', ['previous_status' => $from]);
        rescue(fn () => app(EnterpriseRunReportService::class)->provisioningFinished($dep->fresh(), $from, $status));
    }

    public function enqueue(EnterpriseDeployment $dep, string $event, array $extra = []): ?EnterpriseWebhook
    {
        if (! $dep->callback_url) {
            return null;
        }

        return EnterpriseWebhook::create([
            'enterprise_deployment_id' => $dep->id, 'event' => $event, 'next_attempt_at' => now(),
            'payload' => ['event' => $event, 'occurred_at' => now()->toIso8601ZuluString(), 'deployment' => $this->present($dep)] + $extra,
        ]);
    }

    private function log(string $action, EnterpriseDeployment $dep, array $meta): void
    {
        $this->audit->log($action, 'EnterpriseDeployment', $dep->id, $meta + ['external_id' => $dep->external_id], $dep->organization_id);
    }
}
