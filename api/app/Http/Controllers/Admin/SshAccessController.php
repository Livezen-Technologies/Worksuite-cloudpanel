<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\SshAccessPolicy;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshAccessService;
use App\Support\Lists;
use App\Support\Rbac;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * SSH Access Management, phase 1 (docs/ssh-access/PLAN.md §8): server SSH tab and Security › SSH Access Management.
 * Route middleware checks the permission; SshAccessService checks it again, plus ownership and the lifecycle.
 */
class SshAccessController extends Controller
{
    public function __construct(private SshAccessService $ssh) {}

    private function listing(Request $request, ?string $serverId = null): array
    {
        $request->validate([
            'status' => 'nullable|string|in:all,pending,approved,active,expired,revoked,rejected,open',
            'server_id' => 'nullable|uuid', 'user_id' => 'nullable|uuid', 'access_level' => 'nullable|string|max:20',
        ]);
        $user = $request->user();
        $query = $this->ssh->scopeVisible(SshAccessGrant::query(), $user)
            ->with(['server', 'user', 'requester', 'decider', 'revoker', 'key'])
            ->when($serverId, fn ($q) => $q->where('server_id', $serverId));
        $now = now();
        $result = Lists::paginate($query, $request, ['purpose', 'ticket_ref'], ['created_at', 'expires_at', 'status'], [
            'server_id', 'user_id', 'access_level',
            // Status filters follow the clock, as the rows do (an active row past its end is expired).
            'status' => fn ($q, $v) => match ($v) {
                'open' => $q->whereIn('status', SshAccessGrant::OPEN)->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
                'active' => $q->whereIn('status', ['active', 'approved'])->where(fn ($w) => $w->where('expires_at', '>', $now)->orWhere('open_ended', true))->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now)),
                'approved' => $q->where('status', 'approved')->where('starts_at', '>', $now),
                'expired' => $q->where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($x) => $x->whereIn('status', ['active', 'approved'])->where('expires_at', '<=', $now))),
                default => $q->where('status', $v),
            },
        ], fn (SshAccessGrant $g) => $this->ssh->present($g, $user));
        $result['stats'] = $this->ssh->stats($user, $serverId);

        return $result;
    }

    /** GET /servers/{id}/ssh/access: the server's accesses and its stat cards. */
    public function serverIndex(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $this->ssh->assertServerVisible($request->user(), $server);
        $out = $this->listing($request, $server->id);
        try {
            $out['policy'] = $this->ssh->effectivePolicy($server);
        } catch (\App\Exceptions\ApiException $e) {
            $out['policy'] = null;
            $out['policy_error'] = $e->getMessage();
        }
        $out['server'] = ['id' => $server->id, 'name' => $server->name, 'environment' => $server->environment, 'status' => $server->status];
        $out['enforcement'] = $this->enforcementState($server);
        // Spec v2: who the viewer is here, what is recorded, and the server's approval limits.
        $out['scope'] = $this->ssh->scopeFor($request->user(), $server);
        $out['coverage'] = $this->ssh->coverage($server);
        $out['limits'] = $this->ssh->safeLimits($server) + ['allow_emergency' => (bool) (rescue(fn () => $this->ssh->policyFor($server)->allow_emergency, false, false))];

        return response()->json($out);
    }

    /** Phase 2: whether this panel enforces SSH access on nodes, and this node's state. */
    private function enforcementState(Server $server): array
    {
        $ca = app(\App\Services\SshCertificateAuthorityService::class);
        $current = \App\Models\SshCertificateAuthority::where('status', 'current')->first();

        return [
            'enabled' => \App\Services\SshEnforcementService::enabled(), 'ca_configured' => $ca->configured(),
            'ca_fingerprint' => $current?->fingerprint,
            'state' => $server->ssh_enforcement, 'at' => $server->ssh_enforcement_at ? \Illuminate\Support\Carbon::parse($server->ssh_enforcement_at)->toIso8601ZuluString() : null,
            'message' => $server->ssh_enforcement_message,
        ];
    }

    /** GET /servers/{id}/ssh/enforcement */
    public function enforcement(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $this->ssh->assertServerVisible($request->user(), $server);

        return $this->data($this->enforcementState($server));
    }

    /** POST /servers/{id}/ssh/enforcement: push the CA trust, KRL and sshd drop-in to the node (ssh.policies). */
    public function configureEnforcement(Request $request, string $id)
    {
        $server = app(\App\Services\SshEnforcementService::class)->configure(Server::findOrFail($id), $request->user());

        return $this->data($this->enforcementState($server), 202);
    }

    /** POST /ssh/access/{id}/certificate {otp}: the grantee's OpenSSH certificate (step-up MFA where required). */
    public function certificate(Request $request, string $id)
    {
        $data = $request->validate(['otp' => 'nullable|string|max:12']);
        $grant = $this->ssh->findVisible($request->user(), $id);
        $out = $this->ssh->certificate($grant, $request->user(), $data['otp'] ?? null);
        $c = $out['certificate'];

        return $this->data([
            'certificate' => $c->certificate, 'serial' => $c->serial, 'principal' => $c->principal, 'key_fingerprint' => $c->key_fingerprint,
            'valid_after' => $c->valid_after->toIso8601ZuluString(), 'valid_before' => $c->valid_before->toIso8601ZuluString(),
            'ca_fingerprint' => $c->authority?->fingerprint, 'file_name' => $c->principal.'-cert.pub', 'ssh_config' => $out['config'],
        ], 201);
    }

    /** POST /servers/{id}/ssh/access: create or request temporary access. */
    public function store(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $data = $request->validate([
            'user_id' => 'nullable|uuid',
            'access_level' => ['required', Rule::in(array_keys(SshAccessService::LEVELS))],
            'connection_methods' => 'required|array|min:1|max:3',
            'connection_methods.*' => ['string', Rule::in(array_keys(SshAccessService::METHODS))],
            'duration_minutes' => ['required', 'integer', Rule::in(SshAccessService::DURATIONS)],
            'purpose' => 'required|string|min:10|max:2000',
            'ticket_ref' => 'nullable|string|max:120',
            'project_id' => 'nullable|uuid',
            'user_ssh_key_id' => 'nullable|uuid',
            'starts_at' => 'nullable|date',
        ], ['purpose.min' => 'Describe the task in at least 10 characters: every access is tied to a purpose.']);
        $grant = $this->ssh->create($request->user(), $server, $data);

        return $this->data($this->ssh->present($grant->load(['server', 'user', 'requester', 'decider', 'revoker', 'key']), $request->user()), 201);
    }

    /** GET /servers/{id}/ssh/super-access: the super-administrator panel (open grant, Linux users, commands). */
    public function superAccessShow(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $user = $request->user();
        $available = $user->roleName() === 'super_admin' && $this->ssh->can($user, 'ssh.super_access', true);
        $grant = $available ? SshAccessGrant::where('server_id', $server->id)->where('user_id', $user->id)->where('open_ended', true)
            ->where('status', 'active')->with(['server', 'user', 'requester', 'decider', 'revoker', 'key'])->first() : null;

        return $this->data($this->superPayload($server, $user, $available, $grant, $request->query('linux_user'), $request->query('user_ssh_key_id')));
    }

    /** POST /servers/{id}/ssh/super-access: open (or return) the open-ended access; recorded, revocable. */
    public function superAccess(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $data = $request->validate(['linux_user' => 'required|string|max:32', 'user_ssh_key_id' => 'nullable|uuid']);
        $grant = $this->ssh->superAccess($request->user(), $server, $data)->load(['server', 'user', 'requester', 'decider', 'revoker', 'key']);

        return $this->data($this->superPayload($server, $request->user(), true, $grant), 201);
    }

    private function superPayload(Server $server, User $user, bool $available, ?SshAccessGrant $grant, ?string $linux = null, ?string $keyId = null): array
    {
        $keys = UserSshKey::where('user_id', $user->id)->orderBy('name')->get(['id', 'name', 'fingerprint']);
        $key = $grant?->key ?? ($keyId ? $keys->firstWhere('id', $keyId) : $keys->first());
        $linuxUser = $grant?->linux_user ?? (is_string($linux) && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $linux) ? $linux : 'root');

        return [
            'available' => $available,
            'grant' => $grant ? $this->ssh->present($grant, $user) : null,
            'linux_users' => SshAccessService::LINUX_USERS,
            'linux_user' => $linuxUser,
            'keys' => $keys->values(),
            'key' => $key ? ['id' => $key->id, 'name' => $key->name, 'fingerprint' => $key->fingerprint] : null,
            // Spec v2: no connection instructions for access nothing provisioned. Open-ended access is a record only (D16).
            'commands' => [],
            'provisioned' => false,
            'recording' => false,
            'connect' => ['enabled' => false, 'message' => 'Record only: open-ended access is never provisioned on the server (D16). Use Emergency root or take time-boxed access to connect.'],
        ];
    }

    /** GET /ssh/access: every access the viewer may see. */
    public function index(Request $request)
    {
        return response()->json($this->listing($request));
    }

    public function show(Request $request, string $id)
    {
        $grant = $this->ssh->findVisible($request->user(), $id)->load(['server', 'user', 'requester', 'decider', 'revoker', 'key']);
        $events = SshAccessEvent::where('ssh_access_grant_id', $grant->id)->orderBy('id')->get()->map(fn ($e) => SshAccessService::presentEvent($e));

        return $this->data($this->ssh->present($grant, $request->user()) + ['events' => $events]);
    }

    public function approve(Request $request, string $id)
    {
        $data = $request->validate(['notes' => 'nullable|string|max:2000', 'access_level' => 'nullable|string|max:20']);

        return $this->respond($request, $this->ssh->approve($this->ssh->findVisible($request->user(), $id), $request->user(), $data['notes'] ?? null, $data['access_level'] ?? null));
    }

    /** POST /servers/{id}/ssh/emergency: break-glass for a Super Admin, after a current two-factor code (D28). */
    public function emergency(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $data = $request->validate([
            'duration_minutes' => ['required', 'integer', Rule::in([15, 30, 60])],
            'purpose' => 'required|string|min:10|max:2000', 'ticket_ref' => 'nullable|string|max:120',
            'user_ssh_key_id' => 'required|uuid', 'otp' => 'nullable|string|max:12',
        ], ['purpose.min' => 'Say why emergency root is needed, in at least 10 characters.']);
        $grant = $this->ssh->emergency($request->user(), $server, $data);

        return $this->data($this->ssh->present($grant->load(['server', 'user', 'requester', 'decider', 'revoker', 'key']), $request->user()), 201);
    }

    // ---------------------------------------------------------------- server managers (spec v2)

    /** Only a full-reach ssh.policies holder (a Super Admin by default) assigns Server Managers. */
    private function mustManagePolicy(Request $request, Server $server, string $action): void
    {
        $u = $request->user();
        if (! $this->ssh->canOn($u, 'ssh.policies', $server) || $this->ssh->constraint($u, 'ssh.policies') === 'assigned') {
            $msg = 'Only a Super Admin can assign Server Managers or change SSH policy.';
            $this->ssh->denied(null, $server, $u, $action, $msg);
            throw \App\Exceptions\ApiException::forbidden($msg);
        }
    }

    /** GET /servers/{id}/ssh/managers */
    public function managers(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $this->ssh->assertServerVisible($request->user(), $server);
        $rows = \App\Models\SshServerManager::where('server_id', $server->id)->with(['user:id,name,email', 'assigner:id,email'])->orderBy('created_at')->get();

        return $this->data($rows->map(fn ($m) => [
            'id' => $m->id, 'user' => $m->user ? ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email] : null,
            'role' => Membership::where('user_id', $m->user_id)->value('role'), 'assigned_by' => $m->assigner?->email,
            'created_at' => $m->created_at?->toIso8601ZuluString(),
        ])->values());
    }

    /** POST /servers/{id}/ssh/managers {user_id}: assign a Server Manager to this server. */
    public function addManager(Request $request, string $id)
    {
        $server = Server::findOrFail($id);
        $this->mustManagePolicy($request, $server, 'assign_manager');
        $userId = $request->validate(['user_id' => 'required|uuid'])['user_id'];
        $member = Membership::where('user_id', $userId)->where('status', 'active')->first();
        if (! $member) {
            throw \App\Exceptions\ApiException::validation(['user_id' => ['Choose an active member of this organisation.']]);
        }
        $grant = app(Rbac::class)->effectiveGrant($member->organization_id, $userId, $member->role, 'ssh.approve');
        if (($grant['constraint'] ?? null) !== 'assigned') {
            throw \App\Exceptions\ApiException::validation(['user_id' => ['Give this person the Server Manager role (or a role with SSH approval for assigned servers) first. An assignment never adds Linux privileges.']]);
        }
        $m = \App\Models\SshServerManager::firstOrCreate(['server_id' => $server->id, 'user_id' => $userId], ['assigned_by' => $request->user()->id]);
        app(\App\Services\AuditLogger::class)->log('ssh.manager_assigned', 'servers', $server->id, ['user_id' => $userId]);

        return $this->data(['id' => $m->id, 'user_id' => $userId, 'server_id' => $server->id], 201);
    }

    /** DELETE /servers/{id}/ssh/managers/{userId} */
    public function removeManager(Request $request, string $id, string $userId)
    {
        $server = Server::findOrFail($id);
        $this->mustManagePolicy($request, $server, 'remove_manager');
        $n = \App\Models\SshServerManager::where('server_id', $server->id)->where('user_id', $userId)->delete();
        if ($n) {
            app(\App\Services\AuditLogger::class)->log('ssh.manager_removed', 'servers', $server->id, ['user_id' => $userId]);
        }

        return $this->data(['removed' => $n]);
    }

    /** GET /ssh/servers: the servers in the viewer's SSH scope (a Server Manager: assigned ones only). */
    public function servers(Request $request)
    {
        $u = $request->user();
        $q = Server::query()->orderBy('name');
        if ($this->ssh->constraint($u, 'ssh.view') === 'assigned') {
            $q->whereIn('id', $this->ssh->assignedServerIds($u));
        }

        return $this->data($q->get(['id', 'name', 'environment', 'ssh_enforcement'])->map(fn ($s) => [
            'id' => $s->id, 'name' => $s->name, 'environment' => $s->environment, 'ssh_enforcement' => $s->ssh_enforcement,
        ])->values());
    }

    public function reject(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'required|string|min:3|max:2000'], ['notes.required' => 'Say why the request is rejected.'])['notes'];

        return $this->respond($request, $this->ssh->reject($this->ssh->findVisible($request->user(), $id), $request->user(), $notes));
    }

    public function extend(Request $request, string $id)
    {
        $data = $request->validate(['minutes' => 'required|integer', 'notes' => 'nullable|string|max:2000']);

        return $this->respond($request, $this->ssh->extend($this->ssh->findVisible($request->user(), $id), $request->user(), (int) $data['minutes'], $data['notes'] ?? null));
    }

    public function revoke(Request $request, string $id)
    {
        $reason = $request->validate(['reason' => 'required|string|min:3|max:2000'], ['reason.required' => 'Give a reason; it is kept in the activity log.'])['reason'];

        return $this->respond($request, $this->ssh->revoke($this->ssh->findVisible($request->user(), $id), $request->user(), $reason));
    }

    /** POST /ssh/access/revoke-all: emergency revocation of every open access. */
    public function revokeAll(Request $request)
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:2000', 'confirm' => 'required|in:REVOKE ALL']);

        return $this->data(['revoked' => $this->ssh->revokeAll($request->user(), $data['reason'])]);
    }

    private function respond(Request $request, SshAccessGrant $grant)
    {
        return $this->data($this->ssh->present($grant->load(['server', 'user', 'requester', 'decider', 'revoker', 'key']), $request->user()));
    }

    /** GET /ssh/activity and /servers/{id}/ssh/activity (?format=csv). */
    public function activity(Request $request, ?string $id = null)
    {
        $f = $request->validate([
            'server_id' => 'nullable|uuid', 'user_id' => 'nullable|uuid', 'grant_id' => 'nullable|uuid',
            'event' => 'nullable|string|max:40', 'from' => 'nullable|date', 'to' => 'nullable|date', 'search' => 'nullable|string|max:120',
            'format' => 'nullable|in:json,csv', 'source' => 'nullable|in:panel,agent',
        ]);
        $user = $request->user();
        if ($id) {
            $this->ssh->assertServerVisible($user, Server::findOrFail($id));
        }
        $serverId = $id ? Server::findOrFail($id)->id : ($f['server_id'] ?? null);
        $own = fn ($w) => $w->where('user_id', $user->id)->orWhere('requested_by', $user->id);
        $query = SshAccessEvent::query()->with('grant')
            ->when(! $this->ssh->can($user, 'ssh.view_all'), fn ($q) => $q->whereIn('ssh_access_grant_id', SshAccessGrant::query()->where($own)->select('id')))
            // A Server Manager: their own accesses' events, plus every event on their assigned servers.
            ->when($this->ssh->can($user, 'ssh.view_all') && $this->ssh->constraint($user, 'ssh.view_all') === 'assigned', fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('server_id', $this->ssh->assignedServerIds($user))
                ->orWhereIn('ssh_access_grant_id', SshAccessGrant::query()->where($own)->select('id'))))
            ->when($f['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($serverId, fn ($q) => $q->where('server_id', $serverId))
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['grant_id'] ?? null, fn ($q, $v) => $q->where('ssh_access_grant_id', $v))
            ->when($f['event'] ?? null, fn ($q, $v) => $q->where('event', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->when(trim((string) ($f['search'] ?? '')) !== '', function ($q) use ($f) {
                $term = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], trim($f['search']))).'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(actor) LIKE ?', [$term])->orWhereRaw('LOWER(COALESCE(notes, \'\')) LIKE ?', [$term])
                    ->orWhereIn('ssh_access_grant_id', SshAccessGrant::query()->whereRaw('LOWER(purpose) LIKE ?', [$term])->orWhereRaw('LOWER(COALESCE(ticket_ref, \'\')) LIKE ?', [$term])->select('id')));
            })
            ->orderByDesc('id');

        if (($f['format'] ?? null) === 'csv') {
            $rows = $query->limit(10000)->get();
            $names = Server::whereIn('id', $rows->pluck('server_id')->unique())->pluck('name', 'id');
            $people = User::whereIn('id', $rows->pluck('user_id')->unique())->pluck('email', 'id');

            return response()->streamDownload(function () use ($rows, $names, $people) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['time', 'event', 'source', 'actor', 'user', 'server', 'from', 'to', 'purpose', 'notes', 'ip', 'access_id']);
                foreach ($rows as $e) {
                    fputcsv($out, array_map([self::class, 'csvCell'], [$e->created_at?->toIso8601ZuluString(), $e->event, $e->source, $e->actor, $people[$e->user_id] ?? $e->user_id,
                        $names[$e->server_id] ?? $e->server_id, $e->from_status, $e->to_status, $e->grant?->purpose, $e->notes, $e->ip, $e->ssh_access_grant_id]));
                }
                fclose($out);
            }, 'ssh-activity.csv', ['Content-Type' => 'text/csv']);
        }

        $perPage = max(1, min(200, (int) $request->query('per_page', 50)));
        $page = $query->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'data' => collect($page->items())->map(fn ($e) => SshAccessService::presentEvent($e))->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** A cell that a spreadsheet would read as a formula is prefixed with a quote. */
    public static function csvCell(mixed $v): string
    {
        $v = (string) $v;

        return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }

    /** GET /ssh/overview: stat cards across every server, the latest requests and the servers with open access. */
    public function overview(Request $request)
    {
        $user = $request->user();
        $open = $this->ssh->scopeVisible(SshAccessGrant::query(), $user)->whereIn('status', ['active', 'approved'])->where(fn ($w) => $w->where('expires_at', '>', now())->orWhere('open_ended', true))
            ->selectRaw('server_id, COUNT(*) AS n')->groupBy('server_id')->pluck('n', 'server_id');
        $servers = Server::whereIn('id', $open->keys())->get(['id', 'name', 'environment', 'maintenance', 'last_heartbeat_at', 'docker_error', 'cpu_pct', 'ram_pct', 'disk_pct']);

        return $this->data([
            'stats' => $this->ssh->stats($user),
            'pending' => $this->ssh->scopeVisible(SshAccessGrant::query(), $user)->where('status', 'pending')->with(['server', 'user', 'requester', 'key'])
                ->latest()->limit(10)->get()->map(fn ($g) => $this->ssh->present($g, $user))->values(),
            'servers' => $servers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'environment' => $s->environment, 'status' => $s->status, 'open' => (int) $open[$s->id]])->values(),
            'enforcement' => \App\Services\SshEnforcementService::enabled()
                ? ['enabled' => true, 'message' => 'External SSH and SFTP accesses get their own account on a server once its agent confirms it. The in-app host terminal is not available yet.']
                : ['enabled' => false, 'message' => 'SSH enforcement is switched off: accesses are requested, approved, logged and expired here, but nothing is provisioned on any server and nobody can connect with them.'],
        ]);
    }

    /** GET /ssh/options: what the wizard offers and what the viewer may do. */
    public function options(Request $request)
    {
        $request->validate(['user_id' => 'nullable|uuid']);
        $user = $request->user();
        $can = fn ($p) => $this->ssh->can($user, $p, true);
        $people = [];
        if ($can('ssh.assign')) {
            $rbac = app(Rbac::class);
            $people = Membership::where('status', 'active')->accepted()->with('user:id,name,email')->get()
                ->filter(fn ($m) => $m->user && ($g = $rbac->effectiveGrant($m->organization_id, $m->user_id, $m->role, 'ssh.request')) && $g['constraint'] !== 'read')
                ->map(fn ($m) => ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'role' => $m->role,
                    'methods' => array_values(array_filter(array_keys(SshAccessService::METHODS), fn ($k) => $this->ssh->holderCan($m->user, "ssh.connect.{$k}")))])
                ->sortBy('name')->values()->all();
        }
        $keysFor = $request->query('user_id') && $request->query('user_id') !== $user->id && $can('ssh.assign') ? $request->query('user_id') : $user->id;

        return $this->data([
            'levels' => collect(SshAccessService::LEVELS)->map(fn ($v, $k) => ['id' => $k, 'label' => $v[0], 'description' => $v[1], 'privileged' => in_array($k, SshAccessService::PRIVILEGED, true),
                'profile' => SshAccessService::profileOf($k)])->values(),
            'profiles' => collect(SshAccessService::PROFILES)->map(fn ($v, $k) => ['id' => $k, 'label' => $v[0], 'description' => $v[1]])->values(),
            'durations' => SshAccessService::DURATIONS,
            'methods' => collect(SshAccessService::METHODS)->map(fn ($v, $k) => ['id' => $k, 'label' => $v, 'allowed' => $this->ssh->holderCan($user, "ssh.connect.{$k}")])->values(),
            'people' => $people,
            'keys' => UserSshKey::where('user_id', $keysFor)->orderBy('name')->get(['id', 'name', 'fingerprint'])->values(),
            'me' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'can' => [
                'request' => $can('ssh.request'), 'assign' => $can('ssh.assign'), 'approve' => $can('ssh.approve'), 'extend' => $can('ssh.extend'),
                'revoke' => $can('ssh.revoke'), 'policies' => $can('ssh.policies'), 'emergency' => $can('ssh.emergency'),
                'view_all' => $this->ssh->can($user, 'ssh.view_all'),
            ],
            'enforcement' => ['enabled' => \App\Services\SshEnforcementService::enabled(), 'ca_configured' => app(\App\Services\SshCertificateAuthorityService::class)->configured()],
        ]);
    }

    // ---------------------------------------------------------------- policies

    private function policyRules(bool $creating): array
    {
        $r = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$r}|string|max:120",
            'scope' => [$creating ? 'required' : 'prohibited', Rule::in(['environment', 'server_group', 'server'])],
            'scope_value' => $creating ? 'required|string|max:64' : 'prohibited',
            'access_levels' => "{$r}|array|min:1", 'access_levels.*' => Rule::in(array_keys(SshAccessService::LEVELS)),
            'connection_methods' => "{$r}|array|min:1", 'connection_methods.*' => Rule::in(array_keys(SshAccessService::METHODS)),
            'max_duration_minutes' => ['sometimes', 'integer', Rule::in(SshAccessService::DURATIONS)],
            'max_extensions' => 'sometimes|integer|min:0|max:10',
            'approval' => ['sometimes', Rule::in(SshAccessService::APPROVAL_MODES)],
            'require_mfa' => 'sometimes|boolean', 'allow_sudo' => 'sometimes|boolean', 'enabled' => 'sometimes|boolean',
            'allowed_cidrs' => 'nullable|array|max:50', 'allowed_cidrs.*' => 'string|max:64',
            'max_concurrent_sessions' => 'sometimes|integer|min:1|max:20',
            // Spec v2: what a Server Manager may decide on the servers this policy covers, and emergency root.
            'manager_max_profile' => ['sometimes', Rule::in(SshAccessService::MANAGER_LIMITS)],
            'manager_may_revoke' => 'sometimes|boolean', 'allow_emergency' => 'sometimes|boolean',
        ];
    }

    private function checkPolicy(array $data): void
    {
        foreach ($data['allowed_cidrs'] ?? [] as $i => $c) {
            [$ip, $bits] = array_pad(explode('/', $c, 2), 2, null);
            $max = str_contains((string) $ip, ':') ? 128 : 32;
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > $max)) || ! IpUtils::checkIp($ip, $c)) {
                throw \App\Exceptions\ApiException::validation(["allowed_cidrs.{$i}" => ["{$c} is not an IP address or CIDR range."]]);
            }
        }
        if (($data['scope'] ?? null) === 'environment' && ! in_array($data['scope_value'], ['production', 'staging', 'development'], true)) {
            throw \App\Exceptions\ApiException::validation(['scope_value' => ['Choose production, staging or development.']]);
        }
        if (($data['scope'] ?? null) === 'server' && ! Server::whereKey($data['scope_value'])->exists()) {
            throw \App\Exceptions\ApiException::validation(['scope_value' => ['No such server.']]);
        }
        if (($data['scope'] ?? null) === 'server_group' && ! \App\Models\ServerGroup::whereKey($data['scope_value'])->exists()) {
            throw \App\Exceptions\ApiException::validation(['scope_value' => ['No such server group.']]);
        }
    }

    /** Policy is global security configuration: never through an `assigned` (Server Manager) grant. */
    private function mustFullPolicy(Request $request): void
    {
        if ($this->ssh->constraint($request->user(), 'ssh.policies') === 'assigned') {
            $this->ssh->denied(null, null, $request->user(), 'policy', 'Server Managers cannot change SSH policy.');
            throw \App\Exceptions\ApiException::forbidden('Server Managers cannot change SSH policy.');
        }
    }

    public function policies(Request $request)
    {
        $this->ssh->defaultPolicy();

        return $this->data(SshAccessPolicy::orderByDesc('is_default')->orderBy('name')->get());
    }

    public function storePolicy(Request $request)
    {
        $this->mustFullPolicy($request);
        $data = $request->validate($this->policyRules(true));
        $this->checkPolicy($data);
        if (SshAccessPolicy::where('scope', $data['scope'])->where('scope_value', $data['scope_value'])->exists()) {
            throw \App\Exceptions\ApiException::conflict('A policy for this scope exists already; edit it instead.');
        }
        $policy = SshAccessPolicy::create(array_merge(SshAccessService::defaults(), $data, ['is_default' => false]));
        app(\App\Services\AuditLogger::class)->log('ssh.policy_created', 'ssh_policy', $policy->id, $data);

        return $this->data($policy, 201);
    }

    public function updatePolicy(Request $request, string $id)
    {
        $this->mustFullPolicy($request);
        $policy = SshAccessPolicy::findOrFail($id);
        $data = $request->validate($this->policyRules(false));
        $this->checkPolicy($data);
        if ($policy->is_default && array_key_exists('enabled', $data) && ! $data['enabled']) {
            // Disabling the default would refuse every server without its own policy; that is "revoke all", not a policy edit.
            throw \App\Exceptions\ApiException::validation(['enabled' => ['The default policy cannot be disabled. Narrow it instead, or use Revoke all.']]);
        }
        $before = $policy->only(array_keys($data));
        $policy->update($data);
        app(\App\Services\AuditLogger::class)->log('ssh.policy_updated', 'ssh_policy', $policy->id, ['before' => $before, 'after' => $data]);

        return $this->data($policy->fresh());
    }
}
