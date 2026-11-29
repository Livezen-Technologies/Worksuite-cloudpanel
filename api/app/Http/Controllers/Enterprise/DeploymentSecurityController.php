<?php

namespace App\Http\Controllers\Enterprise;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\EnterpriseDeployment;
use App\Models\FirewallBlockedIp;
use App\Models\FirewallIpList;
use App\Models\Project;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\BlockedIpService;
use App\Services\ServerFirewallService;
use App\Services\TraefikConfigService;
use App\Support\Tenant;
use Illuminate\Http\Request;

/**
 * Enterprise part F, Security tab → Blocked IPs (docs/ENTERPRISE_API.md "Blocked IPs"). Cloud Admin unblocks,
 * allow-lists and blocks addresses for ONE deployment:
 *
 * - unblock `auto:<ip>`: a CrowdSec ban. BlockedIpService::unblock sends `crowdsec.decisions {op: delete, ip}` to
 *   every ingress through the agent command bus (the agent runs `docker exec crowdsec cscli decisions delete --ip`
 *   as an argument list after net.ParseIP; no shell), and forgets the cached rows.
 * - unblock `manual:<id>`: a block entry of THIS deployment's project (firewall_ip_lists, project_id); removing it
 *   re-renders Traefik and CrowdSec.
 * - allow-list: a project-scoped allow entry, optionally expiring. CrowdSecConfigService turns it into the
 *   `dmp/allowlist` whitelist parser for the project's hosts, so CrowdSec does not ban it again there.
 * - block: a project-scoped block entry (Traefik deny router + a `dmp/block-*` CrowdSec scenario on the project's
 *   hosts) with a 1 h / 24 h / 7 d / 30 d expiry or none. Refused outright for the panel, the fleet's servers and
 *   private ranges; refused for an allow-listed address or the admin's own address unless overridden.
 *
 * Every action is audited on the deployment (who, address, deployment, note); Cloud Admin sends the person in
 * `actor`, since the token is the shared service account. Inputs are validated as IPs/CIDRs before anything runs.
 */
class DeploymentSecurityController extends Controller
{
    use FindsDeployment;

    public const DURATIONS = ['1h' => 60, '24h' => 1440, '7d' => 10080, '30d' => 43200, 'permanent' => null];

    public function __construct(private AuditLogger $audit, private BlockedIpService $blocked, private TraefikConfigService $traefik) {}

    private function project(EnterpriseDeployment $dep): Project
    {
        return ($dep->project_id ? Project::allTenants()->find($dep->project_id) : null)
            ?? throw new ApiException('project_unavailable', 'This deployment has no panel project (not created yet, or purged).', 409);
    }

    private static function actor(Request $request): ?string
    {
        $a = trim((string) $request->input('actor', ''));

        return $a === '' ? null : mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $a), 0, 120);
    }

    private function log(EnterpriseDeployment $dep, Request $request, string $action, array $meta): void
    {
        $actor = self::actor($request);
        $this->audit->log($action, 'enterprise_deployment', $dep->id, $meta + ['deployment' => $dep->slug, 'by' => $actor], $dep->organization_id, null, $actor ? "{$actor} (Cloud Admin)" : null);
    }

    private static function cidr(string $value, string $field = 'ip'): string
    {
        return FirewallIpList::normalise($value) ?? throw ApiException::validation([$field => ['Enter an IP address or a CIDR range, such as 203.0.113.7 or 2001:db8::/48.']]);
    }

    /** Whether two CIDR ranges share any address (v4 or v6). */
    public static function overlaps(string $a, string $b): bool
    {
        return FirewallIpList::contains($a, explode('/', $b)[0]) || FirewallIpList::contains($b, explode('/', $a)[0]);
    }

    private static function entry(FirewallIpList $e): array
    {
        return ['id' => $e->id, 'cidr' => $e->cidr, 'note' => $e->note, 'expires_at' => $e->expires_at, 'created_at' => $e->created_at,
            'active' => ! $e->expires_at || $e->expires_at->isFuture()];
    }

    private function lists(Project $project, string $list)
    {
        return FirewallIpList::allTenants()->where('organization_id', $project->organization_id)->where('project_id', $project->id)->where('list', $list);
    }

    /** POST security/blocked/unblock {keys: ["auto:<ip>" | "manual:<uuid>"], note?, actor?} — one or many (bulk). */
    public function unblock(Request $request, string $ref)
    {
        $dep = $this->find($ref);
        $project = $this->project($dep);
        $v = $request->validate(['keys' => 'required|array|min:1|max:100', 'keys.*' => 'required|string|max:80|distinct', 'note' => 'nullable|string|max:255', 'actor' => 'nullable|string|max:255']);
        $note = $v['note'] ?? null;
        // Validate every key before touching anything, so a bad key in a bulk request changes nothing.
        $plan = [];
        foreach ($v['keys'] as $i => $key) {
            [$kind, $id] = explode(':', $key, 2) + [1 => ''];
            if ($kind === 'auto') {
                $ip = FirewallIpList::normalise($id);
                if (! $ip || ! filter_var($id, FILTER_VALIDATE_IP)) {
                    throw ApiException::validation(["keys.{$i}" => ['Not an IP address.']]);
                }
                $plan[] = ['auto', $id, $id];
            } elseif ($kind === 'manual') {
                $e = $this->lists($project, 'block')->whereKey($id)->first() ?? throw new ApiException('entry_not_found', "No block entry {$id} on this deployment.", 404);
                $plan[] = ['manual', $e, $e->cidr];
            } else {
                throw ApiException::validation(["keys.{$i}" => ['Use auto:<ip> or manual:<id>.']]);
            }
        }
        $done = [];
        $pushed = false;
        foreach ($plan as [$kind, $target, $ip]) {
            if ($kind === 'auto') {
                $previous = FirewallBlockedIp::where('ip', $target)->get(['server_id', 'scenario', 'origin', 'expires_at'])->toArray();
                $this->blocked->unblock('auto:'.$target, $note);
                $this->log($dep, $request, 'enterprise.security.unblock', ['ip' => $ip, 'kind' => 'automatic', 'note' => $note, 'previous' => $previous]);
            } else {
                $this->log($dep, $request, 'enterprise.security.unblock', ['ip' => $ip, 'kind' => 'manual', 'note' => $note, 'previous' => ['note' => $target->note, 'expires_at' => $target->expires_at?->toIso8601String()]]);
                $target->delete();
                $pushed = true;
            }
            $done[] = $ip;
        }
        if ($pushed) {
            $this->traefik->push();
        }

        return $this->data(['unblocked' => $done, 'ingress_servers' => $this->traefik->ingressServers()->count()]);
    }

    /** POST security/blocked/allow {ip, key?, note?, expires_at?, actor?} — unblock (when key is given) and allow-list. */
    public function allow(Request $request, string $ref)
    {
        $dep = $this->find($ref);
        $project = $this->project($dep);
        $v = $request->validate(['ip' => 'required|string|max:64', 'key' => 'nullable|string|max:80', 'note' => 'nullable|string|max:255', 'expires_at' => 'nullable|date|after:now', 'actor' => 'nullable|string|max:255']);
        $cidr = self::cidr($v['ip']);
        if (! empty($v['key'])) {
            $this->unblock(new Request(['keys' => [$v['key']], 'note' => $v['note'] ?? null, 'actor' => $v['actor'] ?? null]), $ref);
        }
        $entry = $this->lists($project, 'allow')->where('cidr', $cidr)->first();
        $fields = ['note' => $v['note'] ?? 'Allowed from Blocked IPs', 'expires_at' => $v['expires_at'] ?? null];
        if ($entry) {
            $entry->update($fields);
        } else {
            $entry = app(Tenant::class)->as($project->organization_id, fn () => FirewallIpList::create(['list' => 'allow', 'cidr' => $cidr, 'project_id' => $project->id] + $fields));
        }
        $this->log($dep, $request, 'enterprise.security.allow', ['ip' => $cidr, 'note' => $v['note'] ?? null, 'expires_at' => $entry->expires_at?->toIso8601String()]);
        $this->traefik->push();

        return $this->data(self::entry($entry->fresh()), 201);
    }

    /** GET security/allowlist — this deployment's allow-listed addresses. */
    public function allowlist(Request $request, string $ref)
    {
        $project = $this->project($this->find($ref));

        return $this->data($this->lists($project, 'allow')->orderBy('cidr')->get()->map(fn ($e) => self::entry($e))->values());
    }

    /** DELETE security/allowlist/{entryId} {actor?} */
    public function allowRemove(Request $request, string $ref, string $entryId)
    {
        $dep = $this->find($ref);
        $e = $this->lists($this->project($dep), 'allow')->whereKey($entryId)->first() ?? throw new ApiException('entry_not_found', 'No such allow-list entry on this deployment.', 404);
        $this->log($dep, $request, 'enterprise.security.allow_remove', ['ip' => $e->cidr, 'note' => $e->note]);
        $e->delete();
        $this->traefik->push();

        return response()->noContent();
    }

    /**
     * POST security/blocked {ip, reason?, duration: 1h|24h|7d|30d|permanent, note?, admin_ip?, override?, actor?}
     * override lets an allow-listed address or the admin's own address be blocked; protected addresses never are.
     */
    public function block(Request $request, string $ref)
    {
        $dep = $this->find($ref);
        $project = $this->project($dep);
        $v = $request->validate([
            'ip' => 'required|string|max:64', 'reason' => 'nullable|string|max:120', 'note' => 'nullable|string|max:255',
            'duration' => 'required|in:'.implode(',', array_keys(self::DURATIONS)), 'admin_ip' => 'nullable|ip', 'override' => 'sometimes|boolean', 'actor' => 'nullable|string|max:255',
        ]);
        $cidr = self::cidr($v['ip']);
        $override = (bool) ($v['override'] ?? false);

        $protected = collect(app(ServerFirewallService::class)->neverBlock())
            ->merge(Server::allTenants()->whereNotNull('ip')->pluck('ip'))
            ->merge(array_filter([$dep->server?->ip]))
            ->map(fn ($x) => FirewallIpList::normalise((string) $x))->filter()->unique();
        if ($hit = $protected->first(fn ($p) => self::overlaps($cidr, $p))) {
            throw new ApiException('protected_address', "{$cidr} covers {$hit}, which is a panel, server or private address. It cannot be blocked from here.", 409);
        }
        if ($this->lists($project, 'block')->where('cidr', $cidr)->active()->exists()) {
            throw new ApiException('already_blocked', "{$cidr} is already blocked on this deployment.", 409);
        }
        if (! $override) {
            $allowed = FirewallIpList::allTenants()->active()->where('organization_id', $project->organization_id)->where('list', 'allow')
                ->where(fn ($q) => $q->where('project_id', $project->id)->orWhere(fn ($q) => $q->whereNull('project_id')->whereNull('domain_id')->whereNull('application_id')))
                ->pluck('cidr')->merge(config('platform.firewall.always_allow', []))
                ->first(fn ($a) => self::overlaps($cidr, (string) (FirewallIpList::normalise((string) $a) ?? $a)));
            if ($allowed) {
                throw new ApiException('allow_listed', "{$cidr} is on the allow list ({$allowed}). Remove it there first, or block it anyway.", 409);
            }
            $mine = $v['admin_ip'] ?? null;
            if ($mine && FirewallIpList::contains($cidr, $mine)) {
                throw new ApiException('self_block', "{$cidr} includes your own address ({$mine}). Block it anyway only if you mean to.", 409);
            }
        }
        $minutes = self::DURATIONS[$v['duration']];
        $note = trim(implode(' · ', array_filter([$v['reason'] ?? 'Manual block', $v['note'] ?? null])));
        $entry = app(Tenant::class)->as($project->organization_id, fn () => FirewallIpList::create([
            'list' => 'block', 'cidr' => $cidr, 'project_id' => $project->id, 'note' => mb_substr($note, 0, 255), 'expires_at' => $minutes ? now()->addMinutes($minutes) : null,
        ]));
        $this->log($dep, $request, 'enterprise.security.block', ['ip' => $cidr, 'reason' => $v['reason'] ?? null, 'note' => $v['note'] ?? null, 'duration' => $v['duration'], 'override' => $override]);
        $this->traefik->push();

        return $this->data(self::entry($entry) + ['key' => 'manual:'.$entry->id], 201);
    }
}
