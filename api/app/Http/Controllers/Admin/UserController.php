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
                    'invited' => $q->whereNotNull('invite_token_hash')->where('status', '!=', 'suspended'),
                    'active' => $q->whereNull('invite_token_hash')->where('status', 'active'),
                    default => $q->where('status', $v),
                };
            },
            'search' => function ($q, $v) {
                $term = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $v))).'%';
                $q->whereHas('user', fn ($u) => $u->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term])));
            },
        ];
    }

    /** The overview cards: everyone, active, invited (not yet accepted) and suspended members of this organisation. */
    public function stats()
    {
        $all = Membership::query()->get(['status', 'invite_token_hash', 'role']);
        $service = config('iam.service_roles');

        return $this->data([
            'total' => $all->count(),
            'active' => $all->filter(fn ($m) => $m->status === 'active' && ! $m->invite_token_hash)->count(),
            'invited' => $all->filter(fn ($m) => $m->status !== 'suspended' && $m->invite_token_hash)->count(),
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
        $rbac = app(Rbac::class);
        $grants = $rbac->matrix()[$m->role] ?? [];
        $perms = \App\Models\Permission::whereIn('name', array_keys($grants))->orderBy('name')->get(['name', 'label'])
            ->map(function ($p) use ($grants) {
                [$module, $moduleLabel, $action, $cell] = PermissionCatalog::place($p->name, $p->label);

                return ['name' => $p->name, 'label' => $p->label, 'module' => $module, 'module_label' => $moduleLabel, 'action' => $action, 'cell' => $cell,
                    'constraint' => $grants[$p->name]['constraint'], 'requires_approval' => $grants[$p->name]['requires_approval'], 'source' => 'role'];
            })->values();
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
            'can_manage' => $request->user()->id !== $id && app(Rbac::class)->roleCovers($request->user()->roleName(), $m->role) && ! $user->managed_by_wsc,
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
            // Software, not a person (the Cloud Admin enterprise account): shown apart from people.
            'service_account' => in_array($m->role, config('iam.service_roles'), true) || str_ends_with((string) $m->user?->email, '.invalid'),
        ];
    }

    /** Creates (or reuses) the user and an invited membership. */
    public static function invite(string $email, string $role, ?string $name = null): array
    {
        $email = strtolower($email);
        $user = User::firstOrCreate(['email' => $email], ['name' => $name ?? Str::before($email, '@'), 'password' => Str::random(40)]);
        if (Membership::where('user_id', $user->id)->exists()) {
            throw ApiException::conflict("{$email} is already a member of this organisation.");
        }
        $token = Str::random(40);
        $membership = Membership::create(['user_id' => $user->id, 'role' => $role, 'status' => 'active', 'invite_token_hash' => hash('sha256', $token)]);
        if (! $user->current_organization_id) {
            $user->forceFill(['current_organization_id' => $membership->organization_id])->save();
        }

        $url = rtrim(config('platform.panel_url'), '/').'/invite/'.$token;
        // EML-1: the invitation email; a mail failure must not lose the invite (the URL is returned too).
        try {
            app(\App\Services\EmailTemplateService::class)->send('invite', $user, [
                'inviter' => (string) (auth()->user()?->name ?? 'An administrator'), 'organization' => (string) \App\Models\Organization::find($membership->organization_id)?->name,
                'role' => str_replace('_', ' ', $role), 'accept_url' => $url,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return self::present($membership->load('user')) + ['invite_url' => $url];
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
        $membership->update(['invite_token_hash' => hash('sha256', $token)]);
        $url = rtrim(config('platform.panel_url'), '/').'/invite/'.$token;
        rescue(fn () => app(\App\Services\EmailTemplateService::class)->send('invite', $membership->user, [
            'inviter' => (string) ($request->user()->name ?? 'An administrator'), 'organization' => (string) \App\Models\Organization::find($membership->organization_id)?->name,
            'role' => str_replace('_', ' ', $membership->role), 'accept_url' => $url,
        ]), report: true);
        $this->log('users.invite_resent', $membership);

        return $this->data(self::present($membership->load('user')) + ['invite_url' => $url]);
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
        if (! app(Rbac::class)->roleCovers($actor, $roleName)) {
            throw ApiException::forbidden('You can’t give a role with more access than your own ('.$role->label.').');
        }
    }

    /** Nobody acts on a member whose role reaches further than their own (a Super Admin by an owner, and so on). */
    private function guardOutranks(Request $request, Membership $membership): void
    {
        $actor = $request->user()->roleName();
        if ($membership->role === 'super_admin' && $actor !== 'super_admin') {
            throw ApiException::forbidden('Only a Super Admin can change a Super Admin.');
        }
        if (! app(Rbac::class)->roleCovers($actor, $membership->role)) {
            throw ApiException::forbidden('This member’s role has more access than yours; ask someone with at least the same access.');
        }
    }

    /** An organisation keeps one owner, and the platform keeps one active Super Admin. */
    private function guardLastOwner(Membership $membership, ?string $newRole): void
    {
        if ($membership->role === 'owner' && $newRole !== 'owner' && Membership::where('role', 'owner')->count() <= 1) {
            throw ApiException::conflict('An organisation needs at least one owner.');
        }
        if ($membership->role === 'super_admin' && $newRole !== 'super_admin' && $membership->status === 'active' && ! $membership->invite_token_hash
            && Membership::allTenants()->where('role', 'super_admin')->where('status', 'active')->whereNull('invite_token_hash')->count() <= 1) {
            throw ApiException::conflict('This is the last active Super Admin. Make someone else a Super Admin first.');
        }
    }
}
