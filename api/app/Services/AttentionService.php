<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Approval;
use App\Models\AttentionCase;
use App\Models\AttentionCaseActivity;
use App\Models\AttentionRule;
use App\Models\Container;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Server;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Attention Center, phase 1 (docs/attention-approvals/PLAN.md §2).
 *
 * Cases are fed by what already exists: open alerts (every producer: uptime, alert rules, DEVOPS checks, edge,
 * tunnels, mail guard…), failed or stuck deployments, and pending approvals. One open case per rule and subject
 * (`fingerprint`); a recurrence inside the rule's cooldown reopens the last case; a case whose alerts all resolved
 * resolves itself; a maintenance window marks it suppressed. Alerts keep being the producers' own record.
 */
class AttentionService
{
    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];

    public const CATEGORIES = [
        'infrastructure' => 'Infrastructure', 'deployments' => 'Deployments', 'security' => 'Security & SSH',
        'hosting' => 'Hosting & domains', 'finance' => 'Finance & billing', 'approvals' => 'Approvals',
    ];

    /** Time to resolve per priority, minutes (owner decision D6; editable under Attention › Settings). */
    // Owner 2026-12-02: one 4-hour SLA for every priority (still editable per organisation).
    public const DEFAULT_SLA = ['critical' => 240, 'high' => 240, 'medium' => 240, 'low' => 240];

    public function __construct(private Tenant $tenant, private AuditLogger $audit) {}

    /**
     * The spec's rules for which the panel has data today. Threshold rules name the alert_rules metric they write to.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function defaults(): array
    {
        return [
            'container.unexpected_exit' => ['Container exited unexpectedly', 'infrastructure', 'critical', 'A non-zero exit, or a long-running service that stopped without a stop from the panel. Never raised for a stop from the panel, a finished one-shot (migrate, init, seed, a job) or exit 0 with restart "no".'],
            'container.unhealthy' => ['Container unhealthy', 'infrastructure', 'high', 'Running but failing its health check. One-shot containers are ignored.'],
            'container.restart_loop' => ['Container restart loop', 'infrastructure', 'critical', 'Keeps restarting (5 or more restarts).'],
            'container.oom' => ['Container killed for memory', 'infrastructure', 'high', 'The kernel killed the container at its memory limit.'],
            'server.offline' => ['Server offline', 'infrastructure', 'critical', 'The agent stopped sending heartbeats.'],
            'agent.disconnected' => ['Agent disconnected', 'infrastructure', 'high', 'Heartbeat missing longer than the threshold.', ['>', 120, null, 'seconds', 0, 'heartbeat']],
            'server.cpu' => ['High CPU', 'infrastructure', 'high', 'Average CPU above the threshold for the duration.', ['>', 90, null, '%', 5, 'cpu']],
            'server.memory' => ['High memory', 'infrastructure', 'high', 'Average memory above the threshold for the duration.', ['>', 85, null, '%', 5, 'ram']],
            'server.disk' => ['Disk filling up', 'infrastructure', 'medium', 'Disk use above the threshold; critical above the second threshold.', ['>', 80, 95, '%', 0, 'disk']],
            'backup.failed' => ['Backup failed', 'infrastructure', 'high', 'The last run of a backup failed.'],
            'backup.overdue' => ['Backups overdue', 'infrastructure', 'high', 'Two scheduled runs passed without a successful backup.'],
            'deployment.failed' => ['Deployment failed', 'deployments', 'high', 'The latest deployment of an application failed (last 24 hours).'],
            'deployment.stuck' => ['Deployment stuck', 'deployments', 'high', 'A deployment has been running longer than the threshold.', ['>', 15, null, 'minutes', 0, null]],
            'ssl.expiring' => ['SSL certificate expiring', 'hosting', 'medium', 'The certificate in use expires within the threshold; critical once expired.', ['<', 15, 0, 'days', 0, 'ssl_expiry']],
            'app.http_down' => ['Website down', 'hosting', 'critical', 'Two consecutive HTTP checks of a verified domain failed.'],
            'approval.pending' => ['Approval waiting', 'approvals', 'medium', 'A request waits for a second person; overdue after the SLA.'],
            'monitoring.other' => ['Other monitoring alert', 'infrastructure', 'medium', 'Edge, tunnel, mail, system service and other alerts; their own severity sets the priority.'],
        ];
    }

    /** @return Collection<string, AttentionRule> keyed by rule key, created on demand for the current organisation. */
    public function rules(): Collection
    {
        $rules = AttentionRule::all()->keyBy('key');
        foreach (self::defaults() as $key => $d) {
            if ($rules->has($key)) {
                continue;
            }
            [$op, $threshold, $critical, $unit, $duration, $metric] = $d[4] ?? [null, null, null, null, 0, null];
            $rule = AttentionRule::create([
                'key' => $key, 'name' => $d[0], 'category' => $d[1], 'priority' => $d[2], 'description' => $d[3],
                'operator' => $op, 'threshold' => $threshold, 'critical_threshold' => $critical, 'unit' => $unit,
                'duration_minutes' => $duration, 'alert_metric' => $metric,
                'cooldown_minutes' => in_array($d[2], ['critical', 'high'], true) ? 15 : 60, 'enabled' => true, 'auto_resolve' => true,
            ]);
            $this->writeThreshold($rule);
            $rules->put($key, $rule);
        }

        return $rules;
    }

    /** One threshold, not two: a threshold rule writes the organisation's default alert rule for its metric. */
    public function writeThreshold(AttentionRule $rule): void
    {
        if (! $rule->alert_metric || $rule->threshold === null) {
            return;
        }
        AlertRule::where('metric', $rule->alert_metric)->where('is_default', true)
            ->update(['threshold' => $rule->threshold, 'duration_minutes' => $rule->duration_minutes]);
    }

    public function sla(?Organization $org = null): array
    {
        $org ??= $this->tenant->organization();
        $set = (array) ($org?->settings['attention']['sla'] ?? []);

        return array_map('intval', array_replace(self::DEFAULT_SLA, array_intersect_key($set, self::DEFAULT_SLA)));
    }

    // ---------------------------------------------------------------- sync

    /** Every organisation: link alerts, deployments and approvals to cases; resolve what recovered. */
    public function syncAll(): array
    {
        $stats = ['opened' => 0, 'reopened' => 0, 'resolved' => 0, 'linked' => 0];
        foreach (Organization::all() as $org) {
            $this->tenant->as($org->id, function () use (&$stats) {
                foreach ($this->sync() as $k => $n) {
                    $stats[$k] += $n;
                }
            });
        }

        return $stats;
    }

    /** The current organisation. @return array{opened:int, reopened:int, resolved:int, linked:int} */
    public function sync(): array
    {
        $stats = ['opened' => 0, 'reopened' => 0, 'resolved' => 0, 'linked' => 0];
        $rules = $this->rules();
        $now = now();

        // 1. Alerts → cases.
        $live = [];
        foreach (Alert::whereIn('status', ['open', 'acknowledged'])->get() as $alert) {
            $key = self::ruleKeyForAlert($alert);
            $rule = $rules->get($key) ?? $rules->get('monitoring.other');
            if (! $rule || ! $rule->enabled) {
                continue;
            }
            [$type, $id] = [strtolower((string) ($alert->resource_type ?: 'alert')), (string) ($alert->resource_id ?: $alert->fingerprint ?: $alert->id)];
            $case = $this->raise($rule, "{$key}:{$type}:{$id}", [
                'title' => $alert->title, 'summary' => $alert->message, 'source' => 'alert', 'subject_type' => $type,
                'subject_id' => $alert->resource_id, 'subject_name' => $this->subjectName($type, $alert->resource_id) ?? $alert->title,
                'priority' => $this->priorityFor($rule, $alert), 'link' => $this->linkFor($type, $alert->resource_id),
            ], $stats);
            $live[$case->id] = true;
            if ($alert->attention_case_id !== $case->id) {
                Alert::whereKey($alert->id)->update(['attention_case_id' => $case->id]);
                $this->activity($case, 'alert_linked', null, ['alert_id' => $alert->id, 'severity' => $alert->severity, 'title' => $alert->title]);
                $stats['linked']++;
            }
        }
        foreach (AttentionCase::whereIn('status', AttentionCase::OPEN)->where('source', 'alert')->get() as $case) {
            if (! isset($live[$case->id]) && ($rules->firstWhere('id', $case->attention_rule_id)?->auto_resolve ?? true)) {
                $stats['resolved'] += $this->autoResolve($case, 'Every alert behind this case has resolved.');
            }
        }

        // 2. Deployments: the latest per application failed (24 h), or one has run too long.
        $deploys = [];
        if (($r = $rules->get('deployment.failed')) && $r->enabled) {
            $latest = Deployment::where('created_at', '>=', $now->copy()->subDay())->whereIn('status', ['succeeded', 'failed', 'rolled_back'])
                ->orderBy('created_at')->get()->groupBy('application_id')->map->last();
            foreach ($latest as $d) {
                if ($d->status === 'failed') {
                    $name = \App\Models\Application::whereKey($d->application_id)->value('name') ?? 'an application';
                    $case = $this->raise($r, "deployment.failed:application:{$d->application_id}", [
                        'title' => "Deployment of {$name} failed", 'summary' => $d->error ?? 'The latest deployment failed.', 'source' => 'deployment',
                        'subject_type' => 'application', 'subject_id' => $d->application_id, 'subject_name' => $name, 'priority' => $r->priority,
                        'link' => "/admin/applications/{$d->application_id}",
                    ], $stats);
                    $deploys[$case->id] = true;
                }
            }
        }
        if (($r = $rules->get('deployment.stuck')) && $r->enabled) {
            $limit = (int) ($r->threshold ?: 15);
            foreach (Deployment::whereIn('status', ['queued', 'running'])->where('created_at', '<=', $now->copy()->subMinutes($limit))->get() as $d) {
                $name = \App\Models\Application::whereKey($d->application_id)->value('name') ?? 'an application';
                $case = $this->raise($r, "deployment.stuck:deployment:{$d->id}", [
                    'title' => "Deployment of {$name} is stuck", 'summary' => "It has been {$d->status} for more than {$limit} minutes.", 'source' => 'deployment',
                    'subject_type' => 'deployment', 'subject_id' => $d->id, 'subject_name' => $name, 'priority' => $r->priority,
                    'link' => "/admin/applications/{$d->application_id}",
                ], $stats);
                $deploys[$case->id] = true;
            }
        }
        foreach (AttentionCase::whereIn('status', AttentionCase::OPEN)->where('source', 'deployment')->get() as $case) {
            if (! isset($deploys[$case->id])) {
                $stats['resolved'] += $this->autoResolve($case, 'The deployment succeeded or finished.');
            }
        }

        // 3. Pending approvals (the immediate hooks in ApprovalCenter do the same; this is the safety net).
        foreach (Approval::where('status', 'pending')->get() as $a) {
            if ($a->expires_at && $a->expires_at->isPast()) {
                continue;
            }
            $this->forApproval($a, $stats);
        }
        foreach (AttentionCase::whereIn('status', AttentionCase::OPEN)->where('source', 'approval')->get() as $case) {
            $a = Approval::find($case->subject_id);
            if (! $a || $a->status !== 'pending' || ($a->expires_at && $a->expires_at->isPast())) {
                $stats['resolved'] += $this->autoResolve($case, $a ? "The request is {$a->status}." : 'The request no longer exists.');
            }
        }

        AttentionRule::query()->update(['last_run_at' => $now]);

        return $stats;
    }

    /** The follow-up case of a pending approval request: category from its type, closed when it is decided. */
    public function forApproval(Approval $a, ?array &$stats = null): ?AttentionCase
    {
        $rule = $this->rules()->get('approval.pending');
        if (! $rule || ! $rule->enabled) {
            return null;
        }
        $stats ??= ['opened' => 0, 'reopened' => 0, 'resolved' => 0, 'linked' => 0];

        return $this->raise($rule, "approval.pending:approval:{$a->id}", [
            'title' => 'Approval waiting: '.($a->title ?: $a->action), 'summary' => $a->summary, 'source' => 'approval',
            'category' => ApprovalCenter::attentionCategory((string) $a->approval_type),
            'subject_type' => 'approval', 'subject_id' => $a->id, 'subject_name' => $a->subject_name ?? $a->action,
            'priority' => $a->priority === 'urgent' ? 'high' : $rule->priority, 'link' => "/admin/approvals/{$a->id}",
        ], $stats);
    }

    public function closeForApproval(Approval $a, string $why, ?User $actor = null): void
    {
        foreach (AttentionCase::whereIn('status', AttentionCase::OPEN)->where('source', 'approval')->where('subject_id', $a->id)->get() as $case) {
            $this->autoResolve($case, $why, $actor);
        }
    }

    /** Find or open the case for a fingerprint; refresh it; reopen a recently resolved one within the cooldown. */
    private function raise(AttentionRule $rule, string $fingerprint, array $data, array &$stats): AttentionCase
    {
        $fingerprint = Str::limit($fingerprint, 190, '');
        $now = now();
        $suppressed = $this->suppressed($data['subject_type'] ?? null, $data['subject_id'] ?? null);
        $case = AttentionCase::where('fingerprint', $fingerprint)->whereIn('status', AttentionCase::OPEN)->first();
        if ($case) {
            $changes = ['last_seen_at' => $now, 'suppressed' => $suppressed];
            if (array_search($data['priority'], self::PRIORITIES, true) > array_search($case->priority, self::PRIORITIES, true)) {
                $changes['priority'] = $data['priority'];
                $changes['due_at'] = $case->first_seen_at->copy()->addMinutes($this->sla()[$data['priority']]);
                $this->activity($case, 'priority_raised', "Priority raised from {$case->priority} to {$data['priority']}.");
            }
            if ($suppressed !== $case->suppressed) {
                $this->activity($case, $suppressed ? 'suppressed' : 'unsuppressed', $suppressed ? 'A maintenance window covers the subject.' : 'The maintenance window ended.');
            }
            $case->update($changes);

            return $case;
        }

        $recent = AttentionCase::where('fingerprint', $fingerprint)->where('status', 'resolved')
            ->where('resolved_at', '>=', $now->copy()->subMinutes(max(0, $rule->cooldown_minutes)))->latest('resolved_at')->first();
        if ($recent) {
            $recent->update(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null, 'resolution' => null, 'last_seen_at' => $now,
                'occurrences' => $recent->occurrences + 1, 'priority' => $data['priority'], 'suppressed' => $suppressed, 'title' => Str::limit($data['title'], 250)]);
            $this->activity($recent, 'reopened', "It came back within the {$rule->cooldown_minutes}-minute cooldown, so the same case was reopened.");
            $stats['reopened']++;

            return $recent;
        }

        $case = DB::transaction(function () use ($rule, $fingerprint, $data, $now, $suppressed) {
            // Serialise numbering on the organisation row: PostgreSQL refuses FOR UPDATE with an
            // aggregate ("FOR UPDATE is not allowed with aggregate functions"), SQLite ignores it.
            if ($orgId = $this->tenant->organization()?->id) {
                Organization::whereKey($orgId)->lockForUpdate()->first();
            }
            $number = (int) AttentionCase::max('number') + 1;

            return AttentionCase::create([
                'number' => $number, 'attention_rule_id' => $rule->id, 'rule_key' => $rule->key, 'fingerprint' => $fingerprint,
                'category' => $data['category'] ?? $rule->category, 'priority' => $data['priority'], 'status' => 'open',
                'title' => Str::limit((string) $data['title'], 250), 'summary' => $data['summary'] ?? null, 'source' => $data['source'],
                'subject_type' => $data['subject_type'] ?? null, 'subject_id' => $data['subject_id'] ?? null,
                'subject_name' => isset($data['subject_name']) ? Str::limit((string) $data['subject_name'], 190, '') : null, 'link' => $data['link'] ?? null,
                'due_at' => $now->copy()->addMinutes($this->sla()[$data['priority']]), 'first_seen_at' => $now, 'last_seen_at' => $now,
                'suppressed' => $suppressed,
            ]);
        });
        $this->activity($case, 'opened', $rule->name.($suppressed ? ' (inside a maintenance window: kept, not counted)' : '').'.');
        $stats['opened']++;

        return $case;
    }

    private function autoResolve(AttentionCase $case, string $why, ?User $actor = null): int
    {
        $case->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution' => $actor ? 'manual' : 'auto', 'resolved_by' => $actor?->id]);
        $this->activity($case, $actor ? 'resolved' : 'auto_resolved', $why, null, $actor);

        return 1;
    }

    private function suppressed(?string $type, ?string $id): bool
    {
        if (! $type || ! $id) {
            return false;
        }

        return app(UptimeService::class)->inMaintenance($this->tenant->id(), $type, $id);
    }

    // ---------------------------------------------------------------- mapping

    public static function ruleKeyForAlert(Alert $a): string
    {
        $title = strtolower((string) $a->title);
        if ($a->source === 'devops') {
            $ev = (array) ($a->evidence ?? []);

            return match ($a->check_key) {
                'container.state' => ! empty($ev['oom_killed']) ? 'container.oom'
                    : (str_contains($title, 'restarting') ? 'container.restart_loop'
                    : ($a->severity === 'warning' ? 'container.unhealthy' : 'container.unexpected_exit')),
                'node.heartbeat' => 'server.offline',
                'node.disk' => 'server.disk',
                'tls.expiry' => 'ssl.expiring',
                'deployment.recent' => 'deployment.failed',
                'backup.health' => 'backup.failed',
                default => 'monitoring.other',
            };
        }
        if ($a->alert_rule_id) {
            $metric = AlertRule::allTenants()->whereKey($a->alert_rule_id)->value('metric');

            return match ($metric) {
                'cpu' => 'server.cpu', 'ram' => 'server.memory', 'disk' => 'server.disk', 'heartbeat' => 'agent.disconnected',
                'container_unhealthy' => 'container.unhealthy', 'backup_failed' => 'backup.failed', 'backup_overdue' => 'backup.overdue',
                'ssl_expiry' => 'ssl.expiring', default => 'monitoring.other',
            };
        }

        return match (strtolower((string) $a->resource_type)) {
            'domain' => str_contains($title, 'is down') ? 'app.http_down' : 'monitoring.other',
            'container' => str_contains($title, 'unhealthy') && $a->severity !== 'critical' && $a->severity !== 'emergency' ? 'container.unhealthy' : 'container.unexpected_exit',
            'server' => str_contains($title, 'stopped reporting') ? 'server.offline' : 'monitoring.other',
            default => 'monitoring.other',
        };
    }

    private function priorityFor(AttentionRule $rule, Alert $a): string
    {
        if ($rule->key === 'monitoring.other') {
            return match ($a->severity) { 'emergency', 'critical' => 'critical', 'warning' => 'medium', default => 'low' };
        }
        if ($rule->critical_threshold !== null && $a->value !== null) {
            $crossed = $rule->operator === '<' ? (float) $a->value <= $rule->critical_threshold : (float) $a->value >= $rule->critical_threshold;
            if ($crossed) {
                return 'critical';
            }
        }

        return $rule->priority;
    }

    private function subjectName(string $type, ?string $id): ?string
    {
        if (! $id || ! Str::isUuid($id)) {
            return null;
        }

        return match ($type) {
            'container' => Container::allTenants()->whereKey($id)->value('name'),
            'server' => Server::allTenants()->whereKey($id)->value('name'),
            'domain' => Domain::allTenants()->whereKey($id)->value('name'),
            default => null,
        };
    }

    private function linkFor(string $type, ?string $id): ?string
    {
        if (! $id) {
            return null;
        }

        return match ($type) {
            'server' => "/admin/servers/{$id}",
            'container' => ($sid = Container::allTenants()->whereKey($id)->value('server_id')) ? "/admin/servers/{$sid}" : '/admin/containers',
            'domain' => '/admin/uptime',
            default => null,
        };
    }

    // ---------------------------------------------------------------- people

    public function acknowledge(AttentionCase $case, User $actor): AttentionCase
    {
        $this->expectOpen($case);
        $case->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'acknowledged_by' => $actor->id]);
        $this->activity($case, 'acknowledged', null, null, $actor);

        return $case->fresh();
    }

    public function assign(AttentionCase $case, User $actor, ?string $userId): AttentionCase
    {
        $this->expectOpen($case);
        if ($userId !== null && ! Membership::where('user_id', $userId)->where('status', 'active')->accepted()->exists()) {
            throw ApiException::validation(['user_id' => ['Choose a member of this organisation.']]);
        }
        $to = $userId ? User::find($userId) : null;
        $case->update(['assigned_to' => $userId]);
        $this->activity($case, $userId ? 'assigned' : 'unassigned', $to ? "Assigned to {$to->name} ({$to->email})." : 'Unassigned.', ['user_id' => $userId], $actor);

        return $case->fresh();
    }

    public function setPriority(AttentionCase $case, User $actor, string $priority): AttentionCase
    {
        $this->expectOpen($case);
        $case->update(['priority' => $priority, 'due_at' => $case->first_seen_at->copy()->addMinutes($this->sla()[$priority])]);
        $this->activity($case, 'priority_changed', "Priority set to {$priority}.", null, $actor);

        return $case->fresh();
    }

    public function comment(AttentionCase $case, User $actor, string $notes): AttentionCase
    {
        $this->activity($case, 'comment', $notes, null, $actor);

        return $case;
    }

    /** Resolving by hand also resolves the alerts behind it; if the producer finds the problem again, the case reopens. */
    public function resolve(AttentionCase $case, User $actor, string $notes): AttentionCase
    {
        $this->expectOpen($case);
        Alert::where('attention_case_id', $case->id)->whereIn('status', ['open', 'acknowledged'])
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $actor->id]);
        $this->autoResolve($case, $notes, $actor);

        return $case->fresh();
    }

    private function expectOpen(AttentionCase $case): void
    {
        if (! in_array($case->status, AttentionCase::OPEN, true)) {
            throw ApiException::conflict('This case is resolved.');
        }
    }

    public function activity(AttentionCase $case, string $event, ?string $notes = null, ?array $meta = null, ?User $actor = null): void
    {
        AttentionCaseActivity::create([
            'organization_id' => $case->organization_id, 'attention_case_id' => $case->id, 'actor_id' => $actor?->id,
            'actor' => $actor?->email ?? 'system', 'event' => $event, 'notes' => $notes, 'meta' => $meta,
        ]);
        if ($actor) {
            $this->audit->log('attention.'.$event, 'attention_case', $case->id, array_filter(['notes' => $notes] + ($meta ?? []), fn ($v) => $v !== null),
                $case->organization_id, $actor->id, $actor->email);
        }
    }

    // ---------------------------------------------------------------- reading

    /** The six dashboard counters (suppressed cases are kept but never counted). */
    public function counters(User $user): array
    {
        $open = fn () => AttentionCase::whereIn('status', AttentionCase::OPEN)->where('suppressed', false);

        return [
            'open' => $open()->count(),
            'critical' => $open()->where('priority', 'critical')->count(),
            'overdue' => $open()->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            'assigned_to_me' => $open()->where('assigned_to', $user->id)->count(),
            'auto_resolved' => AttentionCase::where('resolution', 'auto')->where('resolved_at', '>=', now()->subDay())->count(),
            'pending_approval' => app(ApprovalCenter::class)->visible($user, Approval::query())->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'suppressed' => AttentionCase::whereIn('status', AttentionCase::OPEN)->where('suppressed', true)->count(),
            'by_category' => $open()->selectRaw('category, COUNT(*) AS n')->groupBy('category')->pluck('n', 'category')->map(fn ($n) => (int) $n),
        ];
    }

    public function present(AttentionCase $c): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;

        return [
            'id' => $c->id, 'number' => $c->number, 'reference' => 'CASE-'.str_pad((string) $c->number, 4, '0', STR_PAD_LEFT),
            'rule_key' => $c->rule_key, 'rule' => $c->relationLoaded('rule') ? $c->rule?->name : null,
            'category' => $c->category, 'category_label' => self::CATEGORIES[$c->category] ?? $c->category,
            'priority' => $c->priority, 'status' => $c->status, 'title' => $c->title, 'summary' => $c->summary, 'source' => $c->source,
            'subject_type' => $c->subject_type, 'subject_id' => $c->subject_id, 'subject_name' => $c->subject_name, 'link' => $c->link,
            'assigned_to' => $c->relationLoaded('assignee') ? $person($c->assignee) : ($c->assigned_to ? ['id' => $c->assigned_to] : null),
            'due_at' => $c->due_at?->toIso8601ZuluString(), 'overdue' => $c->isOverdue(), 'suppressed' => $c->suppressed,
            'first_seen_at' => $c->first_seen_at?->toIso8601ZuluString(), 'last_seen_at' => $c->last_seen_at?->toIso8601ZuluString(),
            'occurrences' => $c->occurrences, 'acknowledged_at' => $c->acknowledged_at?->toIso8601ZuluString(),
            'resolved_at' => $c->resolved_at?->toIso8601ZuluString(), 'resolution' => $c->resolution,
            'created_at' => $c->created_at?->toIso8601ZuluString(),
        ];
    }
}
