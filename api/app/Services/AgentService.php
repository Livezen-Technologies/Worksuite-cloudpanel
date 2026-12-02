<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Agent;
use App\Models\AgentCertificate;
use App\Models\AgentEvent;
use App\Models\Container;
use App\Models\EnrollmentToken;
use App\Models\Image;
use App\Models\Metric;
use App\Models\Network;
use App\Models\Server;
use App\Models\Volume;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Agent protocol (SRS 6.4, docs/API.md). */
class AgentService
{
    /** Matches the agent's own cap, so a host with very many mounts cannot bloat the row. */
    private const MAX_DISKS = 32;

    public function __construct(private CommandBus $bus, private AuditLogger $audit) {}

    public function enroll(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $enrollment = EnrollmentToken::allTenants()->where('token_hash', hash('sha256', $data['token']))->lockForUpdate()->first();
            if (! $enrollment || $enrollment->used_at || $enrollment->expires_at->isPast()) {
                throw new ApiException('unauthenticated', 'The enrolment token is invalid, expired or already used. Generate a new one in the panel.', 401);
            }
            $enrollment->update(['used_at' => now()]);
            $server = Server::allTenants()->findOrFail($enrollment->server_id);
            $facts = $data['facts'] ?? [];
            $server->update(array_filter([
                'hostname' => $data['hostname'] ?? null,
                'os' => $facts['os'] ?? null,
                'kernel' => $facts['kernel'] ?? null,
                'docker_version' => $facts['docker_version'] ?? null,
                'cpu_cores' => $facts['cpu_cores'] ?? null,
                'ram_mb' => $facts['ram_mb'] ?? null,
                'disk_gb' => $facts['disk_gb'] ?? null,
                'arch' => $facts['arch'] ?? null,
                'ip' => $server->ip ?: request()?->ip(),
            ], fn ($v) => $v !== null));

            $secret = Str::random(64);
            $hmacKey = bin2hex(random_bytes(32));
            Agent::allTenants()->where('server_id', $server->id)->delete();
            $agent = Agent::create([
                'organization_id' => $server->organization_id,
                'server_id' => $server->id,
                'secret_hash' => hash('sha256', $secret),
                'hmac_key' => $hmacKey,
                'enrolled_at' => now(),
            ]);
            $certificate = ! empty($data['csr']) ? $this->signCsr($agent, $data['csr']) : null;
            $this->audit->log('agent.enrolled', 'servers', $server->id, ['hostname' => $server->hostname], $server->organization_id, null, 'agent');

            return array_filter([
                'server_id' => $server->id,
                'agent_secret' => $secret,
                'hmac_key' => $hmacKey,
                'heartbeat_interval' => config('platform.heartbeat_interval'),
                'certificate' => $certificate,
            ], fn ($v) => $v !== null);
        });
    }

    /** Heartbeat: store stats, reconcile inventory, return signed pending commands. */
    public function heartbeat(Agent $agent, array $data): array
    {
        $server = Server::allTenants()->findOrFail($agent->server_id);
        $stats = $data['stats'] ?? [];
        $now = now();

        DB::transaction(function () use ($server, $agent, $data, $stats, $now) {
            $wasOffline = in_array($server->status, ['offline', 'pending'], true);
            $server->fill([
                'agent_version' => $data['agent_version'] ?? $server->agent_version,
                'cpu_pct' => $stats['cpu_pct'] ?? null,
                'ram_pct' => $stats['ram_pct'] ?? null,
                'disk_pct' => $stats['disk_pct'] ?? null,
                'disks' => self::disks($stats['disks'] ?? null),
                'net_rx' => $stats['net_rx'] ?? null,
                'net_tx' => $stats['net_tx'] ?? null,
                'docker_error' => $data['docker_error'] ?? null,
                'last_heartbeat_at' => $now,
            ])->save();
            $agent->update(['last_seen_at' => $now, 'version' => $data['agent_version'] ?? $agent->version]);
            if ($wasOffline) {
                AgentEvent::create(['organization_id' => $server->organization_id, 'server_id' => $server->id, 'type' => 'connected', 'data' => ['agent_version' => $data['agent_version'] ?? null], 'created_at' => $now]);
            }

            Metric::create([
                'organization_id' => $server->organization_id, 'server_id' => $server->id,
                'cpu_pct' => $stats['cpu_pct'] ?? null, 'ram_pct' => $stats['ram_pct'] ?? null, 'disk_pct' => $stats['disk_pct'] ?? null,
                'net_rx' => $stats['net_rx'] ?? null, 'net_tx' => $stats['net_tx'] ?? null, 'recorded_at' => $now,
            ]);

            // null lists mean "Docker unreachable": keep the last known inventory.
            if (is_array($data['containers'] ?? null)) {
                $this->reconcileContainers($server, $data['containers'], $now);
            }
            // Agents built before CloudPanel 1.30.0 sent an empty list when the list call timed out on a busy node
            // (the stats phase spent the inventory budget). A node running containers always has
            // images, and Docker always has its default networks: an empty list there is "unknown".
            $running = collect((array) ($data['containers'] ?? []))->contains(fn ($c) => ($c['state'] ?? null) === 'running');
            if (is_array($data['images'] ?? null) && ($data['images'] !== [] || ! $running)) {
                $this->reconcileImages($server, $data['images']);
            }
            if (is_array($data['networks'] ?? null) && $data['networks'] !== []) {
                $this->reconcileNetworks($server, $data['networks']);
            }
            if (is_array($data['volumes'] ?? null)) {
                $this->reconcileVolumes($server, $data['volumes']);
            }
        });

        return array_filter([
            'commands' => $this->bus->deliver($server, $agent->hmac_key),
            'relay_url' => config('security.relay.secret') ? config('security.relay.agent_url') : null,
        ], fn ($v) => $v !== null);
    }

    private function reconcileContainers(Server $server, array $reported, Carbon $now): void
    {
        $seen = [];
        $reportedIds = array_values(array_filter(array_column($reported, 'docker_id')));
        foreach ($reported as $c) {
            if (empty($c['docker_id'])) {
                continue;
            }
            $seen[] = $c['docker_id'];
            $name = ltrim($c['name'] ?? $c['docker_id'], '/');
            // Exact docker_id first: during a recreate deploy the old container and the new placeholder
            // (docker_id null) share a name, and the placeholder must not take over the old id.
            $row = Container::allTenants()->where('server_id', $server->id)->where('docker_id', $c['docker_id'])->first()
                ?? Container::allTenants()->where('server_id', $server->id)->whereNull('docker_id')->where('name', $name)->first()
                // Recreated by Docker (compose up, a redeploy, a manual `docker rm` + run): same name on the
                // same server, new docker_id. Keep the row and its id so databases.container_id and other
                // references stay valid, instead of deleting it below and inserting a new one. Only a row
                // whose docker_id is no longer reported qualifies, so a live container is never taken over.
                ?? Container::allTenants()->where('server_id', $server->id)->where('name', $name)
                    ->whereNotNull('docker_id')->whereNotIn('docker_id', $reportedIds ?: [''])->orderByDesc('updated_at')->first()
                ?? new Container(['organization_id' => $server->organization_id, 'server_id' => $server->id]);
            $state = $c['state'] ?? 'unknown';
            $row->fill([
                'docker_id' => $c['docker_id'],
                'name' => $name,
                'image' => $c['image'] ?? '',
                'state' => $state,
                'health' => ($c['health'] ?? '') ?: null,
                'cpu_pct' => $c['cpu_pct'] ?? null,
                'mem_mb' => $c['mem_mb'] ?? null,
                'ports' => $c['ports'] ?? [],
                'docker_created_at' => isset($c['created']) ? $this->time($c['created']) : null,
                'labels' => $c['labels'] ?? null,
                // Inspect-only detail: limits, the user the process runs as and the
                // restart policy. Older agents omit these, so keep what we have.
                'spec' => array_filter([
                    'user' => $c['user'] ?? null,
                    // Agent 1.59+ inspected the container when restart_count is present; an empty or missing
                    // policy from it is Docker's default, which behaves as "no" (agent 1.66 sends "no" itself).
                    'restart_policy' => ($c['restart_policy'] ?? '') !== '' ? $c['restart_policy'] : (array_key_exists('restart_count', $c) ? 'no' : null),
                    'cpus' => $c['cpus'] ?? null,
                    'memory_mb' => $c['mem_limit_mb'] ?? null,
                ], fn ($v) => $v !== null && $v !== '' && $v !== 0.0) ?: ($row->spec ?? null),
            ]);
            if ($state === 'running' && ($row->getOriginal('state') !== 'running' || ! $row->started_at)) {
                $row->started_at = $now;
            }
            if ($state === 'running') {
                $row->stopped_by_panel_at = null;   // running again: a later exit is judged on its own
            }
            // DEVOPS 1c (agent 1.3.0+): restarts, exit code and OOM kills, so a restart loop or an OOM kill is
            // visible to the checks. Older agents omit them, which keeps the last known value.
            if (array_key_exists('restart_count', $c)) {
                $row->restart_count = max(0, (int) $c['restart_count']);
                $row->exit_code = isset($c['exit_code']) ? (int) $c['exit_code'] : null;
                $row->oom_killed = (bool) ($c['oom_killed'] ?? false);
                $row->finished_at = ! empty($c['finished_at']) ? $this->time($c['finished_at']) : null;
                if (! empty($c['started_at'])) {
                    $row->started_at = $this->time($c['started_at']);
                }
            }
            if (! $row->application_id && str_starts_with($name, 'app-')) {
                $row->application_id = \App\Models\Application::allTenants()->where('organization_id', $server->organization_id)->where('name', substr($name, 4))->value('id');
            }
            $row->save();
            if ($state === 'running' && $row->cpu_pct !== null) {
                Metric::create(['organization_id' => $server->organization_id, 'server_id' => $server->id, 'container_id' => $row->id, 'cpu_pct' => $row->cpu_pct, 'mem_mb' => $row->mem_mb, 'recorded_at' => $now]);
            }
        }
        // Containers gone from Docker are removed, except ones still being created.
        Container::allTenants()->where('server_id', $server->id)
            ->where(fn ($q) => $q->whereNotIn('docker_id', $seen ?: [''])->whereNotNull('docker_id'))
            ->delete();
    }

    private function reconcileImages(Server $server, array $reported): void
    {
        $seen = [];
        foreach ($reported as $i) {
            if (empty($i['id'])) {
                continue;
            }
            $seen[] = $i['id'];
            $tags = $i['tags'] ?? [];
            $first = $tags[0] ?? null;
            Image::allTenants()->updateOrCreate(
                ['server_id' => $server->id, 'docker_id' => $i['id']],
                ['organization_id' => $server->organization_id, 'tags' => $tags, 'repository' => $first ? preg_replace('/:[^:\/]+$/', '', $first) : null,
                    'digest' => $i['digest'] ?? $i['id'], 'size_mb' => $i['size_mb'] ?? null, 'docker_created_at' => isset($i['created']) ? $this->time($i['created']) : null],
            );
        }
        Image::allTenants()->where('server_id', $server->id)->whereNotIn('docker_id', $seen ?: [''])->delete();
    }

    private function reconcileNetworks(Server $server, array $reported): void
    {
        $seen = [];
        foreach ($reported as $n) {
            if (empty($n['name'])) {
                continue;
            }
            $seen[] = $n['name'];
            Network::allTenants()->updateOrCreate(
                ['server_id' => $server->id, 'name' => $n['name']],
                array_filter(['organization_id' => $server->organization_id, 'docker_id' => $n['id'] ?? null, 'driver' => $n['driver'] ?? 'bridge',
                    'scope' => $n['scope'] ?? null, 'internal' => (bool) ($n['internal'] ?? false), 'status' => 'active',
                    'subnet' => $n['subnet'] ?? null, 'gateway' => $n['gateway'] ?? null], fn ($v) => $v !== null),
            );
        }
        Network::allTenants()->where('server_id', $server->id)->whereNotIn('name', $seen ?: [''])->where('status', 'active')->delete();
    }

    private function reconcileVolumes(Server $server, array $reported): void
    {
        $seen = [];
        foreach ($reported as $v) {
            if (empty($v['name'])) {
                continue;
            }
            $seen[] = $v['name'];
            Volume::allTenants()->updateOrCreate(
                ['server_id' => $server->id, 'name' => $v['name']],
                array_filter([
                    'organization_id' => $server->organization_id,
                    'driver' => $v['driver'] ?? 'local',
                    'mountpoint' => $v['mountpoint'] ?? null,
                    'status' => 'active',
                    'used_by' => $v['used_by'] ?? null,
                    // Agents report megabytes; the column is gigabytes.
                    'size_gb' => isset($v['size_mb']) ? round($v['size_mb'] / 1024, 2) : null,
                ], fn ($x) => $x !== null),
            );
        }
        Volume::allTenants()->where('server_id', $server->id)->whereNotIn('name', $seen ?: [''])->where('status', 'active')->where('type', 'volume')->delete();
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_numeric($value) ? Carbon::createFromTimestamp((int) $value) : Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Normalise the per-mount disk list. The agent is authenticated, but the
     * list is still shaped and bounded here so one odd host cannot store an
     * unbounded blob or push text into the column.
     */
    private static function disks(mixed $reported): ?array
    {
        if (!is_array($reported) || $reported === []) {
            return null;
        }
        $out = [];
        foreach ($reported as $d) {
            if (!is_array($d) || !isset($d['mount']) || !is_string($d['mount'])) {
                continue;
            }
            $out[] = [
                'mount' => mb_substr($d['mount'], 0, 255),
                'device' => isset($d['device']) && is_string($d['device']) ? mb_substr($d['device'], 0, 128) : null,
                'fstype' => isset($d['fstype']) && is_string($d['fstype']) ? mb_substr($d['fstype'], 0, 32) : null,
                'size_mb' => (int) ($d['size_mb'] ?? 0),
                'used_mb' => (int) ($d['used_mb'] ?? 0),
                'used_pct' => round(min(100, max(0, (float) ($d['used_pct'] ?? 0))), 1),
            ];
            if (count($out) >= self::MAX_DISKS) {
                break;
            }
        }

        return $out ?: null;
    }

    /** Issues a client certificate bound to server+org (SEC-003; verified via the proxy, see AgentCertificateService). */
    private function signCsr(Agent $agent, string $csrPem): ?string
    {
        try {
            return app(AgentCertificateService::class)->sign($agent, $csrPem)[0];
        } catch (\Throwable) {
            return null;
        }
    }
}
