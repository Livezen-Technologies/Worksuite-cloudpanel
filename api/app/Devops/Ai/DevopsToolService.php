<?php

namespace App\Devops\Ai;

use App\Contracts\DomainProbe;
use App\Devops\CheckRunner;
use App\Exceptions\ApiException;
use App\Models\AiAction;
use App\Models\Alert;
use App\Models\Application;
use App\Models\BackupJob;
use App\Models\BackupPolicy;
use App\Models\Container;
use App\Models\Deployment;
use App\Models\DevopsCheckResult;
use App\Models\Domain;
use App\Models\EnterpriseDeployment;
use App\Models\Metric;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * DEVOPS phase 1b: the staff DevOps MCP catalogue (docs/devops-agent/PLAN.md §6). Every tool is typed (JSON Schema,
 * additionalProperties false), read only, and answers about the fleet the panel already knows. There is no shell, no
 * file write, no free command, and no tool that changes a server: phase 2 adds plans that a person approves.
 *
 * Outside text (logs, HTTP answers, deployment output) is redacted (Redactor) and wrapped in the untrusted envelope.
 * Network probes only reach domains the panel serves, never an arbitrary URL. Every call is an ai_actions row.
 */
class DevopsToolService
{
    public const MAX_LOG_LINES = 300;

    public function __construct(private Redactor $redactor, private DomainProbe $probe) {}

    /** @return array<string, array{description:string, schema:array}> */
    public function tools(): array
    {
        $obj = fn (array $props = [], array $required = []) => ['type' => 'object', 'properties' => (object) $props, 'additionalProperties' => false] + ($required ? ['required' => $required] : []);
        $str = fn (string $d, int $max = 200) => ['type' => 'string', 'description' => $d, 'maxLength' => $max];

        return [
            'server.list' => ['description' => 'List every enrolled server: name, IP, status, agent version, CPU/RAM/disk use, tags.', 'schema' => $obj()],
            'server.health' => ['description' => 'One server: heartbeat age, Docker reachability, every mount\'s use, the latest check results for it.', 'schema' => $obj(['server' => $str('Server name or id')], ['server'])],
            'server.metrics' => ['description' => 'One server\'s CPU, RAM and root-disk samples over a window (hourly averages).', 'schema' => $obj(['server' => $str('Server name or id'), 'hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168]], ['server'])],
            'server.disk_usage' => ['description' => 'The largest directories under the backup, Docker, log and data roots of one server (sizes only). Asks the agent (1.3.0+); call again for the answer when it says queued.', 'schema' => $obj(['server' => $str('Server name or id')], ['server'])],
            'app.migrations' => ['description' => 'Ask a WorkSuite container which migrations have not run (spark migrate:pending, a fixed probe in agent 1.3.0+). Call again for the answer when it says queued.', 'schema' => $obj(['container' => $str('Container name or id')], ['container'])],
            'docker.list_containers' => ['description' => 'Containers with state, health, image, memory and app, optionally on one server.', 'schema' => $obj(['server' => $str('Server name or id (optional)')])],
            'docker.inspect' => ['description' => 'One container: state, health, image, limits, ports, app, restart attempts.', 'schema' => $obj(['container' => $str('Container name or id')], ['container'])],
            'docker.logs' => ['description' => 'The last log lines of a container, secrets redacted, as untrusted data. Asks the agent for fresh lines when the server is online.', 'schema' => $obj(['container' => $str('Container name or id'), 'tail' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LOG_LINES]], ['container'])],
            'deployment.list' => ['description' => 'Recent deployments (newest first), optionally of one app.', 'schema' => $obj(['app' => $str('App name or id (optional)'), 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]])],
            'deployment.logs' => ['description' => 'The log tail of one deployment, secrets redacted, as untrusted data.', 'schema' => $obj(['deployment' => $str('Deployment id', 64)], ['deployment'])],
            'enterprise.status' => ['description' => 'An enterprise WorkSuite server: version, health, migrations applied and pending, latest update.', 'schema' => $obj(['deployment' => $str('Slug, host name or id')], ['deployment'])],
            'dns.lookup' => ['description' => 'Ask the public resolvers for a record of a domain the panel serves.', 'schema' => $obj(['domain' => $str('Domain name'), 'type' => ['type' => 'string', 'enum' => ['A', 'AAAA', 'CNAME', 'TXT']]], ['domain'])],
            'ssl.inspect' => ['description' => 'The certificate a domain the panel serves presents on port 443.', 'schema' => $obj(['domain' => $str('Domain name')], ['domain'])],
            'http.probe' => ['description' => 'Follow the redirects of a domain the panel serves over https or http, one hop at a time (detects loops).', 'schema' => $obj(['domain' => $str('Domain name'), 'scheme' => ['type' => 'string', 'enum' => ['https', 'http']]], ['domain'])],
            'backup.status' => ['description' => 'Backup policies: last run, last success, last restore test.', 'schema' => $obj(['policy' => $str('Policy name or id (optional)')])],
            'incident.list' => ['description' => 'DevOps incidents (open by default).', 'schema' => $obj(['state' => ['type' => 'string', 'enum' => ['open', 'resolved', 'all']]])],
            'incident.get' => ['description' => 'One incident with its evidence, advice and any analysis.', 'schema' => $obj(['id' => $str('Incident id', 64)], ['id'])],
            'incident.analyze' => ['description' => 'Ask the model for a probable cause and next checks for one incident. Read only; uses the monthly DevOps AI budget.', 'schema' => $obj(['id' => $str('Incident id', 64)], ['id'])],
            'check.results' => ['description' => 'Latest results of the read-only checks, optionally one check or one status.', 'schema' => $obj(['check' => $str('Check key, e.g. node.disk', 64), 'status' => ['type' => 'string', 'enum' => ['ok', 'warn', 'fail', 'unknown']]])],
        ];
    }

    /**
     * Runs one tool and records it. Returns [status, result|message, action].
     *
     * @return array{0: string, 1: mixed, 2: AiAction}
     */
    public function call(User $user, string $organizationId, string $client, ?string $tokenId, string $tool, array $args): array
    {
        $def = $this->tools()[$tool] ?? null;
        $record = fn (string $status, $result = null, ?string $error = null) => AiAction::allTenants()->create([
            'organization_id' => $organizationId, 'user_id' => $user->id, 'token_id' => $tokenId, 'client' => mb_substr('devops:'.$client, 0, 120), 'tool' => $tool,
            'target' => $this->targetOf($args), 'arguments' => $args, 'status' => $status,
            'result' => is_array($result) ? $this->clip($result) : null, 'error' => $error ? mb_substr($error, 0, 500) : null,
        ]);
        if (! $def) {
            return ['refused', "Unknown tool {$tool}.", $record('refused', null, 'unknown tool')];
        }
        if ($bad = $this->invalid($def['schema'], $args)) {
            return ['refused', $bad, $record('refused', null, $bad)];
        }
        try {
            $out = $this->run($user, $organizationId, $tool, $args);
        } catch (ApiException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $msg = $e instanceof ApiException ? $e->getMessage() : 'Not found.';

            return ['failed', $msg, $record('failed', null, $msg)];
        } catch (\Throwable $e) {
            report($e);

            return ['failed', 'The tool failed.', $record('failed', null, 'The tool failed: '.Str::limit($e->getMessage(), 300))];
        }

        return ['done', $out, $record('done', $out)];
    }

    private function run(User $user, string $org, string $tool, array $a): array
    {
        return match ($tool) {
            'server.list' => Server::allTenants()->orderBy('name')->get()->map(fn (Server $s) => $this->serverRow($s))->all(),
            'server.health' => $this->serverHealth($this->server($a['server'])),
            'server.metrics' => $this->metrics($this->server($a['server']), (int) ($a['hours'] ?? 24)),
            'server.disk_usage' => $this->agentRead($this->server($a['server']), 'host.disk_usage', [], null),
            'app.migrations' => $this->probe($this->container($a['container']), 'worksuite.migrate_pending'),
            'docker.list_containers' => $this->containers(isset($a['server']) ? $this->server($a['server']) : null),
            'docker.inspect' => $this->inspect($this->container($a['container'])),
            'docker.logs' => $this->logs($this->container($a['container']), (int) ($a['tail'] ?? 100)),
            'deployment.list' => $this->deployments($a['app'] ?? null, (int) ($a['limit'] ?? 20)),
            'deployment.logs' => $this->deploymentLogs((string) $a['deployment']),
            'enterprise.status' => $this->enterprise((string) $a['deployment']),
            'dns.lookup' => ['domain' => $this->domain($a['domain'])->name, 'type' => $a['type'] ?? 'A',
                'resolvers' => $this->probe->propagation($this->domain($a['domain'])->name, (string) ($a['type'] ?? 'A'))],
            'ssl.inspect' => ['domain' => $this->domain($a['domain'])->name] + $this->probe->certificate($this->domain($a['domain'])->name),
            'http.probe' => $this->httpProbe($this->domain($a['domain']), (string) ($a['scheme'] ?? 'https')),
            'backup.status' => $this->backups($a['policy'] ?? null),
            'incident.list' => $this->incidents((string) ($a['state'] ?? 'open')),
            'incident.get' => $this->incident((string) $a['id']),
            'incident.analyze' => app(DevopsAnalyst::class)->analyze($this->alert((string) $a['id']), $user)['analysis'],
            'check.results' => DevopsCheckResult::allTenants()->when($a['check'] ?? null, fn ($q, $c) => $q->where('check_key', $c))
                ->when($a['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->orderBy('check_key')->limit(200)->get()
                ->map(fn ($r) => ['check' => $r->check_key, 'target' => $r->target_name ?? $r->target_id, 'status' => $r->status, 'summary' => $r->summary, 'checked_at' => $r->checked_at?->toIso8601ZuluString()])->all(),
        };
    }

    // ── lookups (names or ids; never a tenant-scoped find, the fleet spans organisations) ──────────────────────

    private function server(string $key): Server
    {
        return Server::allTenants()->where(fn ($q) => Str::isUuid($key) ? $q->whereKey($key) : $q->where('name', $key)->orWhere('ip', $key))->firstOrFail();
    }

    private function container(string $key): Container
    {
        return Container::allTenants()->where(fn ($q) => Str::isUuid($key) ? $q->whereKey($key) : $q->where('name', $key)->orWhere('docker_id', $key))->firstOrFail();
    }

    private function domain(string $name): Domain
    {
        $name = strtolower(trim($name, " .\t\n"));

        return Domain::allTenants()->where('name', $name)->first()
            ?? throw new ApiException('not_found', 'The panel does not serve that domain. Probes only reach domains in the panel.', 404);
    }

    private function alert(string $id): Alert
    {
        return Alert::allTenants()->where('source', 'devops')->whereKey($id)->firstOrFail();
    }

    // ── tools ──────────────────────────────────────────────────────────────────────────────────────────────────

    private function serverRow(Server $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'ip' => $s->ip, 'status' => $s->status, 'agent_version' => $s->agent_version, 'tags' => $s->tags,
            'cpu_pct' => (float) $s->cpu_pct, 'ram_pct' => (float) $s->ram_pct, 'disk_pct' => (float) $s->disk_pct, 'cpu_cores' => $s->cpu_cores, 'ram_mb' => $s->ram_mb,
            'last_heartbeat_at' => $s->last_heartbeat_at?->toIso8601ZuluString()];
    }

    private function serverHealth(Server $s): array
    {
        return $this->serverRow($s) + [
            'docker_error' => $s->docker_error ? $this->redactor->redact((string) $s->docker_error) : null,
            'disks' => $s->disks, 'docker_version' => $s->docker_version, 'os' => $s->os, 'maintenance' => (bool) $s->maintenance,
            'checks' => DevopsCheckResult::allTenants()->where('target_type', 'server')->where('target_id', $s->id)->get()
                ->map(fn ($r) => ['check' => $r->check_key, 'status' => $r->status, 'summary' => $r->summary])->all(),
        ];
    }

    private function metrics(Server $s, int $hours): array
    {
        $rows = Metric::query()->where('server_id', $s->id)->whereNull('container_id')->where('recorded_at', '>=', now()->subHours($hours))->orderBy('recorded_at')
            ->get(['recorded_at', 'cpu_pct', 'ram_pct', 'disk_pct']);
        $series = $rows->groupBy(fn ($r) => $r->recorded_at->format('Y-m-d H:00'))->map(fn ($g, $h) => ['hour' => $h,
            'cpu' => round((float) $g->avg('cpu_pct'), 1), 'ram' => round((float) $g->avg('ram_pct'), 1), 'disk' => round((float) $g->avg('disk_pct'), 1)])->values()->all();

        return ['server' => $s->name, 'hours' => $hours, 'samples' => $rows->count(), 'hourly' => $series];
    }

    private function containers(?Server $s): array
    {
        $apps = Application::allTenants()->pluck('name', 'id');
        $servers = Server::allTenants()->pluck('name', 'id');

        return Container::allTenants()->when($s, fn ($q) => $q->where('server_id', $s->id))->orderBy('name')->limit(500)->get()
            ->map(fn (Container $c) => ['id' => $c->id, 'name' => $c->name, 'server' => $servers[$c->server_id] ?? null, 'app' => $apps[$c->application_id] ?? null,
                'image' => $c->image, 'state' => $c->state, 'health' => $c->health, 'mem_mb' => (float) $c->mem_mb, 'cpu_pct' => (float) $c->cpu_pct])->all();
    }

    private function inspect(Container $c): array
    {
        $spec = (array) ($c->spec ?? []);

        return ['id' => $c->id, 'name' => $c->name, 'server' => Server::allTenants()->whereKey($c->server_id)->value('name'),
            'app' => $c->application_id ? Application::allTenants()->whereKey($c->application_id)->value('name') : null,
            'image' => $c->image, 'state' => $c->state, 'health' => $c->health, 'started_at' => $c->started_at?->toIso8601ZuluString(),
            'mem_mb' => (float) $c->mem_mb, 'cpu_pct' => (float) $c->cpu_pct, 'ports' => $c->ports,
            'limits' => array_intersect_key($spec, array_flip(['memory_mb', 'cpus', 'pids_limit', 'restart_policy'])),
            'auto_restart_attempts' => (int) $c->auto_restart_attempts, 'last_auto_restart_at' => $c->last_auto_restart_at?->toIso8601ZuluString(),
            // Environment values are never returned; only which variables exist.
            'env_keys' => self::envKeys((array) ($spec['env'] ?? [])),
        ];
    }

    private function logs(Container $c, int $tail): array
    {
        $tail = max(1, min(self::MAX_LOG_LINES, $tail));
        $server = Server::allTenants()->find($c->server_id);
        $online = $server && $server->last_heartbeat_at && $server->last_heartbeat_at->gt(now()->subSeconds((int) config('platform.offline_after_seconds', 90)));
        if ($online && $c->docker_id && (! $c->logs_fetched_at || $c->logs_fetched_at->lt(now()->subSeconds(30)))) {
            // A read-only agent command (container.logs); the answer lands in last_logs for the next call.
            rescue(fn () => app(\App\Services\ContainerService::class)->logs($c, $tail), report: false);
        }
        $lines = $c->last_logs ? array_slice(explode("\n", rtrim((string) $c->last_logs)), -$tail) : [];
        $text = $this->redactor->redact(implode("\n", $lines));

        return ['container' => $c->name, 'fetched_at' => $c->logs_fetched_at?->toIso8601ZuluString(), 'server_online' => (bool) $online,
            'log' => Untrusted::wrap('container log of '.$c->name, $text === '' ? [] : explode("\n", $text))];
    }

    private function deployments(?string $app, int $limit): array
    {
        $appRow = $app ? Application::allTenants()->where(fn ($q) => Str::isUuid($app) ? $q->whereKey($app) : $q->where('name', $app))->firstOrFail() : null;
        $names = Application::allTenants()->pluck('name', 'id');

        return Deployment::allTenants()->when($appRow, fn ($q) => $q->where('application_id', $appRow->id))->orderByDesc('created_at')->limit(max(1, min(50, $limit)))->get()
            ->map(fn (Deployment $d) => ['id' => $d->id, 'app' => $names[$d->application_id] ?? null, 'status' => $d->status, 'source' => $d->source, 'strategy' => $d->strategy,
                'image' => $d->image, 'created_at' => $d->created_at?->toIso8601ZuluString(), 'finished_at' => $d->finished_at?->toIso8601ZuluString()])->all();
    }

    private function deploymentLogs(string $id): array
    {
        $d = Deployment::allTenants()->whereKey($id)->firstOrFail();

        return ['deployment' => $d->id, 'status' => $d->status,
            'log' => Untrusted::wrap('deployment log', $this->redactor->redact(mb_substr((string) $d->logs_tail, -20000)))];
    }

    private function enterprise(string $key): array
    {
        $dep = EnterpriseDeployment::query()->where(fn ($q) => Str::isUuid($key) ? $q->whereKey($key) : $q->where('slug', $key)->orWhere('hostname', $key)->orWhere('custom_domain', $key))->firstOrFail();
        $status = (array) ($dep->app_status ?? []);
        $update = \App\Models\EnterpriseUpdate::query()->where('enterprise_deployment_id', $dep->id)->latest('created_at')->first();

        return ['slug' => $dep->slug, 'hostname' => $dep->hostname, 'custom_domain' => $dep->custom_domain, 'version' => $dep->version, 'status' => $dep->status,
            'app' => $this->redactor->redactArray(array_intersect_key($status, array_flip(['ok', 'version', 'commit', 'bootstrapped', 'health', 'migrations', 'checked_at']))),
            'status_checked_at' => $dep->status_checked_at?->toIso8601ZuluString(),
            'latest_update' => $update ? ['from' => $update->from_version, 'to' => $update->to_version, 'status' => $update->status, 'error' => $update->error ? $this->redactor->redact((string) $update->error) : null,
                'finished_at' => $update->finished_at?->toIso8601ZuluString()] : null];
    }

    private function httpProbe(Domain $d, string $scheme): array
    {
        $t = $this->probe->redirects(($scheme === 'http' ? 'http' : 'https').'://'.$d->name.'/', (int) config('devops.thresholds.redirect_max_hops', 10));

        return ['domain' => $d->name, 'outcome' => $t['outcome'], 'final_status' => $t['final_status'],
            'hops' => Untrusted::wrap('HTTP redirects of '.$d->name, $t['hops'])] + (isset($t['error']) ? ['error' => $t['error']] : []);
    }

    private function backups(?string $policy): array
    {
        return BackupPolicy::allTenants()->when($policy, fn ($q) => $q->where(fn ($w) => Str::isUuid($policy) ? $w->whereKey($policy) : $w->where('name', $policy)))
            ->orderBy('name')->limit(200)->get()->map(function (BackupPolicy $p) {
                $last = BackupJob::allTenants()->where('backup_policy_id', $p->id)->latest('created_at')->first();

                return ['id' => $p->id, 'name' => $p->name, 'enabled' => (bool) $p->enabled, 'schedule' => $p->schedule, 'destination' => $p->destination,
                    'last_status' => $last?->status, 'last_run_at' => $last?->created_at?->toIso8601ZuluString(), 'last_error' => $last?->error ? $this->redactor->redact((string) $last->error) : null,
                    'restore_test' => $p->last_restore_test_status, 'restore_tested_at' => $p->last_restore_test_at];
            })->all();
    }

    private function incidents(string $state): array
    {
        return Alert::allTenants()->where('source', 'devops')
            ->when($state === 'open', fn ($q) => $q->whereIn('status', ['open', 'acknowledged']))->when($state === 'resolved', fn ($q) => $q->where('status', 'resolved'))
            ->orderByDesc('last_seen_at')->limit(100)->get()
            ->map(fn (Alert $a) => ['id' => $a->id, 'check' => $a->check_key, 'severity' => $a->severity, 'status' => $a->status, 'title' => $a->title,
                'last_seen_at' => $a->last_seen_at?->toIso8601ZuluString(), 'occurrences' => (int) $a->occurrences])->all();
    }

    private function incident(string $id): array
    {
        $a = $this->alert($id);
        $ev = (array) ($a->evidence ?? []);
        $analysis = $ev['analysis'] ?? null;
        unset($ev['analysis']);

        return ['id' => $a->id, 'check' => $a->check_key, 'severity' => $a->severity, 'status' => $a->status, 'title' => $a->title, 'advice' => $a->message,
            'opened_at' => $a->created_at?->toIso8601ZuluString(), 'last_seen_at' => $a->last_seen_at?->toIso8601ZuluString(),
            'evidence' => Untrusted::wrap('check evidence', $this->redactor->redactArray($ev)), 'analysis' => $analysis];
    }

    /**
     * DEVOPS 1c: a read-only agent command (host.disk_usage, app.probe). The answer arrives asynchronously, so a
     * fresh result (15 minutes) is returned when there is one; otherwise one command is queued (never a second
     * while one is in flight, never to an offline server) and the caller is told to ask again.
     */
    private function agentRead(Server $s, string $type, array $payload, ?string $match): array
    {
        $recent = \App\Models\AgentCommand::allTenants()->where('server_id', $s->id)->where('type', $type)->where('created_at', '>=', now()->subMinutes(15))
            ->orderByDesc('created_at')->get()->first(fn ($c) => $match === null || (($c->payload['container'] ?? null) === $match));
        if ($recent && $recent->status === 'succeeded') {
            return ['server' => $s->name, 'state' => 'done', 'at' => $recent->finished_at?->toIso8601ZuluString(),
                'result' => Untrusted::wrap($type.' on '.$s->name, $this->redactor->redactArray((array) $recent->output))];
        }
        if ($recent && $recent->status === 'failed') {
            return ['server' => $s->name, 'state' => 'failed', 'message' => (string) $recent->message];
        }
        if ($recent) {
            return ['server' => $s->name, 'state' => 'queued', 'message' => 'Asked the agent '.$recent->created_at->diffForHumans().'; call again in a few seconds.'];
        }
        if (! $s->last_heartbeat_at || $s->last_heartbeat_at->lt(now()->subSeconds((int) config('platform.offline_after_seconds', 90)))) {
            return ['server' => $s->name, 'state' => 'offline', 'message' => "{$s->name} is offline; nothing was sent."];
        }
        app(\App\Services\CommandBus::class)->dispatch($s, $type, $payload);

        return ['server' => $s->name, 'state' => 'queued', 'message' => 'Asked the agent; call again in a few seconds.'];
    }

    private function probe(Container $c, string $probe): array
    {
        $server = Server::allTenants()->findOrFail($c->server_id);

        return ['container' => $c->name, 'probe' => $probe] + $this->agentRead($server, 'app.probe', ['container' => $c->name, 'probe' => $probe], $c->name);
    }

    /** @return list<string> the variable names only, never values */
    private static function envKeys(array $env): array
    {
        return array_values(array_is_list($env) ? array_map(fn ($e) => (string) strtok((string) $e, '='), $env) : array_map('strval', array_keys($env)));
    }

    // ── plumbing ───────────────────────────────────────────────────────────────────────────────────────────────

    /** A small JSON Schema check: required keys, no unknown keys, types, enums, bounds. */
    private function invalid(array $schema, array $args): ?string
    {
        $props = (array) ($schema['properties'] ?? []);
        foreach ((array) ($schema['required'] ?? []) as $r) {
            if (! array_key_exists($r, $args) || $args[$r] === '' || $args[$r] === null) {
                return "Missing argument {$r}.";
            }
        }
        foreach ($args as $k => $v) {
            $p = $props[$k] ?? null;
            if ($p === null) {
                return "Unknown argument {$k}.";
            }
            $p = (array) $p;
            if (($p['type'] ?? null) === 'string' && (! is_string($v) || mb_strlen($v) > (int) ($p['maxLength'] ?? 1000))) {
                return "Argument {$k} must be a short string.";
            }
            if (($p['type'] ?? null) === 'integer' && (! is_int($v) || $v < (int) ($p['minimum'] ?? PHP_INT_MIN) || $v > (int) ($p['maximum'] ?? PHP_INT_MAX))) {
                return "Argument {$k} is out of range.";
            }
            if (isset($p['enum']) && ! in_array($v, $p['enum'], true)) {
                return "Argument {$k} must be one of ".implode(', ', $p['enum']).'.';
            }
        }

        return null;
    }

    private function targetOf(array $args): ?string
    {
        foreach (['server', 'container', 'domain', 'deployment', 'app', 'id', 'policy', 'check'] as $k) {
            if (isset($args[$k]) && is_string($args[$k])) {
                return mb_substr($args[$k], 0, 200);
            }
        }

        return null;
    }

    private function clip(array $result): array
    {
        $json = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return strlen((string) $json) > 60000 ? ['truncated' => true, 'bytes' => strlen((string) $json)] : $result;
    }
}
