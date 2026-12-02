<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Approval;
use App\Models\ApprovalAction;
use App\Models\ApprovalType;
use App\Models\SshAccessGrant;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Approval Center, phase 1 (docs/attention-approvals/PLAN.md §2): types with a mode (role | always | never) and role
 * exemptions, the existing `approvals` rows as the requests, an append-only history, and the links to the Attention
 * Center (a follow-up case per pending request) and to SSH access (a pending staff access is a request here).
 *
 * The second-person rule is kept everywhere: the requester can neither approve nor reject; they may cancel.
 */
class ApprovalCenter
{
    /**
     * key => [category, name, description, existing ApprovalService actions routed through it].
     * A type with no actions is listed (so it can be configured) but is not yet wired to an action ("Not wired yet").
     */
    public const TYPES = [
        'ssh.temporary_access' => ['ssh', 'SSH temporary access', 'Staff SSH access to a server. Whether a second person is needed comes from the SSH access policy.', ['ssh.access']],
        'ssh.extension' => ['ssh', 'SSH access extension', 'Extending an active SSH access beyond its window.', []],
        'servers.restart' => ['servers', 'Server restart', 'Restarting a server.', []],
        'servers.shutdown' => ['servers', 'Server shutdown', 'Shutting a server down.', []],
        'servers.removal' => ['servers', 'Server removal', 'Removing a production server from the panel.', ['server.delete']],
        'servers.maintenance' => ['servers', 'Server maintenance', 'Putting a server into maintenance.', []],
        'deploys.production' => ['deploys', 'Production deployment', 'Deploying to production (today decided on the deployment itself, Settings › Security).', []],
        'deploys.rollback' => ['deploys', 'Production rollback', 'Rolling a production application back.', []],
        'deploys.app_delete' => ['deploys', 'Delete a production application', 'Deleting a production application.', ['application.delete']],
        'containers.delete' => ['containers', 'Delete a production container', 'Removing a production container.', ['container.remove']],
        'containers.recreate' => ['containers', 'Recreate a production container', 'Recreating a production container.', []],
        'containers.modify' => ['containers', 'Modify a production container', 'Changing a production container.', []],
        'containers.terminal' => ['containers', 'Container terminal', 'Opening a shell in a container (roles marked "+approval").', ['terminal.open']],
        'databases.restore' => ['databases', 'Database restore', 'Restoring a database.', []],
        'databases.delete' => ['databases', 'Database deletion', 'Deleting a production database.', ['database.delete']],
        'databases.export' => ['databases', 'Database export', 'Exporting a database.', []],
        'databases.migrate' => ['databases', 'Database migration', 'Migrating a database.', []],
        'firewall.change' => ['firewall', 'Firewall change', 'Changing firewall rules.', []],
        'network.vpn' => ['network', 'VPN change', 'Changing the VPN.', []],
        'network.private' => ['network', 'Private network change', 'Changing the private network.', []],
        'network.routing' => ['network', 'Routing change', 'Changing routing, or giving a container the host network.', ['network.host']],
        'storage.delete_volume' => ['storage', 'Delete a volume', 'Deleting a production volume.', ['volume.delete']],
        'storage.restore_backup' => ['storage', 'Restore a backup', 'Restoring from a backup.', []],
        'security.elevated' => ['security', 'Elevated privileges', 'Giving someone elevated privileges.', []],
        'security.permissions' => ['security', 'Permission change', 'Changing roles and permissions.', []],
        'finance.refund' => ['finance', 'Refund', 'Refunding a payment.', []],
        'finance.credit' => ['finance', 'Credit', 'Giving a customer credit.', []],
        'finance.payment_verification' => ['finance', 'Payment verification', 'Verifying a manual payment.', []],
        'hosting.suspend' => ['hosting', 'Hosting suspension', 'Suspending a customer\'s hosting.', []],
        'hosting.terminate' => ['hosting', 'Hosting termination', 'Terminating a customer\'s hosting.', []],
        'dns.production' => ['dns', 'Production DNS change', 'Changing DNS records of a production domain.', []],
    ];

    public const CATEGORY_LABELS = [
        'ssh' => 'SSH', 'servers' => 'Servers', 'deploys' => 'Deployments', 'containers' => 'Containers', 'databases' => 'Databases',
        'firewall' => 'Firewall', 'network' => 'Network', 'storage' => 'Storage', 'security' => 'Security', 'finance' => 'Finance',
        'hosting' => 'Hosting', 'dns' => 'DNS',
    ];

    public const MODES = ['role', 'always', 'never'];

    public function __construct(private Tenant $tenant, private AuditLogger $audit, private Authorizer $authorizer) {}

    public static function typeForAction(string $action): ?string
    {
        foreach (self::TYPES as $key => $t) {
            if (in_array($action, $t[3], true)) {
                return $key;
            }
        }

        return null;
    }

    /** Which Attention category a pending request's follow-up case belongs to. */
    public static function attentionCategory(string $type): string
    {
        return match (self::TYPES[$type][0] ?? null) {
            'ssh', 'security', 'firewall' => 'security',
            'deploys' => 'deployments',
            'finance' => 'finance',
            'hosting', 'dns' => 'hosting',
            default => 'infrastructure',
        };
    }

    /** @return Collection<string, ApprovalType> keyed by type key, created on demand for the current organisation. */
    public function types(): Collection
    {
        $types = ApprovalType::all()->keyBy('key');
        foreach (self::TYPES as $key => [$category, $name, $description]) {
            if (! $types->has($key)) {
                $types->put($key, ApprovalType::create([
                    'key' => $key, 'category' => $category, 'name' => $name, 'description' => $description,
                    'mode' => 'role', 'exempt_roles' => ['super_admin'], 'ttl_hours' => (int) config('platform.approval_ttl_hours', 24), 'enabled' => true,
                ]));
            }
        }

        return $types;
    }

    public function isExempt(User $user, ?ApprovalType $type): bool
    {
        return $type && $type->enabled && in_array($user->roleName(), (array) ($type->exempt_roles ?? []), true);
    }

    /**
     * Does this action need a second person for this user? `$roleSays` is the role grant's "+approval" flag (today's
     * behaviour, kept as mode "role"). An exempt role never needs one; "always"/"never" override the role.
     */
    public function requiresApproval(User $user, string $action, bool $roleSays): bool
    {
        $key = self::typeForAction($action);
        $type = $key ? $this->types()->get($key) : null;
        if (! $type || ! $type->enabled) {
            return $roleSays;
        }
        if ($this->isExempt($user, $type)) {
            return false;
        }

        return match ($type->mode) { 'always' => true, 'never' => false, default => $roleSays };
    }

    /** Without approvals.view a person sees only their own requests. */
    public function visible(User $user, Builder $query): Builder
    {
        if (! $user->hasPermission('approvals.view') && ! $user->hasPermission('approvals.decide')) {
            $query->where('requested_by', $user->id);
        }

        return $query;
    }

    // ---------------------------------------------------------------- lifecycle hooks

    /** A request was parked (ApprovalService::gate or a pending SSH access): describe it, log it, open its case. */
    public function requested(Approval $a, ?User $actor): Approval
    {
        $type = $a->approval_type ?? self::typeForAction($a->action);
        $a->fill([
            'approval_type' => $type,
            'title' => $a->title ?? (self::TYPES[$type][1] ?? ucfirst(str_replace(['.', '_'], ' ', $a->action))),
            'subject_name' => $a->subject_name ?? $this->subjectName($a),
        ]);
        if ($type && ($t = $this->types()->get($type)) && ! $a->getOriginal('expires_at')) {
            $a->expires_at = now()->addHours(max(1, $t->ttl_hours));
        }
        $a->save();
        $this->action($a, 'requested', null, $actor);
        app(AttentionService::class)->forApproval($a);

        return $a;
    }

    /** An approval changed state (approved, rejected, cancelled, expired): history, audit, close the follow-up case. */
    public function decided(Approval $a, string $action, ?User $actor, ?string $notes = null): void
    {
        $this->action($a, $action, $notes, $actor);
        app(AttentionService::class)->closeForApproval($a, "The request was {$action}".($actor ? " by {$actor->email}" : '').'.');
    }

    /** SSH access: a pending staff access is an approval request. */
    public function openForSsh(SshAccessGrant $g, User $actor): Approval
    {
        $g->loadMissing(['server', 'user']);
        $privileged = in_array($g->access_level, SshAccessService::PRIVILEGED, true);
        $a = Approval::create([
            'organization_id' => $g->organization_id, 'action' => 'ssh.access', 'approval_type' => 'ssh.temporary_access',
            'resource_type' => 'ssh_access', 'resource_id' => $g->id, 'requested_by' => $g->requested_by ?? $actor->id,
            'payload' => ['server_id' => $g->server_id, 'user_id' => $g->user_id, 'access_level' => $g->access_level, 'duration_minutes' => $g->duration_minutes],
            'title' => 'SSH access to '.($g->server?->name ?? 'a server').' for '.($g->user?->name ?? 'someone'),
            'summary' => $g->purpose.($g->ticket_ref ? " ({$g->ticket_ref})" : ''),
            'subject_name' => $g->server?->name, 'link' => '/admin/ssh-access',
            'priority' => $g->server?->environment === 'production' && $privileged ? 'urgent' : 'normal',
            'expires_at' => now()->addHours((int) config('platform.approval_ttl_hours', 24)),
        ]);

        return $this->requested($a, $actor);
    }

    /** Mirrors SSH lifecycle events onto the access's open request (one path: SshAccessService decides). */
    public function sshChanged(SshAccessGrant $g, string $event, ?User $actor, ?string $notes): void
    {
        $status = match ($event) {
            'approved', 'auto_approved' => 'approved', 'rejected' => 'rejected',
            'withdrawn', 'revoked' => 'cancelled', 'expired' => 'expired', default => null,
        };
        if (! $status) {
            return;
        }
        $a = Approval::allTenants()->where('resource_type', 'ssh_access')->where('resource_id', $g->id)->where('status', 'pending')->first();
        if (! $a) {
            return;
        }
        $this->tenant->as($a->organization_id, function () use ($a, $status, $actor, $notes) {
            $a->update(array_filter([
                'status' => $status, 'decided_by' => in_array($status, ['approved', 'rejected'], true) ? $actor?->id : null,
                'decided_at' => now(), 'decision_notes' => $notes,
                'cancelled_by' => $status === 'cancelled' ? $actor?->id : null, 'cancelled_at' => $status === 'cancelled' ? now() : null,
            ], fn ($v) => $v !== null));
            $this->decided($a, $status, $actor, $notes);
        });
    }

    // ---------------------------------------------------------------- decisions from the Approval Center

    public function approve(Approval $a, User $actor, ?string $notes): Approval
    {
        $this->expectPending($a);
        $this->notRequester($a, $actor);
        if ($a->resource_type === 'ssh_access') {
            $grant = SshAccessGrant::findOrFail($a->resource_id);
            app(SshAccessService::class)->approve($grant, $actor, $notes);

            return $a->fresh();
        }

        return app(ApprovalService::class)->approve($a, $actor, $notes);
    }

    public function reject(Approval $a, User $actor, string $notes): Approval
    {
        $this->expectPending($a);
        $this->notRequester($a, $actor);
        if ($a->resource_type === 'ssh_access') {
            app(SshAccessService::class)->reject(SshAccessGrant::findOrFail($a->resource_id), $actor, $notes);

            return $a->fresh();
        }

        return app(ApprovalService::class)->reject($a, $actor, $notes);
    }

    /** Only the requester withdraws their own request. */
    public function cancel(Approval $a, User $actor, ?string $notes): Approval
    {
        $this->expectPending($a);
        if ($a->requested_by !== $actor->id) {
            throw ApiException::forbidden('Only the person who asked can cancel a request. Reject it instead.');
        }
        if ($a->resource_type === 'ssh_access') {
            app(SshAccessService::class)->revoke(SshAccessGrant::findOrFail($a->resource_id), $actor, $notes ?: 'Request cancelled.');

            return $a->fresh();
        }
        $a->update(['status' => 'cancelled', 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'decision_notes' => $notes]);
        $this->decided($a, 'cancelled', $actor, $notes);

        return $a->fresh();
    }

    public function comment(Approval $a, User $actor, string $notes): void
    {
        $this->action($a, 'comment', $notes, $actor);
    }

    /** Requests whose time ran out (scheduled with attention:sync). */
    public function expireAll(): int
    {
        $n = 0;
        foreach (Approval::allTenants()->where('status', 'pending')->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('resource_type')->orWhere('resource_type', '<>', 'ssh_access'))->get() as $a) {
            $this->tenant->as($a->organization_id, function () use ($a) {
                $a->update(['status' => 'expired']);
                $this->decided($a, 'expired', null, 'Nobody decided in time.');
            });
            $n++;
        }

        return $n;
    }

    private function expectPending(Approval $a): void
    {
        if ($a->status !== 'pending' || ($a->expires_at && $a->expires_at->isPast())) {
            throw ApiException::conflict('This request is no longer pending.');
        }
    }

    private function notRequester(Approval $a, User $actor): void
    {
        if ($a->requested_by === $actor->id) {
            throw ApiException::forbidden('A second person must decide this request. You can cancel it instead.');
        }
    }

    private function action(Approval $a, string $action, ?string $notes, ?User $actor): void
    {
        ApprovalAction::create(['organization_id' => $a->organization_id, 'approval_id' => $a->id, 'actor_id' => $actor?->id,
            'actor' => $actor?->email ?? 'system', 'action' => $action, 'notes' => $notes]);
        $this->audit->log('approval.'.$action, 'Approval', $a->id, array_filter(['type' => $a->approval_type, 'action' => $a->action, 'notes' => $notes]),
            $a->organization_id, $actor?->id, $actor?->email ?? 'system');
    }

    private function subjectName(Approval $a): ?string
    {
        if (! $a->resource_id) {
            return null;
        }
        $class = 'App\\Models\\'.$a->resource_type;

        return class_exists($class) ? rescue(fn () => $class::allTenants()->whereKey($a->resource_id)->value('name'), null, false) : null;
    }

    // ---------------------------------------------------------------- reading

    public function counters(User $user): array
    {
        $q = fn () => $this->visible($user, Approval::query());
        $pending = fn () => $q()->where('status', 'pending')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));

        return [
            'pending' => $pending()->count(),
            'urgent' => $pending()->where('priority', 'urgent')->count(),
            'approved_today' => $q()->where('status', 'approved')->where('decided_at', '>=', now()->startOfDay())->count(),
            'rejected_today' => $q()->where('status', 'rejected')->where('decided_at', '>=', now()->startOfDay())->count(),
            'awaiting_me' => $pending()->where('requested_by', '<>', $user->id)->count(),
        ];
    }

    public function canDecide(User $user, Approval $a): bool
    {
        $perm = $a->resource_type === 'ssh_access' ? 'ssh.approve' : 'approvals.decide';
        try {
            $this->authorizer->authorize($user, $perm, null, true);
        } catch (ApiException) {
            return false;
        }

        return $a->requested_by !== $user->id;
    }

    public function present(Approval $a, User $viewer): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;
        $expired = $a->status === 'pending' && $a->expires_at && $a->expires_at->isPast();
        $status = $expired ? 'expired' : $a->status;
        $pending = $status === 'pending';
        $type = $a->approval_type;

        return [
            'id' => $a->id, 'type' => $type, 'type_label' => self::TYPES[$type][1] ?? $a->action,
            'category' => self::TYPES[$type][0] ?? null, 'category_label' => self::CATEGORY_LABELS[self::TYPES[$type][0] ?? ''] ?? 'Other',
            'action' => $a->action, 'title' => $a->title ?? $a->action, 'summary' => $a->summary, 'priority' => $a->priority ?? 'normal',
            'status' => $status, 'resource_type' => $a->resource_type, 'resource_id' => $a->resource_id, 'subject_name' => $a->subject_name,
            'link' => $a->link, 'payload' => $a->resource_type === 'ssh_access' ? $a->payload : null,
            'requested_by' => $a->relationLoaded('requester') ? $person($a->requester) : ['id' => $a->requested_by],
            'requested_by_name' => $a->relationLoaded('requester') ? ($a->requester?->name ?? $a->requester?->email) : null,
            'decided_by' => $a->relationLoaded('decider') ? $person($a->decider) : null,
            'decided_at' => $a->decided_at?->toIso8601ZuluString(), 'decision_notes' => $a->decision_notes,
            'expires_at' => $a->expires_at?->toIso8601ZuluString(), 'created_at' => $a->created_at?->toIso8601ZuluString(),
            'can' => [
                'approve' => $pending && $this->canDecide($viewer, $a),
                'reject' => $pending && $this->canDecide($viewer, $a),
                'cancel' => $pending && $a->requested_by === $viewer->id,
            ],
        ];
    }
}
