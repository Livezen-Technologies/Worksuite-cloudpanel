<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Support\Lists;
use App\Support\PermissionCatalog;
use App\Support\Rbac;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function index(Request $request)
    {
        return response()->json(Lists::paginate(Membership::with('user'), $request, [], ['created_at', 'role'], self::filters(), fn (Membership $m) => self::present($m)));
    }

    /** List filters: role, the overview tabs (status=active|invited|suspended) and a name/e-mail search. */
    private static function filters(): array
    {
        return [
            'role' => 'role',
            'status' => function ($q, $v) {
                match ($v) {
                    'invited' => $q->whereNotNull('invite_token_hash')->where('status', '!=', 'suspended')->where(fn ($w) => $w->whereNull('invite_expires_at')->orWhere('invite_expires_at', '>', now())),
                    'expired' => $q->whereNotNull('invite_token_hash')->where('status', '!=', 'suspended')->where('invite_expires_at', '<=', now()),
                    'active' => $q->whereNull('invite_token_hash')->where('status', 'active'),
                    default => $q->where('status', $v),
                };
            },
            'ids' => fn ($q, $v) => $q->whereIn('user_id', array_slice(array_filter(explode(',', (string) $v)), 0, 500)),
            'search' => function ($q, $v) {
                $term = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $v))).'%';
                $q->whereHas('user', fn ($u) => $u->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term])));
            },
        ];
    }

    /** The overview cards: everyone, active, invited (not yet accepted) and suspended members of this organisation. */
    public function stats()
    {
        $all = Membership::query()->get(['status', 'invite_token_hash', 'invite_expires_at', 'role']);
        $expired = fn ($m) => $m->status !== 'suspended' && $m->invite_token_hash && $m->invite_expires_at && \Illuminate\Support\Carbon::parse($m->invite_expires_at)->lte(now());
        $service = config('iam.service_roles');

        return $this->data([
            'total' => $all->count(),
            'active' => $all->filter(fn ($m) => $m->status === 'active' && ! $m->invite_token_hash)->count(),
            'invited' => $all->filter(fn ($m) => $m->status !== 'suspended' && $m->invite_token_hash && ! $expired($m))->count(),
            'expired_invitations' => $all->filter($expired)->count(),
            'suspended' => $all->where('status', 'suspended')->count(),
            'service_accounts' => $all->whereIn('role', $service)->count(),
        ]);
    }

    /** CSV of the members matching the same filters as the list (no secrets: no tokens, no invite links). */
    public function export(Request $request)
    {
        $q = Membership::with('user')->orderBy('created_at');
        foreach (self::filters() as $param => $f) {
            $v = $request->query($param);
            if ($v !== null && $v !== '' && $v !== 'all') {
                is_string($f) ? $q->where($f, $v) : $f($q, $v);
            }
        }
        $labels = Role::pluck('label', 'name');
        $rows = $q->get()->map(fn (Membership $m) => self::present($m));
        app(\App\Services\AuditLogger::class)->log('users.export', 'users', null, ['rows' => $rows->count()]);
        $cell = function ($v): string {
            $v = (string) $v;
            if ($v !== '' && str_contains('=+-@', $v[0])) {
                $v = "'".$v; // no spreadsheet formulas
            }

            return '"'.str_replace('"', '""', $v).'"';
        };
        $out = implode(',', ['Name', 'Email', 'Role', 'Status', 'Sign-in', 'Two-factor', 'Managed in WorkSuite Cloud', 'Service account', 'Last active', 'Joined'])."\n";
        foreach ($rows as $r) {
            $status = $r['status'] === 'suspended' ? 'suspended' : ($r['invited'] ? 'invited' : $r['status']);
            $out .= implode(',', array_map($cell, [$r['name'], $r['email'], $labels[$r['role']] ?? $r['role'], $status, $r['sign_in_method'],
                $r['mfa_enabled'] ? 'yes' : 'no', $r['managed_by_wsc'] ? 'yes' : 'no', $r['service_account'] ? 'yes' : 'no',
                $r['last_activity_at'] ?? $r['last_login_at'] ?? '', $r['created_at']]))."\n";
        }

        return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="users-'.now()->format('Y-m-d').'.csv"']);
    }

    /** The user details page: membership, role, permissions from the role, apps and projects, security and activity. */
    public function show(Request $request, string $id)
    {
        $m = Membership::with('user')->where('user_id', $id)->firstOrFail();
        $user = $m->user;
        $role = Role::where('name', $m->role)->first();
        $perms = collect(self::explain($m)['permissions'])->filter(fn ($p) => $p['effective'] !== null)
            ->map(fn ($p) => ['name' => $p['name'], 'label' => $p['label'], 'module' => $p['module'], 'module_label' => $p['module_label'], 'action' => $p['action'], 'cell' => $p['cell'],
                'constraint' => $p['effective']['constraint'], 'requires_approval' => $p['effective']['requires_approval'], 'source' => $p['source']])->values();
        $projects = \DB::table('project_members')->join('projects', 'projects.id', '=', 'project_members.project_id')
            ->where('project_members.user_id', $id)->where('projects.organization_id', $m->organization_id)
            ->orderBy('projects.name')->get(['projects.id', 'projects.name', 'project_members.role', 'project_members.created_at']);
        $apps = \DB::table('application_members')->join('applications', 'applications.id', '=', 'application_members.application_id')
            ->where('application_members.user_id', $id)->where('applications.organization_id', $m->organization_id)
            ->orderBy('applications.name')->get(['applications.id', 'applications.name']);
        $sessions = $user->tokens()->where('organization_id', $m->organization_id)->orderByDesc('last_used_at')->limit(50)->get()
            ->map(fn ($t) => ['id' => $t->id, 'kind' => $t->name === 'session' ? 'session' : 'api_token', 'name' => $t->name === 'session' ? 'Browser session' : $t->name,
                'created_at' => $t->created_at?->toIso8601ZuluString(), 'last_used_at' => $t->last_used_at?->toIso8601ZuluString(), 'expires_at' => $t->expires_at?->toIso8601ZuluString()])->values();
        $ssh = \Illuminate\Support\Facades\Schema::hasTable('ssh_access_grants')
            ? \DB::table('ssh_access_grants')->where('user_id', $id)->where('organization_id', $m->organization_id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')
            : collect();
        $activity = \DB::table('audit_logs')->where('organization_id', $m->organization_id)
            ->where(fn ($q) => $q->where('user_id', $id)->orWhere(fn ($q) => $q->whereIn('resource_type', ['users', 'memberships'])->where('resource_id', $id)))
            ->orderByDesc('id')->limit(50)->get(['id', 'user_id', 'actor', 'action', 'resource_type', 'resource_id', 'ip', 'created_at'])
            ->map(fn ($a) => ['id' => $a->id, 'action' => $a->action, 'by_them' => $a->user_id === $id, 'actor' => $a->actor, 'resource_type' => $a->resource_type,
                'ip' => $a->ip, 'created_at' => \Illuminate\Support\Carbon::parse($a->created_at)->toIso8601ZuluString()])->values();

        return $this->data(self::present($m) + [
            'role_label' => $role?->label ?? $m->role, 'role_kind' => PermissionCatalog::kind($m->role), 'role_scope' => $role?->scope,
            'role_archived' => (bool) $role?->archived_at,
            'organization' => \App\Models\Organization::find($m->organization_id)?->only(['id', 'name']),
            'wsc_linked' => (bool) $user->wsc_sub,
            'permissions' => $perms,
            'projects' => $projects, 'applications' => $apps,
            'security' => [
                'mfa_enabled' => (bool) $user->mfa_enabled, 'passkeys' => \App\Models\Passkey::where('user_id', $id)->count(),
                'email_verified' => (bool) $user->email_verified_at, 'sign_in_method' => $user->sign_in_method,
                'sessions' => $sessions, 'ssh_access' => $ssh,
            ],
            'activity' => $activity,
            'can_manage' => $request->user()->id !== $id && $this->outranks($request, $m) && ! $user->managed_by_wsc,
            'can_override' => $request->user()->id !== $id && $this->outranks($request, $m) && ! self::isService($m),
            'overrides' => count(app(Rbac::class)->overrides($m->organization_id, $m->user_id)),
        ]);
    }

    public static function present(Membership $m): array
    {
        return [
            'id' => $m->user_id, 'membership_id' => $m->id, 'name' => $m->user?->name, 'email' => $m->user?->email, 'role' => $m->role, 'status' => $m->status,
            'sign_in_method' => $m->user?->mfa_enabled ? $m->user->sign_in_method.'+mfa' : $m->user?->sign_in_method, 'mfa_enabled' => (bool) $m->user?->mfa_enabled,
            'last_login_at' => $m->user?->last_login_at?->toIso8601ZuluString(), 'last_activity_at' => $m->user?->last_activity_at?->toIso8601ZuluString(),
            'created_at' => $m->created_at?->toIso8601ZuluString(), 'invited' => (bool) $m->invite_token_hash,
            'managed_by_wsc' => (bool) $m->user?->managed_by_wsc,
            // Invitation (§4): pending, expired or failed (the e-mail did not go out); null once accepted.
            'invite_status' => self::inviteStatus($m),
            'invite_expires_at' => $m->invite_token_hash && $m->invite_expires_at ? \Illuminate\Support\Carbon::parse($m->invite_expires_at)->toIso8601ZuluString() : null,
            'invite_sent_at' => $m->invite_token_hash && $m->invite_sent_at ? \Illuminate\Support\Carbon::parse($m->invite_sent_at)->toIso8601ZuluString() : null,
            // Software, not a person (the Cloud Admin enterprise account): shown apart from people.
            'service_account' => in_array($m->role, config('iam.service_roles'), true) || str_ends_with((string) $m->user?->email, '.invalid'),
        ];
    }

    /** Days an invitation link stays valid (D9). */
    public const INVITE_DAYS = 7;

    public static function inviteStatus(Membership $m): ?string
    {
        if (! $m->invite_token_hash) {
            return null;
        }
        if ($m->invite_expires_at && \Illuminate\Support\Carbon::parse($m->invite_expires_at)->lte(now())) {
            return 'expired';
        }

        return $m->invite_delivery === 'failed' ? 'failed' : 'pending';
    }

    /** Sends (or re-sends) the invitation e-mail and records whether it went out. A mail failure never loses the invite. */
    private static function sendInvite(Membership $membership, string $url): void
    {
        $sent = true;
        try {
            app(\App\Services\EmailTemplateService::class)->send('invite', $membership->user, [
                'inviter' => (string) (auth()->user()?->name ?? 'An administrator'), 'organization' => (string) \App\Models\Organization::find($membership->organization_id)?->name,
                'role' => str_replace('_', ' ', $membership->role), 'accept_url' => $url,
            ]);
        } catch (\Throwable $e) {
            report($e);
            $sent = false;
        }
        $membership->forceFill(['invite_delivery' => $sent ? 'sent' : 'failed'])->save();
    }

    /** Creates (or reuses) the user and an invited membership. No duplicate memberships or invitations. */
    public static function invite(string $email, string $role, ?string $name = null): array
    {
        $email = strtolower($email);
        $user = User::firstOrCreate(['email' => $email], ['name' => $name ?? Str::before($email, '@'), 'password' => Str::random(40)]);
        if ($existing = Membership::where('user_id', $user->id)->first()) {
            throw ApiException::conflict($existing->invite_token_hash
                ? "{$email} already has an invitation to this organisation. Resend or revoke it instead."
                : "{$email} is already a member of this organisation.");
        }
        $token = Str::random(40);
        try {
            $membership = Membership::create(['user_id' => $user->id, 'role' => $role, 'status' => 'active', 'invite_token_hash' => hash('sha256', $token),
                'invite_expires_at' => now()->addDays(self::INVITE_DAYS), 'invite_sent_at' => now(), 'invited_by' => auth()->id()]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Two invitations for the same address at once (a double click, two admins): the unique key keeps one.
            throw ApiException::conflict("{$email} already has an invitation to this organisation. Resend or revoke it instead.");
        }
        if (! $user->current_organization_id) {
            $user->forceFill(['current_organization_id' => $membership->organization_id])->save();
        }

        $url = rtrim(config('platform.panel_url'), '/').'/invite/'.$token;
        // EML-1: the invitation email; a mail failure must not lose the invite (the URL is returned too).
        self::sendInvite($membership->load('user'), $url);
        app(\App\Services\AuditLogger::class)->log('users.invite', 'users', $user->id, ['email' => $email, 'role' => $role, 'delivery' => $membership->invite_delivery]);

        return self::present($membership->fresh()->load('user')) + ['invite_url' => $url];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'name' => 'nullable|string|max:120', 'role' => 'required|exists:roles,name']);
        $this->guardAssignable($request, $data['role']);

        return $this->data(self::invite($data['email'], $data['role'], $data['name'] ?? null), 201);
    }

    public function update(Request $request, string $id)
    {
        $data = $request->validate(['role' => 'required|exists:roles,name']);
        if ($id === $request->user()->id) {
            throw ApiException::conflict('You cannot change your own role; ask another owner.');
        }
        $membership = Membership::with('user')->where('user_id', $id)->firstOrFail();
        if ($membership->user?->managed_by_wsc) {
            throw ApiException::conflict('This role is managed in WorkSuite Cloud. Change it there under the admin\'s App access.');
        }
        $this->guardOutranks($request, $membership);
        $this->guardAssignable($request, $data['role']);
        $this->guardLastOwner($membership, $data['role']);
        $from = $membership->role;
        $membership->update(['role' => $data['role']]);
        app(Rbac::class)->flush();
        app(\App\Services\AuditLogger::class)->log('users.role_change', 'users', $membership->user_id, ['email' => $membership->user?->email, 'from' => $from, 'to' => $data['role']]);

        return $this->data(self::present($membership->load('user')));
    }

    public function destroy(Request $request, string $id)
    {
        $membership = Membership::with('user')->where('user_id', $id)->firstOrFail();
        $this->guardOutranks($request, $membership);
        $this->guardLastOwner($membership, null);
        $membership->delete();
        $this->log('users.remove', $membership);
        $membership->user?->tokens()->where('organization_id', $membership->organization_id)->delete();

        return response()->noContent();
    }

    /** Emails the member a password reset link (the same one-hour link as "Forgot password"). */
    public function sendPasswordReset(Request $request, string $id)
    {
        $membership = $this->member($request, $id);
        app(\App\Http\Controllers\AccountRecoveryController::class)->sendReset($membership->user);
        $this->log('users.password_reset_sent', $membership);

        return $this->data(['sent' => true, 'email' => $membership->user->email]);
    }

    /** Turns off the member's two-factor so they can set it up again (a lost phone). */
    public function resetMfa(Request $request, string $id)
    {
        $membership = $this->member($request, $id);
        $membership->user->forceFill(['mfa_enabled' => false, 'mfa_secret' => null, 'mfa_recovery_codes' => null])->save();
        $membership->user->tokens()->where('name', 'session')->delete();
        rescue(fn () => app(\App\Services\EmailTemplateService::class)->notify('two_factor_disabled', $membership->user, ['time' => now()->toDayDateTimeString().' UTC']), report: true);
        $this->log('users.mfa_reset', $membership);

        return $this->data(self::present($membership->fresh()->load('user')));
    }

    /** Suspends or reactivates the member here: a suspended member cannot sign in to this organisation. */
    public function status(Request $request, string $id)
    {
        $data = $request->validate(['status' => 'required|in:active,suspended']);
        $membership = $this->member($request, $id);
        if ($data['status'] === 'suspended') {
            $this->guardLastOwner($membership, null);
            $membership->user->tokens()->where('organization_id', $membership->organization_id)->delete();
        }
        $membership->update(['status' => $data['status']]);
        $this->log('users.'.($data['status'] === 'suspended' ? 'suspend' : 'reactivate'), $membership);

        return $this->data(self::present($membership->load('user')));
    }

    /** Sends a new invitation link (the old one stops working). */
    public function resendInvite(Request $request, string $id)
    {
        $membership = $this->member($request, $id, false);
        if (! $membership->invite_token_hash) {
            throw ApiException::conflict('This member has already accepted the invitation.');
        }
        $token = Str::random(40);
        $membership->update(['invite_token_hash' => hash('sha256', $token), 'invite_expires_at' => now()->addDays(self::INVITE_DAYS), 'invite_sent_at' => now()]);
        $url = rtrim(config('platform.panel_url'), '/').'/invite/'.$token;
        self::sendInvite($membership, $url);
        $this->log('users.invite_resent', $membership);

        return $this->data(self::present($membership->load('user')) + ['invite_url' => $url]);
    }

    /** Revokes (cancels) an invitation that has not been accepted: the link stops working and the membership goes. */
    public function revokeInvite(Request $request, string $id)
    {
        $membership = $this->member($request, $id, false);
        if (! $membership->invite_token_hash) {
            throw ApiException::conflict('This member has already accepted the invitation. Suspend or remove them instead.');
        }
        $membership->delete();
        $this->log('users.invite_revoked', $membership);

        return $this->data(['revoked' => true, 'id' => $id]);
    }

    /**
     * POST /users/bulk {action, ids[], role?}: one action on many members, each through the same guards as the single
     * action, with a result per row (ok, or the refusal and why). Never yourself: the single actions refuse that too.
     */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:suspend,reactivate,role,resend_invite,revoke_invite',
            'ids' => 'required|array|min:1|max:100', 'ids.*' => 'uuid',
            'role' => 'required_if:action,role|nullable|exists:roles,name',
        ]);
        $results = [];
        foreach (array_values(array_unique($data['ids'])) as $id) {
            $sub = Request::create('/', 'POST', match ($data['action']) {
                'role' => ['role' => $data['role']], 'suspend' => ['status' => 'suspended'], 'reactivate' => ['status' => 'active'], default => [],
            });
            $sub->setUserResolver(fn () => $request->user());
            try {
                match ($data['action']) {
                    'role' => $this->update($sub, $id),
                    'suspend', 'reactivate' => $this->status($sub, $id),
                    'resend_invite' => $this->resendInvite($sub, $id),
                    'revoke_invite' => $this->revokeInvite($sub, $id),
                };
                $results[] = ['id' => $id, 'ok' => true];
            } catch (ApiException $e) {
                $results[] = ['id' => $id, 'ok' => false, 'code' => $e->errorCode, 'message' => $e->fields ? collect($e->fields)->flatten()->first() : $e->getMessage()];
            } catch (\Illuminate\Validation\ValidationException $e) {
                $results[] = ['id' => $id, 'ok' => false, 'message' => collect($e->errors())->flatten()->first()];
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $results[] = ['id' => $id, 'ok' => false, 'message' => 'Not a member of this organisation.'];
            }
        }
        $ok = count(array_filter($results, fn ($r) => $r['ok']));
        app(\App\Services\AuditLogger::class)->log('users.bulk', 'users', null, ['action' => $data['action'], 'role' => $data['role'] ?? null, 'rows' => count($results), 'ok' => $ok]);

        return $this->data(['action' => $data['action'], 'ok' => $ok, 'failed' => count($results) - $ok, 'results' => $results]);
    }

    /** A member of this organisation; nobody acts on themselves here (use the account page). */
    private function member(Request $request, string $id, bool $notSelf = true): Membership
    {
        if ($notSelf && $id === $request->user()->id) {
            throw ApiException::conflict('Use your account page to change your own sign-in.');
        }
        $membership = Membership::with('user')->where('user_id', $id)->firstOrFail();
        $this->guardOutranks($request, $membership);

        return $membership;
    }

    private function log(string $action, Membership $m): void
    {
        app(\App\Services\AuditLogger::class)->log($action, 'users', $m->user_id, ['email' => $m->user?->email]);
    }

    /**
     * No privilege escalation when handing out a role: it must exist and not be archived, a platform (staff) role
     * needs a platform actor, and the actor's own role must hold everything the role grants.
     */
    private function guardAssignable(Request $request, string $roleName): void
    {
        $role = Role::where('name', $roleName)->firstOrFail();
        $actor = $request->user()->roleName();
        if ($role->archived_at) {
            throw ApiException::validation(['role' => ['This role is archived and can’t be given to anyone.']]);
        }
        if ($roleName === 'super_admin' && $actor !== 'super_admin') {
            throw ApiException::forbidden('Only a Super Admin can grant Super Admin.');
        }
        if ($role->scope === 'platform' && ! $this->seesAllTenants($request)) {
            throw ApiException::forbidden('Only platform staff can give a staff role.');
        }
        if (Rbac::notCovered($request->user()->effectivePermissions(), app(Rbac::class)->matrix()[$roleName] ?? []) !== []) {
            throw ApiException::forbidden('You can’t give a role with more access than your own ('.$role->label.').');
        }
    }

    /** Whether the actor's effective permissions cover everything the member effectively holds (role plus overrides). */
    private function outranks(Request $request, Membership $membership): bool
    {
        if ($membership->role === 'super_admin' && $request->user()->roleName() !== 'super_admin') {
            return false;
        }
        $target = app(Rbac::class)->effective($membership->organization_id, $membership->user_id, $membership->role);

        return Rbac::notCovered($request->user()->effectivePermissions(), $target) === [];
    }

    /** Nobody acts on a member whose role reaches further than their own (a Super Admin by an owner, and so on). */
    private function guardOutranks(Request $request, Membership $membership): void
    {
        $actor = $request->user()->roleName();
        if ($membership->role === 'super_admin' && $actor !== 'super_admin') {
            throw ApiException::forbidden('Only a Super Admin can change a Super Admin.');
        }
        if (! $this->outranks($request, $membership)) {
            throw ApiException::forbidden('This member’s role has more access than yours; ask someone with at least the same access.');
        }
    }

    /**
     * An organisation keeps one owner, and the platform keeps one active Super Admin. Only accepted members count
     * (finding 8, D21): a pending invitation is not an owner yet, and changing or removing one is never refused here.
     */
    private function guardLastOwner(Membership $membership, ?string $newRole): void
    {
        if ($membership->role === 'owner' && $newRole !== 'owner' && $membership->isAccepted()
            && Membership::where('role', 'owner')->accepted()->count() <= 1) {
            throw ApiException::conflict('An organisation needs at least one owner.');
        }
        if ($membership->role === 'super_admin' && $newRole !== 'super_admin' && self::isFullSuperAdmin($membership) && self::fullSuperAdmins() <= 1) {
            throw ApiException::conflict('This is the last active Super Admin. Make someone else a Super Admin first.');
        }
    }

    /**
     * Active, accepted Super Admin memberships that can still manage people (no unexpired Deny of users.manage):
     * the platform must keep at least one, or nobody could undo a mistake without the console.
     */
    private static function fullSuperAdmins(): int
    {
        return Membership::allTenants()->where('role', 'super_admin')->where('status', 'active')->accepted()
            ->whereNotExists(fn ($q) => self::deniesUsersManage($q->selectRaw('1')->from('user_permission_overrides as o')
                ->whereColumn('o.organization_id', 'memberships.organization_id')->whereColumn('o.user_id', 'memberships.user_id')))
            ->count();
    }

    private static function isFullSuperAdmin(Membership $m): bool
    {
        return $m->role === 'super_admin' && $m->status === 'active' && ! $m->invite_token_hash
            && ! self::deniesUsersManage(\DB::table('user_permission_overrides as o')->where('o.organization_id', $m->organization_id)->where('o.user_id', $m->user_id))->exists();
    }

    private static function deniesUsersManage($q)
    {
        return $q->where('o.permission', 'users.manage')->where('o.effect', 'deny')
            ->where(fn ($w) => $w->whereNull('o.expires_at')->orWhere('o.expires_at', '>', now()));
    }

    private static function isService(Membership $m): bool
    {
        return in_array($m->role, config('iam.service_roles'), true);
    }

    /**
     * Effective Permissions: every permission with what the role gives, the person's override and the result, and
     * why (Rbac::evaluate). Expired overrides are left out: they no longer count.
     */
    private static function explain(Membership $m): array
    {
        $rbac = app(Rbac::class);
        $staff = $rbac->scopeOf($m->role) === 'platform';
        $ceiling = $rbac->customerCeiling();
        $names = \App\Models\User::whereIn('id', collect($rbac->overrides($m->organization_id, $m->user_id))->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $rows = \App\Models\Permission::orderBy('name')->get(['name', 'label'])->map(function ($p) use ($rbac, $m, $staff, $ceiling, $names) {
            [$module, $moduleLabel, $action, $cell] = PermissionCatalog::place($p->name, $p->label);
            $e = $rbac->evaluate($m->organization_id, $m->user_id, $m->role, $p->name);
            $o = $e['override'];

            return ['name' => $p->name, 'label' => $p->label, 'module' => $module, 'module_label' => $moduleLabel, 'action' => $action, 'cell' => $cell,
                'role_grant' => $e['role_grant'], 'effective' => $e['grant'], 'source' => $e['source'], 'reason' => $e['reason'],
                'override' => $o ? ['effect' => $o['effect'], 'constraint' => $o['constraint'], 'requires_approval' => (bool) $o['requires_approval'], 'reason' => $o['reason'],
                    'expires_at' => $o['expires_at'] ? \Illuminate\Support\Carbon::parse($o['expires_at'])->toIso8601ZuluString() : null,
                    'set_by' => $names[$o['created_by']] ?? null, 'updated_at' => $o['updated_at'] ? \Illuminate\Support\Carbon::parse($o['updated_at'])->toIso8601ZuluString() : null] : null,
                'role_only' => Rbac::roleOnly($p->name), 'outside_entitlement' => ! $staff && ! isset($ceiling[$p->name]) && ! $e['role_grant']];
        });

        return [
            'user_id' => $m->user_id, 'role' => $m->role, 'role_scope' => $rbac->scopeOf($m->role), 'service_account' => self::isService($m),
            'managed_by_wsc' => (bool) $m->user?->managed_by_wsc,
            'order' => ['platform restriction', 'organisation / app entitlement', 'explicit deny', 'personal allow', 'role'],
            'summary' => [
                'effective' => $rows->whereNotNull('effective')->count(), 'from_role' => $rows->where('source', 'role')->count(),
                'allowed' => $rows->where('source', 'allow')->count(), 'denied' => $rows->where('source', 'deny')->count(), 'total' => $rows->count(),
            ],
            'permissions' => $rows->values()->all(),
        ];
    }

    /** GET /users/{id}/effective-permissions: the Effective Permissions view. */
    public function effective(Request $request, string $id)
    {
        $m = Membership::with('user')->where('user_id', $id)->firstOrFail();

        return $this->data(self::explain($m) + ['can_override' => $request->user()->id !== $id && $this->outranks($request, $m) && ! self::isService($m)]);
    }

    /**
     * PUT /users/{id}/overrides/{permission}: Inherit (remove the override), Allow or Deny one permission for one person.
     * Guards: never yourself, never someone who outranks you, never a service account; an Allow can't exceed what you
     * hold yourself, can't add a role-only permission, can't cross the customer entitlement boundary and can't be
     * given to an account managed in WorkSuite Cloud (a Deny can: restricting is always safe); the last Super Admin
     * who can manage people keeps users.manage.
     */
    public function override(Request $request, string $id, string $permission)
    {
        $data = $request->validate([
            'effect' => 'required|in:inherit,allow,deny',
            'constraint' => ['nullable', 'required_if:effect,allow', \Illuminate\Validation\Rule::in(RoleController::CONSTRAINTS)],
            'requires_approval' => 'boolean',
            'reason' => 'required_unless:effect,inherit|nullable|string|min:3|max:300',
            'expires_at' => 'nullable|date|after:now',
        ]);
        \App\Models\Permission::where('name', $permission)->firstOrFail();
        if ($id === $request->user()->id) {
            throw ApiException::conflict('You can’t change your own permissions; ask another administrator.');
        }
        $m = Membership::with('user')->where('user_id', $id)->firstOrFail();
        $this->guardOutranks($request, $m);
        if (self::isService($m)) {
            throw ApiException::conflict('Service accounts take their role only; change the role instead.');
        }
        $rbac = app(Rbac::class);
        if ($data['effect'] === 'allow') {
            if ($m->user?->managed_by_wsc) {
                throw ApiException::conflict('This person’s access is managed in WorkSuite Cloud. You can deny a permission here, but grants come from WorkSuite Cloud.');
            }
            if (Rbac::roleOnly($permission)) {
                throw ApiException::validation(['effect' => ['Only a role can give this permission.']]);
            }
            if ($rbac->scopeOf($m->role) !== 'platform' && ! isset($rbac->customerCeiling()[$permission])) {
                throw ApiException::validation(['effect' => ['Customer accounts can’t hold this permission (outside the organisation’s entitlement).']]);
            }
            $want = [$permission => ['constraint' => $data['constraint'], 'requires_approval' => (bool) ($data['requires_approval'] ?? false)]];
            if (Rbac::notCovered($request->user()->effectivePermissions(), $want) !== []) {
                throw ApiException::forbidden('You can only allow what you hold yourself, as far as yours reaches and with approval where yours needs it.');
            }
        }
        if ($data['effect'] === 'deny' && $permission === 'users.manage' && self::isFullSuperAdmin($m) && self::fullSuperAdmins() <= 1) {
            throw ApiException::conflict('This is the last active Super Admin who can manage people. Make someone else a Super Admin first.');
        }

        $before = \DB::table('user_permission_overrides')->where('organization_id', $m->organization_id)->where('user_id', $m->user_id)->where('permission', $permission)->first();
        \DB::transaction(function () use ($data, $m, $permission, $before, $request) {
            $q = \DB::table('user_permission_overrides')->where('organization_id', $m->organization_id)->where('user_id', $m->user_id)->where('permission', $permission);
            if ($data['effect'] === 'inherit') {
                $q->delete();
            } else {
                $row = ['effect' => $data['effect'], 'constraint' => $data['effect'] === 'allow' ? $data['constraint'] : null,
                    'requires_approval' => $data['effect'] === 'allow' && ($data['requires_approval'] ?? false), 'reason' => $data['reason'],
                    'expires_at' => isset($data['expires_at']) ? \Illuminate\Support\Carbon::parse($data['expires_at']) : null,
                    'created_by' => $request->user()->id, 'updated_at' => now()];
                $before ? $q->update($row) : \DB::table('user_permission_overrides')->insert($row + ['id' => (string) Str::uuid(),
                    'organization_id' => $m->organization_id, 'user_id' => $m->user_id, 'permission' => $permission, 'created_at' => now()]);
            }
            app(\App\Services\AuditLogger::class)->log('users.permission_override', 'users', $m->user_id, [
                'email' => $m->user?->email, 'permission' => $permission, 'from' => $before->effect ?? 'inherit', 'to' => $data['effect'],
                'constraint' => $data['constraint'] ?? null, 'requires_approval' => (bool) ($data['requires_approval'] ?? false),
                'expires_at' => $data['expires_at'] ?? null, 'reason' => $data['reason'] ?? null,
            ]);
        });
        $rbac->flush();

        return $this->effective($request, $id);
    }
}
