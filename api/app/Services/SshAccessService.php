<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\SshAccessPolicy;
use App\Models\SshServerManager;
use App\Models\User;
use App\Models\UserSshKey;
use App\Support\Rbac;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * SSH Access Management, phase 1 (docs/ssh-access/PLAN.md): the access lifecycle
 * pending → approved → active → expired, plus revoked and rejected, with server-side authorization on every
 * transition, a policy snapshot per access, and an event per action (append-only table + hash-chained audit log).
 *
 * Phase 1 issues no certificate and changes nothing on a server. authorizeConnection() is the decision the
 * phase-2 gateway will ask; it fails closed.
 */
class SshAccessService
{
    public const LEVELS = [
        'monitoring' => ['Restricted monitoring access', 'Read-only commands (processes, disk, logs) through a forced command. No shell, no sudo.'],
        'standard' => ['Standard Linux user', 'An ordinary account on the server, without sudo.'],
        'admin' => ['Administrator / sudo', 'An account with sudo. Every sudo command is logged.'],
        'custom' => ['Custom permission policy', 'The sudo commands the server\'s policy lists, nothing else.'],
    ];

    /** Access levels that can run privileged commands. */
    public const PRIVILEGED = ['admin', 'custom'];

    public const DURATIONS = [15, 30, 60, 120, 240, 480, 1440];

    public const METHODS = ['web' => 'Web terminal', 'ssh' => 'External SSH', 'sftp' => 'SFTP file transfer'];

    public const APPROVAL_MODES = ['always', 'production_or_privileged', 'never'];

    /** Minutes before expiry at which an active access shows as "expiring soon". */
    public const EXPIRING_SOON = 15;

    /**
     * Spec v2 access profiles (docs/ssh-access/PLAN.md §11), mapped onto the access levels: monitoring and standard
     * are a standard shell, admin and custom are sudo, and an emergency grant (break-glass, D28) is emergency root.
     */
    public const PROFILES = [
        'standard' => ['Standard shell', 'Your own Linux account on the server, without sudo.'],
        'sudo' => ['Sudo', 'Your own Linux account with the approved sudo policy. Every sudo command is logged on the server.'],
        'emergency_root' => ['Emergency root', 'Break-glass, started by a Super Admin after a two-factor check: a short-lived personal account with full sudo. Never a direct root login.'],
    ];

    public const PROFILE_RANK = ['none' => 0, 'standard' => 1, 'sudo' => 2, 'emergency_root' => 3];

    /** What a Super Admin may let a Server Manager approve on a server (policy.manager_max_profile). */
    public const MANAGER_LIMITS = ['none', 'standard', 'sudo'];

    /** Emergency root is short by design: at most an hour, no extension. */
    public const EMERGENCY_MAX_MINUTES = 60;

    public static function profileOf(string $level, bool $emergency = false): string
    {
        return $emergency ? 'emergency_root' : (in_array($level, self::PRIVILEGED, true) ? 'sudo' : 'standard');
    }

    public function __construct(private Authorizer $authorizer, private AuditLogger $audit, private Tenant $tenant, private Rbac $rbac) {}

    // ---------------------------------------------------------------- permissions

    /** Does the user hold the permission (writes refused for read-only grants and token abilities)? */
    public function can(User $user, string $permission, bool $write = false): bool
    {
        try {
            $this->authorizer->authorize($user, $permission, null, $write);

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    private function must(User $user, string $permission, string $message): void
    {
        if (! $this->can($user, $permission, true)) {
            throw ApiException::forbidden($message);
        }
    }

    /** The person's reach for one permission ('all', 'own_org', 'assigned', 'read') or null. */
    public function constraint(User $user, string $permission): ?string
    {
        return $user->grant($permission)['constraint'] ?? null;
    }

    /**
     * Server scope (spec v2): the permission, checked against one server. A grant with the `assigned` constraint
     * reaches only the servers the person is a Server Manager of; a read-only grant never writes.
     */
    public function canOn(User $user, string $permission, Server $server, bool $write = true): bool
    {
        try {
            $this->authorizer->authorize($user, $permission, $server, $write);

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    /** @return list<string> the servers this person is a Server Manager of */
    public function assignedServerIds(User $user): array
    {
        return SshServerManager::where('user_id', $user->id)->pluck('server_id')->all();
    }

    public function isManagerOn(User $user, string $serverId): bool
    {
        return SshServerManager::where('user_id', $user->id)->where('server_id', $serverId)->exists();
    }

    /** May the person see this server's SSH screen at all? (Reads are scoped too, and a refusal is recorded.) */
    public function assertServerVisible(User $user, Server $server): void
    {
        if (! $this->canOn($user, 'ssh.view', $server, false)) {
            $msg = $this->can($user, 'ssh.view') ? 'This server is not assigned to you.' : 'Your role does not allow viewing SSH access.';
            $this->denied(null, $server, $user, 'view', $msg);
            throw ApiException::forbidden($msg);
        }
    }

    /**
     * A refused action, recorded outside the refused transaction (spec v2: "record denied actions"): one timeline row
     * (event `denied`) and one hash-chained audit entry. Never throws: a failure to record must not hide the refusal.
     */
    public function denied(?SshAccessGrant $g, ?Server $server, User $actor, string $action, string $reason): void
    {
        try {
            $serverId = $g?->server_id ?? $server?->id;
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
            SshAccessEvent::create([
                'organization_id' => $g?->organization_id ?? $server?->organization_id ?? $this->tenant->id(),
                'ssh_access_grant_id' => $g?->id, 'server_id' => $serverId, 'user_id' => $g?->user_id,
                'actor_id' => $actor->id, 'actor' => $actor->email, 'event' => 'denied', 'from_status' => $g?->status, 'to_status' => $g?->status,
                'notes' => $reason, 'meta' => ['action' => $action, 'role' => $actor->roleName()], 'ip' => $request?->ip(),
            ]);
            $this->audit->log('ssh.denied', 'ssh_access', $g?->id, array_filter(['server_id' => $serverId, 'action' => $action, 'reason' => $reason]),
                $g?->organization_id ?? $server?->organization_id, $actor->id, $actor->email);
        } catch (\Throwable) {
            // recording is best effort; the refusal itself stands
        }
    }

    /** Runs an action; a 403 on the way is recorded as a denied action, then re-thrown. */
    private function guard(?SshAccessGrant $g, ?Server $server, User $actor, string $action, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ApiException $e) {
            if ($e->status === 403) {
                $this->denied($g, $server, $actor, $action, $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Server Manager limits: someone whose grant for $permission is `assigned` acts only within the server's
     * policy (manager_max_profile; emergency root never). Read from the current policy, so a Super Admin's change
     * applies at once; an unreadable policy refuses (fail closed).
     */
    public function assertWithinLimit(User $actor, SshAccessGrant $g, Server $server, string $permission): void
    {
        if ($this->constraint($actor, $permission) !== 'assigned') {
            return;
        }
        $profile = self::profileOf($g->access_level, (bool) $g->emergency);
        try {
            $limit = $this->managerLimits($server)['max_profile'];
        } catch (ApiException) {
            throw ApiException::forbidden('No SSH policy applies to this server, so a Server Manager cannot decide here.');
        }
        if ($profile === 'emergency_root' || self::PROFILE_RANK[$profile] > self::PROFILE_RANK[$limit]) {
            $label = self::PROFILES[$profile][0];
            throw ApiException::forbidden($limit === 'none'
                ? 'Server Managers may not decide SSH access on this server. A Super Admin must decide it.'
                : "This is above your approval limit on this server: you may decide up to \"".self::PROFILES[$limit][0]."\", and this access is \"{$label}\". A Super Admin must decide it.");
        }
    }

    /** @return array{max_profile: string, may_revoke: bool} */
    public function managerLimits(Server $server): array
    {
        $p = $this->policyFor($server);
        $max = in_array($p->manager_max_profile, self::MANAGER_LIMITS, true) ? $p->manager_max_profile : 'none';
        if ($max === 'sudo' && ! $p->allow_sudo) {
            $max = 'standard';
        }

        return ['max_profile' => $max, 'may_revoke' => (bool) ($p->manager_may_revoke ?? false)];
    }

    /** A person's grant in the current organisation (not their own current one): used for the grantee. */
    public function holderCan(User $user, string $permission): bool
    {
        $role = Membership::allTenants()->where('organization_id', $this->tenant->id())->where('user_id', $user->id)->where('status', 'active')->accepted()->value('role');
        $grant = $role === null ? null : $this->rbac->effectiveGrant($this->tenant->id(), $user->id, $role, $permission);

        return $grant !== null && $grant['constraint'] !== 'read';
    }

    /**
     * List queries: without ssh.view_all a person sees the accesses they hold or asked for; a Server Manager
     * (ssh.view_all as `assigned`) also sees everyone's on their assigned servers, and nothing else.
     */
    public function scopeVisible(Builder $query, User $user): Builder
    {
        $own = fn ($q) => $q->where('user_id', $user->id)->orWhere('requested_by', $user->id);
        if (! $this->can($user, 'ssh.view_all')) {
            $query->where($own);
        } elseif ($this->constraint($user, 'ssh.view_all') === 'assigned') {
            $ids = $this->assignedServerIds($user);
            $query->where(fn ($q) => $own($q)->orWhereIn('server_id', $ids));
        }

        return $query;
    }

    public function canSee(User $user, SshAccessGrant $grant): bool
    {
        if ($grant->user_id === $user->id || $grant->requested_by === $user->id) {
            return true;
        }
        if (! $this->can($user, 'ssh.view_all')) {
            return false;
        }

        return $this->constraint($user, 'ssh.view_all') !== 'assigned' || $this->isManagerOn($user, $grant->server_id);
    }

    public function findVisible(User $user, string $id): SshAccessGrant
    {
        $grant = SshAccessGrant::find($id);
        if (! $grant || ! $this->canSee($user, $grant)) {
            throw new ApiException('not_found', 'No such SSH access.', 404);
        }

        return $grant;
    }

    // ---------------------------------------------------------------- policies

    public static function defaults(): array
    {
        return [
            'name' => 'Default policy', 'scope' => 'organization', 'scope_value' => null,
            'access_levels' => array_keys(self::LEVELS), 'connection_methods' => array_keys(self::METHODS),
            'max_duration_minutes' => 1440, 'max_extensions' => 2, 'approval' => 'production_or_privileged',
            'require_mfa' => true, 'allow_sudo' => true, 'allowed_cidrs' => null, 'max_concurrent_sessions' => 2,
            'enabled' => true, 'is_default' => true,
            'manager_max_profile' => 'standard', 'manager_may_revoke' => true, 'allow_emergency' => true,
        ];
    }

    public function defaultPolicy(): SshAccessPolicy
    {
        return SshAccessPolicy::where('is_default', true)->first() ?? SshAccessPolicy::create(self::defaults());
    }

    /**
     * The most specific policy for a server: server, then server group, then environment, then the organisation's
     * default. The most specific match decides, even when it is disabled (fail closed: disabled means refused).
     */
    public function policyFor(Server $server): SshAccessPolicy
    {
        $this->defaultPolicy();
        $candidates = SshAccessPolicy::all();
        foreach ([['server', $server->id], ['server_group', $server->server_group_id], ['environment', $server->environment]] as [$scope, $value]) {
            if ($value !== null && ($hit = $candidates->first(fn ($p) => $p->scope === $scope && $p->scope_value === (string) $value))) {
                return $hit;
            }
        }

        return $candidates->first(fn ($p) => $p->is_default) ?? throw new ApiException('policy_unavailable', 'No SSH access policy could be found for this server, so access is refused.', 409);
    }

    /** Validates a policy and returns the snapshot stored on the access; any doubt refuses (fail closed). */
    private function snapshot(SshAccessPolicy $policy): array
    {
        $levels = is_array($policy->access_levels) ? array_values(array_intersect($policy->access_levels, array_keys(self::LEVELS))) : [];
        $methods = is_array($policy->connection_methods) ? array_values(array_intersect($policy->connection_methods, array_keys(self::METHODS))) : [];
        if (! $policy->enabled || ! $levels || ! $methods || $policy->max_duration_minutes < 15 || ! in_array($policy->approval, self::APPROVAL_MODES, true)) {
            throw new ApiException('policy_refused', "The SSH access policy \"{$policy->name}\" is disabled or incomplete, so access to this server is refused.", 409);
        }
        if (! $policy->allow_sudo) {
            $levels = array_values(array_diff($levels, self::PRIVILEGED));
        }

        return [
            'id' => $policy->id, 'name' => $policy->name, 'scope' => $policy->scope, 'access_levels' => $levels,
            'connection_methods' => $methods, 'max_duration_minutes' => min(1440, (int) $policy->max_duration_minutes),
            'max_extensions' => (int) $policy->max_extensions, 'approval' => $policy->approval,
            'require_mfa' => (bool) $policy->require_mfa, 'allow_sudo' => (bool) $policy->allow_sudo,
            'allowed_cidrs' => array_values($policy->allowed_cidrs ?? []), 'max_concurrent_sessions' => (int) $policy->max_concurrent_sessions,
        ];
    }

    public function effectivePolicy(Server $server): array
    {
        return $this->snapshot($this->policyFor($server));
    }

    public static function requiresApproval(array $snapshot, Server $server, string $level): bool
    {
        return match ($snapshot['approval']) {
            'never' => false,
            'production_or_privileged' => $server->environment === 'production' || in_array($level, self::PRIVILEGED, true),
            default => true,
        };
    }

    // ---------------------------------------------------------------- lifecycle

    /**
     * Create (for yourself: ssh.request; for someone else: ssh.assign). Created approved only when the creator may
     * approve, is not the grantee, and the policy does not ask for a second person.
     *
     * @param  array{user_id?: ?string, access_level: string, connection_methods: list<string>, duration_minutes: int, purpose: string, ticket_ref?: ?string, project_id?: ?string, user_ssh_key_id?: ?string, starts_at?: ?string}  $data
     */
    public function create(User $actor, Server $server, array $data): SshAccessGrant
    {
        $granteeId = $data['user_id'] ?? null ?: $actor->id;
        $forSelf = $granteeId === $actor->id;
        $perm = $forSelf ? 'ssh.request' : 'ssh.assign';
        if (! $this->canOn($actor, $perm, $server)) {
            $msg = ! $this->can($actor, $perm, true)
                ? ($forSelf ? 'Your role does not allow requesting SSH access.' : 'Your role does not allow giving SSH access to someone else.')
                : 'This server is not assigned to you.';
            $this->denied(null, $server, $actor, $forSelf ? 'request' : 'assign', $msg);
            throw ApiException::forbidden($msg);
        }

        $grantee = User::find($granteeId);
        if (! $grantee || ! $this->holderCan($grantee, 'ssh.request')) {
            throw ApiException::validation(['user_id' => ['This person is not a member whose role may hold SSH access.']]);
        }
        $snapshot = $this->effectivePolicy($server);
        $level = $data['access_level'];
        if (! in_array($level, $snapshot['access_levels'], true)) {
            throw ApiException::validation(['access_level' => ["The policy \"{$snapshot['name']}\" does not allow this access level on this server."]]);
        }
        $methods = array_values(array_unique($data['connection_methods']));
        foreach ($methods as $m) {
            if (! in_array($m, $snapshot['connection_methods'], true)) {
                throw ApiException::validation(['connection_methods' => ['The policy does not allow '.self::METHODS[$m].' on this server.']]);
            }
            if (! $this->holderCan($grantee, "ssh.connect.{$m}")) {
                throw ApiException::validation(['connection_methods' => [$grantee->email.'\'s role does not allow '.self::METHODS[$m].'.']]);
            }
        }
        app(SshEnforcementService::class)->assertEnforceable($server, $methods); // fail closed (phase 2)
        $minutes = (int) $data['duration_minutes'];
        if ($minutes > $snapshot['max_duration_minutes']) {
            throw ApiException::validation(['duration_minutes' => ["The policy allows at most {$snapshot['max_duration_minutes']} minutes."]]);
        }
        $keyId = $data['user_ssh_key_id'] ?? null;
        if ($keyId && ! UserSshKey::whereKey($keyId)->where('user_id', $grantee->id)->exists()) {
            throw ApiException::validation(['user_ssh_key_id' => ['Choose one of '.($forSelf ? 'your' : 'this person\'s').' registered SSH keys.']]);
        }
        if (! $keyId && array_intersect($methods, ['ssh', 'sftp'])) {
            throw ApiException::validation(['user_ssh_key_id' => ['External SSH and SFTP need a registered public key (Account › SSH keys).']]);
        }
        if (($projectId = $data['project_id'] ?? null) && ! Project::whereKey($projectId)->exists()) {
            throw ApiException::validation(['project_id' => ['No such project.']]);
        }
        $startsAt = ! empty($data['starts_at']) ? \Illuminate\Support\Carbon::parse($data['starts_at'])->utc() : null;
        if ($startsAt && ($startsAt->lt(now()->subMinute()) || $startsAt->gt(now()->addDays(7)))) {
            throw ApiException::validation(['starts_at' => ['The start must be in the next 7 days.']]);
        }
        if ($startsAt && $startsAt->lte(now())) {
            $startsAt = null;
        }

        // Approved at once only when the creator may approve and either the policy does not ask for a second person or
        // the creator's role is exempt from SSH approval (Approval Center › Approval types; super_admin by default).
        $exempt = app(ApprovalCenter::class)->isExempt($actor, app(ApprovalCenter::class)->types()->get('ssh.temporary_access'));
        // Server Managers never approve their own creations (spec v2: no self-approval); their requests wait for someone else.
        $autoApprove = $this->canOn($actor, 'ssh.approve', $server) && $this->constraint($actor, 'ssh.approve') !== 'assigned'
            && (! self::requiresApproval($snapshot, $server, $level) || $exempt);

        $grant = DB::transaction(function () use ($actor, $server, $grantee, $snapshot, $level, $methods, $minutes, $keyId, $projectId, $startsAt, $data, $autoApprove, $exempt) {
            $grant = SshAccessGrant::create([
                'server_id' => $server->id, 'user_id' => $grantee->id, 'requested_by' => $actor->id,
                'user_ssh_key_id' => $keyId, 'policy_id' => $snapshot['id'], 'policy_snapshot' => $snapshot,
                'project_id' => $projectId, 'access_level' => $level, 'connection_methods' => $methods,
                'purpose' => trim($data['purpose']), 'ticket_ref' => $data['ticket_ref'] ?? null,
                'duration_minutes' => $minutes, 'starts_at' => $startsAt, 'status' => 'pending',
            ]);
            $this->record($grant, 'created', null, 'pending', null, ['access_level' => $level, 'methods' => $methods, 'duration_minutes' => $minutes, 'purpose' => $grant->purpose, 'ticket_ref' => $grant->ticket_ref, 'starts_at' => $startsAt?->toIso8601ZuluString()], $actor);
            if ($autoApprove) {
                $this->open($grant, $actor, $exempt && self::requiresApproval($snapshot, $server, $level)
                    ? 'Created by an approver whose role is exempt from SSH approval.'
                    : 'Created by an approver; the policy does not require a second person.', auto: true);
            }

            return $grant->fresh();
        });
        if ($grant->status === 'pending') {
            app(ApprovalCenter::class)->openForSsh($grant, $actor);   // shows in the Approval Center, with a follow-up case
        }

        return $grant;
    }

    /** Linux accounts offered for super-administrator access; any valid name may be typed. */
    public const LINUX_USERS = ['root', 'admin', 'ubuntu'];

    /**
     * Super-administrator access (docs/attention-approvals/PLAN.md §3): no approval, no task, no expiry, but still one
     * grant per person and server, keyed to the person's own key, recorded and revocable. Needs ssh.super_access and
     * the super_admin role. Asking again returns the open grant.
     */
    public function superAccess(User $actor, Server $server, array $data): SshAccessGrant
    {
        if ($actor->roleName() !== 'super_admin' || ! $this->can($actor, 'ssh.super_access', true)) {
            throw ApiException::forbidden('Only super administrators have open-ended SSH access. Request temporary access instead.');
        }
        $linux = strtolower(trim((string) ($data['linux_user'] ?? 'root')));
        if (! preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $linux)) {
            throw ApiException::validation(['linux_user' => ['Use a Linux account name: lower-case letters, digits, - and _.']]);
        }
        $keyId = $data['user_ssh_key_id'] ?? null;
        if ($keyId && ! UserSshKey::whereKey($keyId)->where('user_id', $actor->id)->exists()) {
            throw ApiException::validation(['user_ssh_key_id' => ['Choose one of your registered SSH keys.']]);
        }
        $snapshot = $this->effectivePolicy($server); // a disabled policy still refuses: fail closed for everyone

        return DB::transaction(function () use ($actor, $server, $linux, $keyId, $snapshot) {
            $open = SshAccessGrant::where('server_id', $server->id)->where('user_id', $actor->id)->where('open_ended', true)
                ->where('status', 'active')->lockForUpdate()->first();
            if ($open) {
                if ($open->linux_user !== $linux || ($keyId && $open->user_ssh_key_id !== $keyId)) {
                    $before = $open->linux_user;
                    $open->update(['linux_user' => $linux, 'user_ssh_key_id' => $keyId ?? $open->user_ssh_key_id]);
                    $this->record($open, 'super_access_changed', 'active', 'active', null, ['linux_user' => $linux, 'previous_linux_user' => $before], $actor);
                }

                return $open->fresh();
            }
            $grant = SshAccessGrant::create([
                'server_id' => $server->id, 'user_id' => $actor->id, 'requested_by' => $actor->id, 'user_ssh_key_id' => $keyId,
                'policy_id' => $snapshot['id'], 'policy_snapshot' => $snapshot, 'access_level' => 'admin',
                'connection_methods' => array_keys(self::METHODS), 'purpose' => 'Super administrator access',
                'duration_minutes' => 0, 'status' => 'active', 'open_ended' => true, 'linux_user' => $linux,
                'activated_at' => now(), 'expires_at' => null, 'decided_by' => $actor->id, 'decided_at' => now(),
                'decision_notes' => 'Super administrator: no approval, task or time limit required.',
            ]);
            $this->record($grant, 'super_access_opened', null, 'active', null, ['linux_user' => $linux, 'open_ended' => true, 'recording' => true], $actor);

            return $grant->fresh();
        });
    }

    /**
     * Emergency root (spec v2, D28 — the safest reading of the spec next to D6 and D16): break-glass started by a
     * Super Admin for themselves, after a current two-factor code. It is a time-boxed (≤ 60 minutes, no extension)
     * grant with full sudo on the person's own per-grant account and their own key, external SSH only; it is never a
     * direct root login (root keeps the owner's own key, D6). It needs no second person (the Super Admin is exempt,
     * D16), raises a critical alert so it is seen at once, and is otherwise an ordinary grant: logged, revocable,
     * expired by the panel and by the node's own dead-man timer.
     *
     * @param  array{duration_minutes: int, purpose: string, ticket_ref?: ?string, user_ssh_key_id: string, otp?: ?string}  $data
     */
    public function emergency(User $actor, Server $server, array $data): SshAccessGrant
    {
        return $this->guard(null, $server, $actor, 'emergency', function () use ($actor, $server, $data) {
            if ($actor->roleName() !== 'super_admin' || ! $this->canOn($actor, 'ssh.emergency', $server)) {
                throw ApiException::forbidden('Only Super Admins can start emergency root access.');
            }
            $snapshot = $this->effectivePolicy($server);
            if (! $this->policyFor($server)->allow_emergency) {
                throw ApiException::conflict("The policy \"{$snapshot['name']}\" does not allow emergency root on this server.");
            }
            if (! $actor->mfa_enabled || ! $actor->mfa_secret) {
                throw new ApiException('mfa_required', 'Emergency root needs two-factor authentication. Set up an authenticator app under Account › Security first.', 403);
            }
            if (! \App\Support\Totp::verify((string) $actor->mfa_secret, $data['otp'] ?? null)) {
                throw ApiException::validation(['otp' => ['That code is not valid. Enter the current code from your authenticator app.']]);
            }
            $minutes = (int) $data['duration_minutes'];
            if (! in_array($minutes, self::DURATIONS, true) || $minutes > self::EMERGENCY_MAX_MINUTES) {
                throw ApiException::validation(['duration_minutes' => ['Emergency root lasts at most '.self::EMERGENCY_MAX_MINUTES.' minutes.']]);
            }
            $keyId = $data['user_ssh_key_id'] ?? null;
            if (! $keyId || ! UserSshKey::whereKey($keyId)->where('user_id', $actor->id)->exists()) {
                throw ApiException::validation(['user_ssh_key_id' => ['Choose one of your registered SSH keys: emergency root signs in with your own key.']]);
            }
            app(SshEnforcementService::class)->assertEnforceable($server, ['ssh']);

            $grant = DB::transaction(function () use ($actor, $server, $snapshot, $minutes, $keyId, $data) {
                $grant = SshAccessGrant::create([
                    'server_id' => $server->id, 'user_id' => $actor->id, 'requested_by' => $actor->id, 'user_ssh_key_id' => $keyId,
                    'policy_id' => $snapshot['id'], 'policy_snapshot' => $snapshot, 'access_level' => 'admin', 'emergency' => true,
                    'connection_methods' => ['ssh'], 'purpose' => trim($data['purpose']), 'ticket_ref' => $data['ticket_ref'] ?? null,
                    'duration_minutes' => $minutes, 'status' => 'pending',
                ]);
                $this->record($grant, 'emergency_opened', null, 'pending', null, ['profile' => 'emergency_root', 'duration_minutes' => $minutes, 'step_up' => 'totp', 'ticket_ref' => $grant->ticket_ref], $actor);
                $this->open($grant, $actor, 'Emergency root started by a Super Admin after a two-factor check.', auto: true);

                return $grant->fresh();
            });
            \App\Models\Alert::create([
                'organization_id' => $server->organization_id, 'resource_type' => 'server', 'resource_id' => $server->id, 'severity' => 'critical', 'status' => 'open',
                'title' => "Emergency root access on {$server->name}",
                'message' => "{$actor->email} started emergency root access for {$minutes} minutes: {$grant->purpose}. It ends by itself; revoke it from the server's SSH tab if it is no longer needed.",
            ]);

            return $grant;
        });
    }

    /**
     * Approve a pending request: a second person holding ssh.approve on this server, never the grantee or the
     * requester, never above a Server Manager's limit, and never at another level than was asked for
     * ($asLevel, when the client sends one, must equal the request: an approver cannot raise it silently).
     */
    public function approve(SshAccessGrant $grant, User $actor, ?string $notes = null, ?string $asLevel = null): SshAccessGrant
    {
        $server = Server::findOrFail($grant->server_id);

        return $this->guard($grant, $server, $actor, 'approve', function () use ($grant, $server, $actor, $notes, $asLevel) {
            if (! $this->canOn($actor, 'ssh.approve', $server)) {
                throw ApiException::forbidden($this->can($actor, 'ssh.approve', true) ? 'This server is not assigned to you.' : 'Your role does not allow approving SSH access.');
            }

            return $this->locked($grant, function (SshAccessGrant $g) use ($actor, $notes, $server, $asLevel) {
                $this->expect($g, ['pending']);
                if ($actor->id === $g->user_id || $actor->id === $g->requested_by) {
                    throw ApiException::forbidden('A second person must approve this request. Nobody approves their own request.');
                }
                if ($asLevel !== null && $asLevel !== $g->access_level) {
                    throw ApiException::forbidden('An approver cannot change the requested access profile. Reject the request and ask for a new one instead.');
                }
                $this->assertWithinLimit($actor, $g, $server, 'ssh.approve');
                // The policy may have tightened since the request: re-check against the stored snapshot only.
                app(SshEnforcementService::class)->assertEnforceable($g->server, (array) $g->connection_methods);
                $this->open($g, $actor, $notes);

                return $g->fresh();
            });
        });
    }

    public function reject(SshAccessGrant $grant, User $actor, string $notes): SshAccessGrant
    {
        $server = Server::findOrFail($grant->server_id);

        return $this->guard($grant, $server, $actor, 'reject', fn () => $this->doReject($grant, $server, $actor, $notes));
    }

    private function doReject(SshAccessGrant $grant, Server $server, User $actor, string $notes): SshAccessGrant
    {
        if (! $this->canOn($actor, 'ssh.approve', $server)) {
            throw ApiException::forbidden($this->can($actor, 'ssh.approve', true) ? 'This server is not assigned to you.' : 'Your role does not allow rejecting SSH access requests.');
        }

        return $this->locked($grant, function (SshAccessGrant $g) use ($actor, $notes, $server) {
            $this->expect($g, ['pending']);
            if ($actor->id === $g->user_id) {
                throw ApiException::forbidden('You cannot decide your own request. Withdraw it instead.');
            }
            $this->assertWithinLimit($actor, $g, $server, 'ssh.approve');
            $g->update(['status' => 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $notes, 'ended_at' => now()]);
            $this->record($g, 'rejected', 'pending', 'rejected', $notes, [], $actor);

            return $g->fresh();
        });
    }

    public function extend(SshAccessGrant $grant, User $actor, int $minutes, ?string $notes = null): SshAccessGrant
    {
        $server = Server::findOrFail($grant->server_id);

        return $this->guard($grant, $server, $actor, 'extend', fn () => $this->doExtend($grant, $server, $actor, $minutes, $notes));
    }

    private function doExtend(SshAccessGrant $grant, Server $server, User $actor, int $minutes, ?string $notes): SshAccessGrant
    {
        if (! $this->canOn($actor, 'ssh.extend', $server)) {
            throw ApiException::forbidden($this->can($actor, 'ssh.extend', true) ? 'This server is not assigned to you.' : 'Your role does not allow extending SSH access. Ask an approver to extend it.');
        }
        if (! in_array($minutes, self::DURATIONS, true)) {
            throw ApiException::validation(['minutes' => ['Choose one of: '.implode(', ', self::DURATIONS).' minutes.']]);
        }

        return $this->locked($grant, function (SshAccessGrant $g) use ($actor, $minutes, $notes, $server) {
            $this->expect($g, ['active']);
            if ($g->open_ended) {
                throw ApiException::conflict('Super administrator access has no time limit to extend.');
            }
            if ($g->emergency) {
                throw ApiException::conflict('Emergency root access cannot be extended. Start a new one if it is still needed.');
            }
            $this->assertWithinLimit($actor, $g, $server, 'ssh.extend');
            $snap = $g->policy_snapshot;
            if ($actor->id === $g->user_id && self::requiresApproval($snap, $g->server, $g->access_level)) {
                throw ApiException::forbidden('This access needed a second person\'s approval; another approver must extend it.');
            }
            if ($g->extensions >= (int) ($snap['max_extensions'] ?? 0)) {
                throw ApiException::conflict('This access has been extended the most times the policy allows. Create a new access instead.');
            }
            $old = $g->expires_at->copy();
            $new = $old->copy()->addMinutes($minutes);
            $max = (int) ($snap['max_duration_minutes'] ?? 0);
            if ($g->activated_at->diffInMinutes($new) > $max) {
                throw ApiException::conflict("The policy allows at most {$max} minutes of access in total.");
            }
            $g->update(['expires_at' => $new, 'extensions' => $g->extensions + 1, 'original_expires_at' => $g->original_expires_at ?? $old]);
            $this->record($g, 'extended', 'active', 'active', $notes, ['old_expires_at' => $old->toIso8601ZuluString(), 'new_expires_at' => $new->toIso8601ZuluString(), 'minutes' => $minutes], $actor);

            return $g->fresh();
        });
    }

    /** The holder or requester may always end their own access; anyone else needs ssh.revoke. */
    public function revoke(SshAccessGrant $grant, User $actor, string $reason): SshAccessGrant
    {
        $own = $actor->id === $grant->user_id || $actor->id === $grant->requested_by;
        if (! $own) {
            $server = Server::findOrFail($grant->server_id);
            $this->guard($grant, $server, $actor, 'revoke', function () use ($actor, $server) {
                if (! $this->canOn($actor, 'ssh.revoke', $server)) {
                    throw ApiException::forbidden($this->can($actor, 'ssh.revoke', true) ? 'This server is not assigned to you.' : 'Your role does not allow revoking someone else\'s SSH access.');
                }
                if ($this->constraint($actor, 'ssh.revoke') === 'assigned' && ! $this->managerLimits($server)['may_revoke']) {
                    throw ApiException::forbidden('The policy for this server does not let Server Managers revoke access. Ask a Super Admin.');
                }
            });
        }

        return $this->locked($grant, function (SshAccessGrant $g) use ($actor, $reason) {
            $this->expect($g, SshAccessGrant::OPEN);
            $from = $g->status;
            $g->update(['status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now(), 'revoke_reason' => $reason, 'ended_at' => now()]);
            $this->record($g, $from === 'pending' && $actor->id === $g->user_id ? 'withdrawn' : 'revoked', $from, 'revoked', $reason, [], $actor);

            return $g->fresh();
        });
    }

    /** Emergency: revoke every open access in the organisation. */
    public function revokeAll(User $actor, string $reason): int
    {
        $this->must($actor, 'ssh.emergency', 'Only super administrators can revoke every SSH access.');
        $n = 0;
        foreach (SshAccessGrant::whereIn('status', SshAccessGrant::OPEN)->pluck('id') as $id) {
            $grant = SshAccessGrant::find($id);
            $done = $this->locked($grant, function (SshAccessGrant $g) use ($actor, $reason) {
                if (! in_array($g->status, SshAccessGrant::OPEN, true)) {
                    return false;
                }
                $from = $g->status;
                $g->update(['status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now(), 'revoke_reason' => $reason, 'ended_at' => now()]);
                $this->record($g, 'revoked', $from, 'revoked', $reason, ['emergency' => true], $actor);

                return true;
            });
            $n += $done ? 1 : 0;
        }
        $this->audit->log('ssh.emergency_revoke', 'ssh_access', null, ['revoked' => $n, 'reason' => $reason]);

        return $n;
    }

    /**
     * Scheduled (every minute): activate approved accesses whose start has come, expire accesses whose window
     * closed, and expire requests nobody decided in time. Returns [activated, expired].
     *
     * @return array{0: int, 1: int}
     */
    public function tick(): array
    {
        $now = now();
        $activated = $expired = 0;
        $ttl = (int) config('platform.approval_ttl_hours', 24);
        $due = SshAccessGrant::allTenants()->where(function ($q) use ($now, $ttl) {
            $q->where(fn ($q) => $q->whereIn('status', ['approved', 'active'])->where('expires_at', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', 'approved')->where('starts_at', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', 'pending')->where('created_at', '<=', $now->copy()->subHours($ttl)))
                ->orWhere(fn ($q) => $q->where('status', 'pending')->whereNotNull('starts_at')->where('starts_at', '<=', $now));
        })->pluck('organization_id', 'id');

        foreach ($due as $id => $orgId) {
            $this->tenant->as($orgId, function () use ($id, $now, $ttl, &$activated, &$expired) {
                $grant = SshAccessGrant::find($id);
                $before = $grant->status;
                $this->locked($grant, function (SshAccessGrant $g) use ($now, $ttl, $before, &$activated, &$expired) {
                    // settle() has already activated or expired approved/active rows.
                    if ($g->status === 'pending' && ($g->created_at->lte($now->copy()->subHours($ttl)) || ($g->starts_at && $g->starts_at->copy()->addMinutes($g->duration_minutes)->lte($now)))) {
                        $g->update(['status' => 'expired', 'ended_at' => $now]);
                        $this->record($g, 'expired', 'pending', 'expired', 'Nobody decided the request in time.', [], null);
                    }
                    if ($g->status !== $before) {
                        $g->status === 'active' ? $activated++ : ($g->status === 'expired' ? $expired++ : null);
                    }
                });
            });
        }

        app(SshEnforcementService::class)->checkUnconfirmed();

        return [$activated, $expired];
    }

    /**
     * Phase-2 gateway decision: may this person connect now with this method from this address? Fails closed.
     */
    public function authorizeConnection(SshAccessGrant $grant, User $user, string $method, ?string $ip = null): bool
    {
        try {
            $snap = $grant->policy_snapshot;
            $server = Server::allTenants()->find($grant->server_id);
            if ($grant->effectiveStatus() !== 'active' || $grant->user_id !== $user->id || ! $server || $server->maintenance
                || ! in_array($method, $grant->connection_methods ?? [], true) || ! is_array($snap)
                || ! in_array($method, $snap['connection_methods'] ?? [], true)) {
                return false;
            }
            $start = $grant->activated_at ?? $grant->starts_at;
            if (! $start || $start->gt(now())) {
                return false;
            }
            // Open-ended: super-administrator access only (role checked again at connect time); otherwise a window.
            if ($grant->open_ended ? ! $this->holderIsSuperAdmin($user) : (! $grant->expires_at || $grant->expires_at->lte(now()))) {
                return false;
            }
            $cidrs = $snap['allowed_cidrs'] ?? [];
            if ($cidrs) {
                if (! $ip) {
                    return false;
                }
                return IpUtils::checkIp($ip, $cidrs);
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function holderIsSuperAdmin(User $user): bool
    {
        return Membership::allTenants()->where('organization_id', $this->tenant->id())->where('user_id', $user->id)
            ->where('status', 'active')->accepted()->value('role') === 'super_admin';
    }

    /** The grant's one live (unrevoked, unexpired) certificate, if any. */
    public function liveCertificate(SshAccessGrant $g): ?\App\Models\SshCertificate
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('ssh_certificates')) {
            return null;
        }

        return \App\Models\SshCertificate::allTenants()->where('ssh_access_grant_id', $g->id)->whereNull('revoked_at')
            ->where('valid_before', '>', now())->orderByDesc('serial')->first();
    }

    /**
     * Phase 2 (docs/ssh-access/PLAN.md §10): the grantee downloads an OpenSSH certificate for their registered key,
     * valid until the access ends, for the grant's own account. Fails closed on every doubt: enforcement off, the node
     * account not confirmed, no key, the grantee's role no longer allowing the method, or — for production, privileged
     * or MFA-policy access (D5) — no second factor or a wrong code. A new certificate revokes the previous one.
     *
     * @return array{certificate: \App\Models\SshCertificate, config: string}
     */
    public function certificate(SshAccessGrant $grant, User $actor, ?string $otp): array
    {
        if ($actor->id !== $grant->user_id) {
            throw ApiException::forbidden('Only the person who holds this access can download its certificate.');
        }
        if (! SshEnforcementService::enabled() || ! SshEnforcementService::needsNode($grant)) {
            throw ApiException::conflict('This access has no SSH certificate: external SSH enforcement is off or the access has no SSH or SFTP method.');
        }

        return $this->locked($grant, function (SshAccessGrant $g) use ($actor, $otp) {
            $this->expect($g, ['active']);
            if ($g->enforcement !== 'enforced') {
                throw new ApiException('ssh_not_enforced', 'The server has not confirmed the account for this access yet. Try again in a minute.', 409);
            }
            $methods = array_values(array_intersect((array) $g->connection_methods, SshEnforcementService::NODE_METHODS));
            foreach ($methods as $m) {
                if (! $this->holderCan($actor, "ssh.connect.{$m}")) {
                    throw ApiException::forbidden('Your access no longer allows '.self::METHODS[$m].'.');
                }
            }
            $key = $g->user_ssh_key_id ? UserSshKey::whereKey($g->user_ssh_key_id)->where('user_id', $actor->id)->first() : null;
            if (! $key) {
                throw ApiException::conflict('The public key this access was granted for no longer exists. Ask for a new access with one of your keys.');
            }
            $server = Server::allTenants()->find($g->server_id);
            $stepUp = ($g->policy_snapshot['require_mfa'] ?? true) || $server?->environment === 'production' || in_array($g->access_level, self::PRIVILEGED, true);
            if ($stepUp) {
                if (! $actor->mfa_enabled || ! $actor->mfa_secret) {
                    throw new ApiException('mfa_required', 'This access needs two-factor authentication. Set up an authenticator app under Account › Security first.', 403);
                }
                if (! \App\Support\Totp::verify((string) $actor->mfa_secret, $otp)) {
                    throw ApiException::validation(['otp' => ['That code is not valid. Enter the current code from your authenticator app.']]);
                }
            }
            $cert = app(SshCertificateAuthorityService::class)->issue($g, $key, $actor);
            $this->record($g, 'certificate_issued', 'active', 'active', null, [
                'serial' => $cert->serial, 'key_fingerprint' => $cert->key_fingerprint, 'valid_before' => $cert->valid_before->toIso8601ZuluString(), 'step_up' => $stepUp,
            ], $actor);
            $host = 'ws-'.preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) $server?->name));
            $config = implode("\n", [
                "# WorkSuite SSH access {$g->id}: {$g->unix_account} on {$server?->name}, valid until {$cert->valid_before->toIso8601ZuluString()}",
                "# Save the certificate next to your private key ({$key->fingerprint}) as {$g->unix_account}-cert.pub.",
                "Host {$host}",
                "  HostName {$server?->ip}",
                "  User {$g->unix_account}",
                '  IdentityFile ~/.ssh/'.match (true) {
                    str_starts_with($key->public_key, 'sk-ssh-ed25519') => 'id_ed25519_sk', str_starts_with($key->public_key, 'sk-ecdsa') => 'id_ecdsa_sk',
                    str_starts_with($key->public_key, 'ssh-rsa') => 'id_rsa', str_starts_with($key->public_key, 'ecdsa') => 'id_ecdsa', default => 'id_ed25519',
                },
                "  CertificateFile ~/.ssh/{$g->unix_account}-cert.pub",
                '  IdentitiesOnly yes',
                '',
            ]);

            return ['certificate' => $cert, 'config' => $config];
        });
    }

    // ---------------------------------------------------------------- internals

    /** Approved → active now, or approved until a future scheduled start. */
    private function open(SshAccessGrant $g, User $actor, ?string $notes, bool $auto = false): void
    {
        // The window is the scheduled one when there is a start (a late approval does not move it), else from now.
        $expires = ($g->starts_at ?? now())->copy()->addMinutes($g->duration_minutes);
        if ($expires->lte(now())) {
            throw ApiException::conflict('The requested access window has already passed. Create a new access.');
        }
        $scheduled = $g->starts_at && $g->starts_at->gt(now());
        $start = $scheduled ? null : now();
        $g->update([
            'status' => $scheduled ? 'approved' : 'active', 'activated_at' => $start,
            'expires_at' => $expires, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_notes' => $notes,
        ]);
        $this->record($g, $auto ? 'auto_approved' : 'approved', 'pending', 'approved', $notes, ['expires_at' => $expires->toIso8601ZuluString()], $actor);
        if (! $scheduled) {
            $this->record($g, 'activated', 'approved', 'active', null, [], $actor);
        }
    }

    private function expect(SshAccessGrant $g, array $states): void
    {
        if (! in_array($g->status, $states, true)) {
            throw ApiException::conflict("This access is {$g->status}; that action is not possible now.");
        }
    }

    /**
     * Brings a locked row up to date before any action: a passed start activates it, a passed end expires it.
     * Without this an action could run on a state that the clock has already left.
     */
    private function settle(SshAccessGrant $g): void
    {
        if (in_array($g->status, ['approved', 'active'], true) && $g->expires_at && $g->expires_at->lte(now())) {
            $from = $g->status;
            $g->update(['status' => 'expired', 'ended_at' => $g->expires_at]);
            $this->record($g, 'expired', $from, 'expired', 'The access window ended.', [], null);
        } elseif ($g->status === 'approved' && $g->starts_at && $g->starts_at->lte(now())) {
            $g->update(['status' => 'active', 'activated_at' => $g->starts_at]);
            $this->record($g, 'activated', 'approved', 'active', 'The scheduled start was reached.', [], null);
        }
    }

    /** Runs a transition under a row lock, on the freshly read row. */
    private function locked(SshAccessGrant $grant, callable $fn): mixed
    {
        return DB::transaction(function () use ($grant, $fn) {
            $g = SshAccessGrant::allTenants()->lockForUpdate()->findOrFail($grant->id);
            $this->settle($g);

            return $fn($g);
        });
    }

    /** One timeline row and one hash-chained audit entry, in the caller's transaction. */
    public function record(SshAccessGrant $g, string $event, ?string $from, ?string $to, ?string $notes, array $meta, ?User $actor): SshAccessEvent
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $row = SshAccessEvent::create([
            'organization_id' => $g->organization_id, 'ssh_access_grant_id' => $g->id, 'server_id' => $g->server_id,
            'user_id' => $g->user_id, 'actor_id' => $actor?->id, 'actor' => $actor?->email ?? 'system',
            'event' => $event, 'from_status' => $from, 'to_status' => $to, 'notes' => $notes, 'meta' => $meta ?: null,
            'ip' => $actor ? $request?->ip() : null,
        ]);
        $this->audit->log('ssh.'.$event, 'ssh_access', $g->id, array_filter([
            'server_id' => $g->server_id, 'user_id' => $g->user_id, 'from' => $from, 'to' => $to, 'notes' => $notes,
        ] + $meta, fn ($v) => $v !== null), $g->organization_id, $actor?->id, $actor?->email ?? 'system');
        app(ApprovalCenter::class)->sshChanged($g, $event, $actor, $notes);   // keeps the Approval Center request in step
        app(SshEnforcementService::class)->onEvent($g, $event);              // phase 2: the node follows the lifecycle

        return $row;
    }

    // ---------------------------------------------------------------- presentation

    public function present(SshAccessGrant $g, ?User $viewer = null): array
    {
        $status = $g->effectiveStatus();
        $left = $status === 'active' && $g->expires_at ? max(0, now()->diffInSeconds($g->expires_at, false)) : null;
        $own = $viewer && ($viewer->id === $g->user_id || $viewer->id === $g->requested_by);
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;
        $display = self::displayStatus($g);
        $profile = self::profileOf($g->access_level, (bool) $g->emergency);
        $server = $g->relationLoaded('server') ? $g->server : null;

        return [
            'id' => $g->id,
            'server' => $g->relationLoaded('server') && $g->server ? ['id' => $g->server->id, 'name' => $g->server->name, 'environment' => $g->server->environment, 'status' => $g->server->status] : ['id' => $g->server_id],
            'user' => $person($g->user), 'requested_by' => $person($g->requester),
            'access_level' => $g->access_level, 'access_level_label' => self::LEVELS[$g->access_level][0] ?? $g->access_level,
            'connection_methods' => $g->connection_methods, 'purpose' => $g->purpose, 'ticket_ref' => $g->ticket_ref,
            'project_id' => $g->project_id, 'duration_minutes' => $g->duration_minutes,
            'status' => $status, 'expiring_soon' => $left !== null && $left <= self::EXPIRING_SOON * 60,
            // Spec v2: the truthful status. "active" only when the server's agent confirmed the account.
            'display_status' => $display, 'provisioned' => $display === 'active', 'provision_note' => self::provisionNote($g, $display),
            'profile' => $profile, 'profile_label' => self::PROFILES[$profile][0], 'emergency' => (bool) $g->emergency,
            'linux_account' => self::linuxAccount($g, $display),
            'user_role' => $g->user_id ? Membership::allTenants()->where('organization_id', $g->organization_id)->where('user_id', $g->user_id)->value('role') : null,
            'user_is_manager' => $g->user_id ? SshServerManager::allTenants()->where('server_id', $g->server_id)->where('user_id', $g->user_id)->exists() : false,
            'connect' => $this->connectInfo($g, $display, $viewer, $server),
            'starts_at' => $g->starts_at?->toIso8601ZuluString(), 'activated_at' => $g->activated_at?->toIso8601ZuluString(),
            'expires_at' => $g->expires_at?->toIso8601ZuluString(), 'expires_in_seconds' => $left,
            'original_expires_at' => $g->original_expires_at?->toIso8601ZuluString(), 'extensions' => $g->extensions,
            'decided_by' => $person($g->decider), 'decided_at' => $g->decided_at?->toIso8601ZuluString(), 'decision_notes' => $g->decision_notes,
            'revoked_by' => $person($g->revoker), 'revoked_at' => $g->revoked_at?->toIso8601ZuluString(), 'revoke_reason' => $g->revoke_reason,
            'key' => $g->key ? ['id' => $g->key->id, 'name' => $g->key->name, 'fingerprint' => $g->key->fingerprint] : null,
            'policy' => ['id' => $g->policy_snapshot['id'] ?? null, 'name' => $g->policy_snapshot['name'] ?? null],
            'requires_approval' => $g->server ? self::requiresApproval($g->policy_snapshot, $g->server, $g->access_level) : true,
            'open_ended' => (bool) $g->open_ended, 'linux_user' => $g->linux_user,
            'enforcement' => $g->enforcement ?? 'not_enforced', 'enforcement_message' => $g->enforcement_message,
            'unix_account' => $g->unix_account,
            'certificate' => ($c = $this->liveCertificate($g)) ? ['serial' => $c->serial, 'valid_before' => $c->valid_before?->toIso8601ZuluString(), 'key_fingerprint' => $c->key_fingerprint, 'issued_at' => $c->created_at?->toIso8601ZuluString()] : null,
            'created_at' => $g->created_at?->toIso8601ZuluString(),
            'can' => $viewer ? [
                'approve' => $status === 'pending' && ! $own && $server && $this->canOn($viewer, 'ssh.approve', $server) && $this->withinLimit($viewer, $g, $server, 'ssh.approve'),
                'reject' => $status === 'pending' && $viewer->id !== $g->user_id && $server && $this->canOn($viewer, 'ssh.approve', $server) && $this->withinLimit($viewer, $g, $server, 'ssh.approve'),
                'extend' => $status === 'active' && ! $g->open_ended && ! $g->emergency && $server && $this->canOn($viewer, 'ssh.extend', $server) && $this->withinLimit($viewer, $g, $server, 'ssh.extend') && $g->extensions < (int) ($g->policy_snapshot['max_extensions'] ?? 0),
                'revoke' => in_array($status, SshAccessGrant::OPEN, true) && ($own || ($server && $this->canOn($viewer, 'ssh.revoke', $server)
                    && ($this->constraint($viewer, 'ssh.revoke') !== 'assigned' || $this->safeLimits($server)['may_revoke']))),
                'certificate' => $viewer->id === $g->user_id && $display === 'active' && SshEnforcementService::needsNode($g),
            ] : null,
        ];
    }

    /**
     * The status the screen shows (spec v2): requested, approved, provisioning, active, failed, expired, revoked or
     * rejected. "active" means the server's agent confirmed the person's account; an approved access that nothing
     * provisioned (enforcement off, web terminal only, open-ended records) stays "approved".
     */
    public static function displayStatus(SshAccessGrant $g): string
    {
        $s = $g->effectiveStatus();
        if ($s === 'pending') {
            return 'requested';
        }
        if ($s !== 'active') {
            return $s; // approved (scheduled), expired, revoked, rejected
        }
        if ($g->open_ended || ! SshEnforcementService::enabled() || ! SshEnforcementService::needsNode($g)) {
            return 'approved';
        }

        return match ($g->enforcement) {
            'enforced' => 'active',
            'pending' => 'provisioning',
            'failed' => 'failed',
            default => 'approved',
        };
    }

    public static function provisionNote(SshAccessGrant $g, string $display): ?string
    {
        return match (true) {
            $display === 'active' => null,
            $display === 'provisioning' => 'Waiting for the server\'s agent to confirm the account. Connection options appear once it does.',
            $display === 'failed' => 'The server could not provision the account: '.($g->enforcement_message ?: 'the agent reported a failure.'),
            $display !== 'approved' => null,
            (bool) $g->open_ended => 'Record only: open-ended access is never provisioned on the server (D16). Take time-boxed access to connect.',
            ! SshEnforcementService::enabled() => 'Not provisioned: SSH enforcement is switched off on this panel, so no account exists on the server and nobody can connect with this access.',
            ! SshEnforcementService::needsNode($g) => 'Not provisioned: the in-app terminal for the host is not available yet, and this access has no external SSH or SFTP.',
            $g->effectiveStatus() === 'approved' => 'Approved for a scheduled start; the account is provisioned when it starts.',
            default => 'Not provisioned yet.',
        };
    }

    /** The grant's Linux account and its state on the server: planned, provisioning, provisioned, failed or locked (home kept). */
    public static function linuxAccount(SshAccessGrant $g, string $display): ?array
    {
        if ($g->open_ended || ! SshEnforcementService::needsNode($g)) {
            return null;
        }
        $name = $g->unix_account ?: SshEnforcementService::account($g);
        $state = match (true) {
            in_array($g->enforcement, ['revoked'], true) => 'locked',
            in_array($g->enforcement, ['kill_pending', 'unconfirmed'], true) => $g->enforcement,
            $display === 'active' => 'provisioned',
            $display === 'provisioning' => 'provisioning',
            $display === 'failed' => 'failed',
            default => 'planned',
        };

        return ['name' => $name, 'state' => $state];
    }

    /**
     * What the viewer may connect with. Nothing is offered until the agent confirmed the account; the in-app host
     * terminal is not built yet and says so. Instructions use the person's own key and the grant's own account,
     * never a password or key material.
     */
    private function connectInfo(SshAccessGrant $g, string $display, ?User $viewer, ?Server $server): array
    {
        $holder = $viewer && $viewer->id === $g->user_id;
        $terminal = ['available' => false, 'reason' => 'The in-app terminal for host access is not available yet (phase 3): the panel opens no shell on the host today.'];
        $external = ['available' => false, 'reason' => match (true) {
            ! SshEnforcementService::needsNode($g) => 'This access has no external SSH or SFTP.',
            $display !== 'active' => self::provisionNote($g, $display) ?? 'This access is not active.',
            ! $holder => 'Only the person who holds this access can connect with it.',
            default => null,
        }];
        if ($external['reason'] === null && $server) {
            $host = (string) ($server->ip ?: $server->hostname ?: '');
            $external = [
                'available' => $host !== '', 'reason' => $host === '' ? 'This server has no address yet.' : null,
                'host' => $host, 'account' => $g->unix_account, 'methods' => array_values(array_intersect((array) $g->connection_methods, SshEnforcementService::NODE_METHODS)),
                'key_file' => \App\Support\SshCommands::keyFile($g->key?->name), 'key_fingerprint' => $g->key?->fingerprint,
                'certificate_file' => $g->unix_account.'-cert.pub', 'expires_at' => $g->expires_at?->toIso8601ZuluString(),
            ];
        }

        return ['terminal' => $terminal, 'external' => $external];
    }

    private function withinLimit(User $viewer, SshAccessGrant $g, Server $server, string $permission): bool
    {
        try {
            $this->assertWithinLimit($viewer, $g, $server, $permission);

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    /** Manager limits that never throw (no policy = nothing allowed). */
    public function safeLimits(Server $server): array
    {
        try {
            return $this->managerLimits($server);
        } catch (ApiException) {
            return ['max_profile' => 'none', 'may_revoke' => false];
        }
    }

    /** The viewer's place on one server's SSH screen (spec v2 §Roles), and what that lets them decide. */
    public function scopeFor(User $viewer, Server $server): array
    {
        $role = $viewer->roleName();
        $approve = $this->constraint($viewer, 'ssh.approve');
        $limits = $this->safeLimits($server);

        return [
            'role' => $role,
            'kind' => match (true) {
                $role === 'super_admin' => 'super_admin',
                $approve === 'assigned' && $this->isManagerOn($viewer, $server->id) => 'server_manager',
                $approve !== null && $approve !== 'assigned' && $approve !== 'read' => 'approver',
                default => 'user',
            },
            'manager' => $this->isManagerOn($viewer, $server->id),
            'max_profile' => $approve === null || $approve === 'read' || ! $this->canOn($viewer, 'ssh.approve', $server) ? 'none'
                : ($approve === 'assigned' ? $limits['max_profile'] : 'sudo'),
            'may_revoke' => $this->canOn($viewer, 'ssh.revoke', $server) && ($this->constraint($viewer, 'ssh.revoke') !== 'assigned' || $limits['may_revoke']),
            'policies' => $this->canOn($viewer, 'ssh.policies', $server) && $this->constraint($viewer, 'ssh.policies') !== 'assigned',
            'emergency' => $role === 'super_admin' && $this->canOn($viewer, 'ssh.emergency', $server),
        ];
    }

    /** What is recorded for this server, and what is not (spec v2: show the actual coverage). */
    public function coverage(Server $server): array
    {
        $ready = SshEnforcementService::enabled() && $server->ssh_enforcement === 'ready';

        return [
            'access_events' => ['state' => 'on', 'text' => 'Requests, approvals, provisioning, expiry and revocation are recorded in the panel: an append-only timeline plus the hash-chained audit log.'],
            'server_log' => ['state' => $ready ? 'on' : 'off', 'path' => '/var/log/work-suite/ssh/YYYY-MM-DD.jsonl',
                'text' => $ready ? 'The server\'s agent writes every access event to a date-named JSON Lines file (root:adm, 0640) and ships it to the panel.' : 'Not written: the server has not confirmed SSH enforcement, so its agent keeps no SSH log yet.'],
            'sign_ins' => ['state' => $ready ? 'on' : 'off', 'text' => $ready ? 'Sign-ins and sign-outs of WorkSuite accounts (key, certificate serial, source address) are read from the server\'s journal by its agent.' : 'Not collected: needs SSH enforcement on this server.'],
            'terminal_recording' => ['state' => 'unsupported', 'text' => 'Not available: terminal input and output of host sessions are not recorded. External SSH sessions connect straight to the server, outside any gateway.'],
            'command_capture' => ['state' => 'unsupported', 'text' => 'Not available: commands typed in SSH sessions are not captured. For sudo profiles, sudo itself logs each sudo command (with I/O logs) on the server only.'],
        ];
    }

    /** Agent event names the panel accepts with a heartbeat (agent/internal/executor/sshlog.go). */
    public const AGENT_EVENTS = [
        'node_configured', 'node_configure_failed', 'node_configure_rolled_back', 'node_account_provisioned', 'node_account_updated',
        'node_provision_failed', 'node_account_locked', 'node_sessions_terminated', 'node_revoke_failed', 'node_expired_locally',
        'ssh_login_accepted', 'ssh_login_failed', 'ssh_session_closed',
    ];

    private const AGENT_META = ['account', 'result', 'message', 'processes_killed', 'method', 'key_fingerprint', 'cert_id', 'serial',
        'source_ip', 'source_port', 'session_id', 'expires_at', 'profile', 'access_level', 'sudo', 'command_id', 'hostname', 'home_kept', 'observed_at', 'emergency', 'ticket_ref', 'target_user_id', 'approver_id', 'revoked_by'];

    /**
     * Events the server's agent shipped with a heartbeat (date-named log on the node → here, the protected central
     * copy). Stored once per agent event id; anything outside the known names and fields is dropped, never stored.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function ingestAgentEvents(Server $server, array $events): int
    {
        $n = 0;
        foreach (array_slice($events, 0, 500) as $e) {
            $id = (string) ($e['id'] ?? '');
            $event = (string) ($e['event'] ?? '');
            if (! preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $id) || ! in_array($event, self::AGENT_EVENTS, true)) {
                continue;
            }
            if (SshAccessEvent::allTenants()->where('server_id', $server->id)->where('agent_event_id', $id)->exists()) {
                continue;
            }
            $grantId = is_string($e['grant_id'] ?? null) && \Illuminate\Support\Str::isUuid($e['grant_id']) ? $e['grant_id'] : null;
            $grant = $grantId ? SshAccessGrant::allTenants()->where('server_id', $server->id)->find($grantId) : null;
            $meta = [];
            foreach (self::AGENT_META as $k) {
                $v = $e[$k] ?? null;
                if (is_scalar($v)) {
                    $meta[$k] = is_string($v) ? mb_substr($v, 0, 500) : $v;
                }
            }
            try {
                $at = isset($e['ts']) ? \Illuminate\Support\Carbon::parse((string) $e['ts'])->utc() : now();
            } catch (\Throwable) {
                $at = now();
            }
            if ($at->gt(now()->addMinutes(5))) {
                $at = now();
            }
            try {
                SshAccessEvent::create([
                    'organization_id' => $server->organization_id, 'ssh_access_grant_id' => $grant?->id, 'server_id' => $server->id,
                    'user_id' => $grant?->user_id, 'actor_id' => null, 'actor' => 'agent', 'event' => $event,
                    'from_status' => null, 'to_status' => null, 'notes' => isset($meta['message']) ? (string) $meta['message'] : null,
                    'meta' => $meta ?: null, 'ip' => isset($meta['source_ip']) && filter_var($meta['source_ip'], FILTER_VALIDATE_IP) ? $meta['source_ip'] : null,
                    'source' => 'agent', 'agent_event_id' => $id, 'created_at' => $at,
                ]);
            } catch (\Illuminate\Database\QueryException) {
                continue; // the same event arrived twice at once
            }
            $this->audit->log('ssh.'.$event, 'ssh_access', $grant?->id, array_filter(['server_id' => $server->id, 'agent_event_id' => $id] + $meta, fn ($v) => $v !== null),
                $server->organization_id, null, 'agent');
            $n++;
        }

        return $n;
    }

    public static function presentEvent(SshAccessEvent $e): array
    {
        $g = $e->relationLoaded('grant') ? $e->grant : null;

        return [
            'id' => $e->id, 'grant_id' => $e->ssh_access_grant_id, 'server_id' => $e->server_id, 'user_id' => $e->user_id,
            'actor' => $e->actor, 'event' => $e->event, 'from_status' => $e->from_status, 'to_status' => $e->to_status,
            'notes' => $e->notes, 'meta' => $e->meta, 'ip' => $e->ip, 'purpose' => $g?->purpose, 'source' => $e->source ?? 'panel',
            'created_at' => $e->created_at?->toIso8601ZuluString(),
        ];
    }

    /** Stat cards over the accesses the viewer may see (optionally one server). */
    public function stats(User $user, ?string $serverId = null): array
    {
        $q = fn () => $this->scopeVisible(SshAccessGrant::query(), $user)->when($serverId, fn ($q) => $q->where('server_id', $serverId));
        $now = now();

        return [
            'active' => $q()->whereIn('status', ['active', 'approved'])->where(fn ($w) => $w->where('expires_at', '>', $now)->orWhere('open_ended', true))
                ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))->count(),
            // Spec v2: only accesses the server's agent confirmed count as provisioned; sessions are not tracked yet.
            'provisioned' => $q()->whereIn('status', ['active', 'approved'])->where('expires_at', '>', $now)->where('enforcement', 'enforced')
                ->where('open_ended', false)->get()->filter(fn (SshAccessGrant $g) => self::displayStatus($g) === 'active')->count(),
            'provisioning' => SshEnforcementService::enabled() ? $q()->where('status', 'active')->where('expires_at', '>', $now)->where('enforcement', 'pending')->count() : 0,
            'failed' => SshEnforcementService::enabled() ? $q()->where('status', 'active')->where('expires_at', '>', $now)->where('enforcement', 'failed')->count() : 0,
            'live_sessions' => null, // not tracked: sessions connect to the server directly (phase 3 adds the gateway)
            'pending' => $q()->where('status', 'pending')->count(),
            'expired' => $q()->where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($x) => $x->whereIn('status', ['active', 'approved'])->where('expires_at', '<=', $now)))->count(),
            'scheduled' => $q()->where('status', 'approved')->where('starts_at', '>', $now)->count(),
        ];
    }
}
