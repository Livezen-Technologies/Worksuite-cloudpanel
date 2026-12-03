<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\SshAccessPolicy;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\AuditLogger;
use App\Services\SshAccessService;
use App\Support\Tenant;
use Illuminate\Support\Str;
use Tests\TestCase;

/** SSH Access Management phase 1: permissions, lifecycle, expiry, policies and the activity log. */
class SshAccessTest extends TestCase
{
    private Organization $org;

    private array $u = [];   // role => [User, token]

    private Server $prod;

    private Server $dev;

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $org, $superToken] = $this->org('super_admin');
        $this->org = $org;
        $this->u['super'] = [$super, $superToken];
        foreach (['infra' => 'infra_admin', 'devops' => 'devops', 'staff' => 'support', 'staff2' => 'support', 'viewer' => 'viewer', 'dev' => 'developer'] as $k => $role) {
            $this->u[$k] = $this->member($org, $role);
        }
        $this->prod = $this->server($org, ['environment' => 'production']);
        $this->dev = $this->server($org, ['environment' => 'development']);
    }

    private function as(string $who): static
    {
        return $this->api($this->u[$who][1]);
    }

    private function id(string $who): string
    {
        return $this->u[$who][0]->id;
    }

    private function body(array $over = []): array
    {
        return array_merge(['access_level' => 'standard', 'connection_methods' => ['web'], 'duration_minutes' => 60,
            'purpose' => 'Investigate disk pressure on the node (TCK-42)'], $over);
    }

    private function create(string $who, Server $server, array $over = [])
    {
        return $this->as($who)->postJson("/api/v1/servers/{$server->id}/ssh/access", $this->body($over));
    }

    private function key(string $who): string
    {
        return UserSshKey::create(['user_id' => $this->id($who), 'name' => 'laptop', 'public_key' => 'ssh-ed25519 AAAA'.Str::random(40),
            'fingerprint' => 'SHA256:'.Str::random(43)])->id;
    }

    // ------------------------------------------------------------ permissions

    public function test_permissions_follow_the_spec_matrix(): void
    {
        $rbac = app(\App\Support\Rbac::class);
        foreach (['infra_admin', 'devops'] as $role) {
            foreach (['ssh.view', 'ssh.view_all', 'ssh.request', 'ssh.assign', 'ssh.approve', 'ssh.extend', 'ssh.revoke', 'ssh.policies'] as $p) {
                $this->assertNotNull($rbac->grant($role, $p), "{$role} {$p}");
            }
            $this->assertNull($rbac->grant($role, 'ssh.emergency'));
        }
        foreach (['ssh.view', 'ssh.request', 'ssh.connect.web', 'ssh.connect.ssh', 'ssh.connect.sftp'] as $p) {
            $this->assertNotNull($rbac->grant('support', $p));
        }
        foreach (['ssh.view_all', 'ssh.assign', 'ssh.approve', 'ssh.extend', 'ssh.revoke', 'ssh.policies', 'ssh.emergency'] as $p) {
            $this->assertNull($rbac->grant('support', $p), "support must not hold {$p}");
        }
        $this->assertSame('all', $rbac->grant('super_admin', 'ssh.emergency')['constraint']);
        $this->assertSame('read', $rbac->grant('viewer', 'ssh.view_all')['constraint']);
        $this->assertNull($rbac->grant('developer', 'ssh.view'));
        $this->assertNull($rbac->grant('owner', 'ssh.request'));
    }

    public function test_roles_without_ssh_permissions_are_refused_everywhere(): void
    {
        $this->as('dev')->getJson('/api/v1/ssh/overview')->assertForbidden();
        $this->as('dev')->getJson("/api/v1/servers/{$this->prod->id}/ssh/access")->assertForbidden();
        $this->create('dev', $this->prod)->assertForbidden();
        $this->as('viewer')->getJson('/api/v1/ssh/access')->assertOk();
        $this->create('viewer', $this->prod)->assertForbidden();
        $this->as('viewer')->postJson('/api/v1/ssh/policies', ['name' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------ lifecycle

    public function test_staff_request_is_pending_until_a_second_person_approves(): void
    {
        $g = $this->create('staff', $this->prod)->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.enforcement', 'not_enforced')
            ->assertJsonPath('data.can.approve', false)->assertJsonPath('data.can.revoke', true)->json('data');
        $this->assertNull($g['expires_at']);

        $this->as('staff')->postJson("/api/v1/ssh/access/{$g['id']}/approve")->assertForbidden();
        $this->as('staff2')->postJson("/api/v1/ssh/access/{$g['id']}/approve")->assertForbidden();
        $this->as('staff2')->getJson("/api/v1/ssh/access/{$g['id']}")->assertNotFound(); // cannot even see it

        $this->as('infra')->getJson("/api/v1/ssh/access/{$g['id']}")->assertOk()->assertJsonPath('data.can.approve', true);
        $a = $this->as('infra')->postJson("/api/v1/ssh/access/{$g['id']}/approve", ['notes' => 'ok for TCK-42'])->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.decided_by.id', $this->id('infra'))
            ->assertJsonPath('data.decision_notes', 'ok for TCK-42')->json('data');
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, strtotime($a['expires_at']), 5);
        $this->as('devops')->postJson("/api/v1/ssh/access/{$g['id']}/approve")->assertStatus(409);

        $events = SshAccessEvent::where('ssh_access_grant_id', $g['id'])->orderBy('id')->pluck('event')->all();
        $this->assertSame(['created', 'approved', 'activated'], $events);
        $audit = \App\Models\AuditLog::where('resource_type', 'ssh_access')->where('resource_id', $g['id'])->pluck('action')->all();
        $this->assertSame(['ssh.created', 'ssh.approved', 'ssh.activated'], $audit);
        $this->assertTrue(app(AuditLogger::class)->verify($this->org->id)['valid']);
    }

    public function test_an_approver_may_not_approve_their_own_request_or_give_themselves_privileged_access(): void
    {
        // Development, standard: an approver's own access is approved at once (D10).
        $this->create('super', $this->dev)->assertCreated()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.decided_by.id', $this->id('super'));
        // Production, or administrator level anywhere: a second person for an approver who is not exempt (infra).
        $p = $this->create('infra', $this->prod)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $s = $this->create('infra', $this->dev, ['access_level' => 'admin'])->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$p}/approve")->assertForbidden();
        $this->as('devops')->postJson("/api/v1/ssh/access/{$s}/approve")->assertOk()->assertJsonPath('data.status', 'active');
        // A super admin is exempt from SSH approval by default (Approval Center › Approval types, D8): active at once.
        $this->create('super', $this->prod, ['access_level' => 'admin'])->assertCreated()->assertJsonPath('data.status', 'active');
        // Remove the exemption and the super admin needs a second person again.
        \App\Models\ApprovalType::where('key', 'ssh.temporary_access')->update(['exempt_roles' => []]);
        $q = $this->create('super', $this->prod)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->as('super')->postJson("/api/v1/ssh/access/{$q}/approve")->assertForbidden();
    }

    public function test_assigning_to_someone_else_needs_ssh_assign_and_the_requester_cannot_approve(): void
    {
        $this->create('staff', $this->dev, ['user_id' => $this->id('staff2')])->assertForbidden();

        // An approver assigning non-privileged development access: approved at once.
        $this->create('infra', $this->dev, ['user_id' => $this->id('staff')])->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.user.id', $this->id('staff'))->assertJsonPath('data.requested_by.id', $this->id('infra'));

        // Production: pending, and the requester cannot approve what they asked for.
        $id = $this->create('infra', $this->prod, ['user_id' => $this->id('staff')])->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/approve")->assertForbidden();
        $this->as('devops')->postJson("/api/v1/ssh/access/{$id}/approve")->assertOk();

        // A person whose role cannot hold SSH access is not a valid grantee.
        $this->create('infra', $this->dev, ['user_id' => $this->id('dev')])->assertStatus(422)->assertJsonValidationErrors('user_id', 'error.fields');
        $this->create('infra', $this->dev, ['user_id' => $this->id('viewer')])->assertStatus(422);
    }

    public function test_reject_needs_notes_and_final_states_refuse_every_transition(): void
    {
        $id = $this->create('staff', $this->prod)->json('data.id');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/reject")->assertStatus(422);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/reject", ['notes' => 'use the read-only level'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.can.revoke', false);
        $this->as('devops')->postJson("/api/v1/ssh/access/{$id}/approve")->assertStatus(409);
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/revoke", ['reason' => 'x again'])->assertStatus(409);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 30])->assertStatus(409);
    }

    public function test_extend_rules(): void
    {
        $id = $this->create('infra', $this->dev, ['user_id' => $this->id('staff'), 'duration_minutes' => 480])->json('data.id');
        $old = SshAccessGrant::find($id)->expires_at;

        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 30])->assertForbidden()
            ->assertJsonPath('error.message', 'Your role does not allow extending SSH access. Ask an approver to extend it.');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 45])->assertStatus(422);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 240])->assertOk()->assertJsonPath('data.extensions', 1);
        $this->assertTrue(SshAccessGrant::find($id)->expires_at->eq($old->copy()->addMinutes(240)));
        $e = SshAccessEvent::where('ssh_access_grant_id', $id)->where('event', 'extended')->first();
        $this->assertSame($old->toIso8601ZuluString(), $e->meta['old_expires_at']);

        // Total from activation may not pass the policy maximum (24 h): 480 + 240 + 1440 > 1440.
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 1440])->assertStatus(409);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 60])->assertOk()->assertJsonPath('data.extensions', 2);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/extend", ['minutes' => 15])->assertStatus(409); // max 2 extensions

        // Pending cannot be extended; the grantee of an approval-required access cannot extend it themselves.
        $p = $this->create('staff', $this->prod)->json('data.id');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$p}/extend", ['minutes' => 30])->assertStatus(409);
        $own = $this->create('infra', $this->prod)->json('data.id');
        $this->as('devops')->postJson("/api/v1/ssh/access/{$own}/approve")->assertOk();
        $this->as('infra')->postJson("/api/v1/ssh/access/{$own}/extend", ['minutes' => 30])->assertForbidden();
        $this->as('devops')->postJson("/api/v1/ssh/access/{$own}/extend", ['minutes' => 30])->assertOk();
    }

    public function test_revoke_own_or_with_permission(): void
    {
        $mine = $this->create('staff', $this->prod)->json('data.id');
        $this->as('staff')->postJson("/api/v1/ssh/access/{$mine}/revoke")->assertStatus(422);
        $this->as('staff')->postJson("/api/v1/ssh/access/{$mine}/revoke", ['reason' => 'no longer needed'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertSame('withdrawn', SshAccessEvent::where('ssh_access_grant_id', $mine)->orderByDesc('id')->value('event'));

        $other = $this->create('infra', $this->dev, ['user_id' => $this->id('staff2')])->json('data.id');
        $this->as('staff')->postJson("/api/v1/ssh/access/{$other}/revoke", ['reason' => 'mischief'])->assertNotFound();
        $this->as('viewer')->postJson("/api/v1/ssh/access/{$other}/revoke", ['reason' => 'audit'])->assertForbidden();
        $this->as('devops')->postJson("/api/v1/ssh/access/{$other}/revoke", ['reason' => 'task finished'])->assertOk()
            ->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.revoked_by.id', $this->id('devops'))->assertJsonPath('data.revoke_reason', 'task finished');
    }

    public function test_emergency_revoke_all_is_super_admin_only_and_needs_confirmation(): void
    {
        $this->create('staff', $this->prod);
        $this->create('infra', $this->dev, ['user_id' => $this->id('staff')]);
        $this->create('super', $this->dev);
        $closed = $this->create('staff2', $this->prod)->json('data.id');
        $this->as('staff2')->postJson("/api/v1/ssh/access/{$closed}/revoke", ['reason' => 'done already']);

        $this->as('infra')->postJson('/api/v1/ssh/access/revoke-all', ['reason' => 'incident', 'confirm' => 'REVOKE ALL'])->assertForbidden();
        $this->as('super')->postJson('/api/v1/ssh/access/revoke-all', ['reason' => 'incident'])->assertStatus(422);
        $this->as('super')->postJson('/api/v1/ssh/access/revoke-all', ['reason' => 'incident', 'confirm' => 'REVOKE ALL'])->assertOk()->assertJsonPath('data.revoked', 3);
        $this->assertSame(0, SshAccessGrant::allTenants()->whereIn('status', SshAccessGrant::OPEN)->count());
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'ssh.emergency_revoke')->count());
    }

    // ------------------------------------------------------------ expiry

    public function test_expiry_job_and_read_time_truth(): void
    {
        $id = $this->create('infra', $this->dev, ['user_id' => $this->id('staff'), 'duration_minutes' => 15])->json('data.id');
        $this->travel(16)->minutes();

        // Before the job runs, the access already reads as expired and refuses actions.
        $this->as('staff')->getJson("/api/v1/ssh/access/{$id}")->assertJsonPath('data.status', 'expired')->assertJsonPath('data.can.revoke', false);
        $this->as('staff')->getJson("/api/v1/servers/{$this->dev->id}/ssh/access")->assertJsonPath('stats.active', 0)->assertJsonPath('stats.expired', 1);
        $this->assertSame('active', SshAccessGrant::find($id)->status);

        $this->artisan('ssh:expire')->expectsOutputToContain('0 activated, 1 expired')->assertSuccessful();
        $this->assertSame('expired', SshAccessGrant::find($id)->status);
        $this->artisan('ssh:expire')->expectsOutputToContain('0 activated, 0 expired');
        $this->assertSame(1, SshAccessEvent::where('ssh_access_grant_id', $id)->where('event', 'expired')->count());
    }

    public function test_scheduled_start_and_undecided_requests(): void
    {
        $start = now()->addHours(2)->startOfMinute();
        $sched = $this->create('infra', $this->dev, ['user_id' => $this->id('staff'), 'starts_at' => $start->toIso8601String()])
            ->assertJsonPath('data.status', 'approved')->json('data');
        $this->assertSame($start->copy()->addHour()->toIso8601ZuluString(), $sched['expires_at']);
        $stale = $this->create('staff', $this->prod)->json('data.id');

        $this->travel(2)->hours();
        $this->travel(1)->minutes();
        $this->artisan('ssh:expire')->expectsOutputToContain('1 activated, 0 expired');
        $this->assertSame('active', SshAccessGrant::find($sched['id'])->status);

        $this->travel(23)->hours();
        $this->artisan('ssh:expire')->expectsOutputToContain('0 activated, 2 expired');
        $this->assertSame('expired', SshAccessGrant::find($stale)->status);
        $this->as('infra')->postJson("/api/v1/ssh/access/{$stale}/approve")->assertStatus(409);
    }

    public function test_a_request_whose_window_passed_cannot_be_approved(): void
    {
        $id = $this->create('staff', $this->prod, ['duration_minutes' => 15, 'starts_at' => now()->addMinutes(5)->toIso8601String()])->json('data.id');
        $this->travel(25)->minutes();
        $this->as('infra')->postJson("/api/v1/ssh/access/{$id}/approve")->assertStatus(409);
    }

    // ------------------------------------------------------------ validation and policy (fail closed)

    public function test_validation(): void
    {
        $this->create('staff', $this->prod, ['purpose' => ''])->assertStatus(422)->assertJsonValidationErrors('purpose', 'error.fields');
        $this->create('staff', $this->prod, ['purpose' => 'fix'])->assertStatus(422)->assertJsonValidationErrors('purpose', 'error.fields');
        $this->create('staff', $this->prod, ['duration_minutes' => 90])->assertStatus(422)->assertJsonValidationErrors('duration_minutes', 'error.fields');
        $this->create('staff', $this->prod, ['access_level' => 'root'])->assertStatus(422);
        $this->create('staff', $this->prod, ['connection_methods' => ['telnet']])->assertStatus(422);
        $this->create('staff', $this->prod, ['starts_at' => now()->addDays(9)->toIso8601String()])->assertStatus(422)->assertJsonValidationErrors('starts_at', 'error.fields');
        // External SSH needs a registered key, and only the grantee's own.
        $this->create('staff', $this->prod, ['connection_methods' => ['web', 'ssh']])->assertStatus(422)->assertJsonValidationErrors('user_ssh_key_id', 'error.fields');
        $this->create('staff', $this->prod, ['connection_methods' => ['ssh'], 'user_ssh_key_id' => $this->key('staff2')])->assertStatus(422);
        $this->create('staff', $this->prod, ['connection_methods' => ['ssh', 'sftp'], 'user_ssh_key_id' => $this->key('staff')])->assertCreated()
            ->assertJsonPath('data.key.name', 'laptop')->assertJsonPath('data.connection_methods', ['ssh', 'sftp']);
        $this->assertSame(0, SshAccessGrant::where('purpose', 'fix')->count());
    }

    public function test_policies_narrow_and_a_disabled_policy_refuses(): void
    {
        $this->as('staff')->getJson('/api/v1/ssh/policies')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_default', true);
        $this->as('staff')->postJson('/api/v1/ssh/policies', ['name' => 'x', 'scope' => 'server', 'scope_value' => $this->prod->id, 'access_levels' => ['monitoring'], 'connection_methods' => ['web']])->assertForbidden();

        $pid = $this->as('infra')->postJson('/api/v1/ssh/policies', ['name' => 'Prod monitoring only', 'scope' => 'server', 'scope_value' => $this->prod->id,
            'access_levels' => ['monitoring'], 'connection_methods' => ['web'], 'max_duration_minutes' => 60, 'allowed_cidrs' => ['203.0.113.0/24']])
            ->assertCreated()->json('data.id');
        $this->as('infra')->postJson('/api/v1/ssh/policies', ['name' => 'dup', 'scope' => 'server', 'scope_value' => $this->prod->id, 'access_levels' => ['monitoring'], 'connection_methods' => ['web']])->assertStatus(409);
        $this->as('infra')->postJson('/api/v1/ssh/policies', ['name' => 'bad', 'scope' => 'environment', 'scope_value' => 'qa', 'access_levels' => ['monitoring'], 'connection_methods' => ['web']])->assertStatus(422);
        $this->as('infra')->postJson('/api/v1/ssh/policies', ['name' => 'bad', 'scope' => 'environment', 'scope_value' => 'staging', 'access_levels' => ['monitoring'], 'connection_methods' => ['web'], 'allowed_cidrs' => ['10.0.0.0/99']])->assertStatus(422);

        $this->create('staff', $this->prod)->assertStatus(422)->assertJsonValidationErrors('access_level', 'error.fields');
        $this->create('staff', $this->prod, ['access_level' => 'monitoring', 'duration_minutes' => 120])->assertStatus(422)->assertJsonValidationErrors('duration_minutes', 'error.fields');
        $ok = $this->create('staff', $this->prod, ['access_level' => 'monitoring'])->assertCreated()->assertJsonPath('data.policy.name', 'Prod monitoring only')->json('data.id');
        $this->as('infra')->getJson("/api/v1/servers/{$this->prod->id}/ssh/access")->assertJsonPath('policy.name', 'Prod monitoring only');

        // The snapshot keeps the access on the rules it was granted under.
        $this->as('infra')->patchJson("/api/v1/ssh/policies/{$pid}", ['enabled' => false])->assertOk();
        $this->create('staff', $this->prod, ['access_level' => 'monitoring'])->assertStatus(409)->assertJsonPath('error.code', 'policy_refused');
        $this->assertSame('Prod monitoring only', SshAccessGrant::find($ok)->policy_snapshot['name']);
        $this->as('infra')->getJson("/api/v1/servers/{$this->prod->id}/ssh/access")->assertOk()->assertJsonPath('policy', null);

        $default = SshAccessPolicy::where('is_default', true)->value('id');
        $this->as('super')->patchJson("/api/v1/ssh/policies/{$default}", ['enabled' => false])->assertStatus(422);
        $this->as('super')->patchJson("/api/v1/ssh/policies/{$default}", ['allow_sudo' => false])->assertOk();
        $this->create('super', $this->dev, ['access_level' => 'admin'])->assertStatus(422);
        $this->assertGreaterThanOrEqual(3, \App\Models\AuditLog::where('action', 'like', 'ssh.policy_%')->count());
    }

    public function test_authorize_connection_fails_closed(): void
    {
        $svc = app(SshAccessService::class);
        $id = $this->create('infra', $this->dev, ['user_id' => $this->id('staff')])->json('data.id');
        app(Tenant::class)->set($this->org->id);
        $g = SshAccessGrant::find($id);
        $staff = $this->u['staff'][0];
        $this->assertTrue($svc->authorizeConnection($g, $staff, 'web', '198.51.100.7'));
        $this->assertFalse($svc->authorizeConnection($g, $staff, 'ssh'));
        $this->assertFalse($svc->authorizeConnection($g, $this->u['staff2'][0], 'web'));

        $g->update(['policy_snapshot' => array_merge($g->policy_snapshot, ['allowed_cidrs' => ['203.0.113.0/24']])]);
        $this->assertFalse($svc->authorizeConnection($g->fresh(), $staff, 'web', '198.51.100.7'));
        $this->assertFalse($svc->authorizeConnection($g->fresh(), $staff, 'web', null));
        $this->assertTrue($svc->authorizeConnection($g->fresh(), $staff, 'web', '203.0.113.9'));

        $g->update(['policy_snapshot' => ['broken' => true]]);
        $this->assertFalse($svc->authorizeConnection($g->fresh(), $staff, 'web', '203.0.113.9'));

        $this->dev->update(['maintenance' => true]);
        $this->travel(2)->hours();
        $this->assertFalse($svc->authorizeConnection($g->fresh(), $staff, 'web'));
        $pending = SshAccessGrant::create(['server_id' => $this->dev->id, 'user_id' => $staff->id, 'policy_snapshot' => [], 'access_level' => 'standard',
            'connection_methods' => ['web'], 'purpose' => 'x', 'duration_minutes' => 15, 'status' => 'pending']);
        $this->assertFalse($svc->authorizeConnection($pending, $staff, 'web'));
    }

    // ------------------------------------------------------------ visibility, tenancy, logs

    public function test_visibility_lists_and_stat_cards(): void
    {
        $this->create('staff', $this->prod);
        $this->create('infra', $this->dev, ['user_id' => $this->id('staff2')]);
        $this->create('super', $this->dev);

        $this->as('staff')->getJson('/api/v1/ssh/access')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('stats.pending', 1)->assertJsonPath('stats.active', 0);
        $this->as('infra')->getJson('/api/v1/ssh/access')->assertJsonCount(3, 'data')->assertJsonPath('stats.active', 2)->assertJsonPath('stats.pending', 1)->assertJsonPath('stats.live_sessions', null); // spec v2: sessions are not tracked
        $this->as('viewer')->getJson('/api/v1/ssh/access?status=active')->assertJsonCount(2, 'data');
        $this->as('infra')->getJson('/api/v1/ssh/access?status=pending')->assertJsonCount(1, 'data');
        $this->as('infra')->getJson("/api/v1/servers/{$this->dev->id}/ssh/access")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('server.environment', 'development')->assertJsonPath('policy.name', 'Default policy');
        $this->as('infra')->getJson('/api/v1/ssh/access?search=TCK-42')->assertJsonCount(3, 'data');
        $o = $this->as('infra')->getJson('/api/v1/ssh/overview')->assertOk()->assertJsonPath('data.enforcement.enabled', false)->json('data');
        $this->assertCount(1, $o['pending']);
        $this->assertSame([$this->dev->id], array_column($o['servers'], 'id'));
        $opts = $this->as('infra')->getJson('/api/v1/ssh/options')->assertOk()->assertJsonPath('data.can.assign', true)->assertJsonPath('data.can.emergency', false)->json('data');
        $this->assertEqualsCanonicalizing(['super', 'infra', 'devops', 'staff', 'staff2'], array_map(fn ($p) => array_search($p['id'], array_map(fn ($x) => $x[0]->id, $this->u)), $opts['people']));
        $this->as('staff')->getJson('/api/v1/ssh/options')->assertJsonPath('data.can.assign', false)->assertJsonPath('data.people', []);
    }

    public function test_other_organisations_see_nothing(): void
    {
        $id = $this->create('staff', $this->prod)->json('data.id');
        [, , $outsider] = $this->org('super_admin');
        $this->api($outsider)->getJson("/api/v1/ssh/access/{$id}")->assertNotFound();
        $this->api($outsider)->postJson("/api/v1/ssh/access/{$id}/approve")->assertNotFound();
        $this->api($outsider)->getJson('/api/v1/ssh/access')->assertJsonCount(0, 'data');
        $this->api($outsider)->postJson("/api/v1/servers/{$this->prod->id}/ssh/access", $this->body())->assertNotFound();
        $this->api($outsider)->postJson('/api/v1/ssh/access/revoke-all', ['reason' => 'x x', 'confirm' => 'REVOKE ALL'])->assertJsonPath('data.revoked', 0);
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($id)->status);
    }

    public function test_activity_log_filters_csv_and_is_append_only(): void
    {
        $mine = $this->create('staff', $this->prod)->json('data.id');
        $this->as('infra')->postJson("/api/v1/ssh/access/{$mine}/approve");
        $this->create('infra', $this->dev, ['user_id' => $this->id('staff2'), 'purpose' => '=HYPERLINK("x") patch openssl']);

        $this->as('staff')->getJson('/api/v1/ssh/activity')->assertOk()->assertJsonCount(3, 'data');
        $all = $this->as('infra')->getJson('/api/v1/ssh/activity')->assertJsonCount(6, 'data')->json('data');
        $this->assertSame('activated', $all[0]['event']);
        $this->as('infra')->getJson("/api/v1/servers/{$this->prod->id}/ssh/activity")->assertJsonCount(3, 'data');
        $this->as('infra')->getJson('/api/v1/ssh/activity?event=approved')->assertJsonCount(1, 'data');
        $this->as('infra')->getJson('/api/v1/ssh/activity?search=openssl')->assertJsonCount(3, 'data');
        $this->as('infra')->getJson("/api/v1/ssh/activity?user_id={$this->id('staff')}")->assertJsonCount(3, 'data');

        $csv = $this->as('infra')->get('/api/v1/ssh/activity?format=csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith('time,event,source,actor,user,server', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);

        app(Tenant::class)->set($this->org->id);
        $e = SshAccessEvent::first();
        $this->expectException(\LogicException::class);
        $e->update(['notes' => 'rewritten']);
    }

    public function test_events_cannot_be_deleted(): void
    {
        $this->create('staff', $this->prod);
        app(Tenant::class)->set($this->org->id);
        $this->expectException(\LogicException::class);
        SshAccessEvent::first()->delete();
    }

    public function test_unknown_and_malformed_ids(): void
    {
        $this->as('infra')->getJson('/api/v1/ssh/access/'.Str::uuid())->assertNotFound();
        $this->as('infra')->getJson('/api/v1/ssh/access/not-a-uuid')->assertNotFound();
        $this->as('infra')->getJson('/api/v1/ssh/access?server_id=nope')->assertStatus(422);
        $this->as('infra')->postJson('/api/v1/servers/'.Str::uuid().'/ssh/access', $this->body())->assertNotFound();
    }
}
