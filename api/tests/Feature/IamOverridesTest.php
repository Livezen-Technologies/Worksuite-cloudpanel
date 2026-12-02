<?php

namespace Tests\Feature;

use App\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** docs/iam/PLAN.md phase 2: per-person Inherit / Allow / Deny overrides, the evaluation order and Effective Permissions. */
class IamOverridesTest extends TestCase
{
    private function setOverride(string $token, string $userId, string $permission, array $body)
    {
        return $this->api($token)->putJson("/api/v1/users/{$userId}/overrides/{$permission}", $body + ['reason' => 'Ticket OPS-42']);
    }

    private function overrideRow(string $orgId, string $userId, string $permission, string $effect, array $extra = []): void
    {
        DB::table('user_permission_overrides')->insert($extra + ['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $userId,
            'permission' => $permission, 'effect' => $effect, 'constraint' => $effect === 'allow' ? 'all' : null, 'requires_approval' => false,
            'reason' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Support\Rbac::class)->flush(); // written behind the API's back: drop this request's memo
    }

    public function test_an_allow_override_grants_and_a_deny_override_removes_and_both_are_enforced_by_the_api(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$support, $supportToken] = $this->member($org, 'support');

        // Support has audit.view from the role, but not users.manage.
        $this->api($supportToken)->getJson('/api/v1/users')->assertForbidden();
        $this->api($supportToken)->getJson('/api/v1/audit-logs')->assertOk();

        $this->setOverride($super, $support->id, 'users.manage', ['effect' => 'allow', 'constraint' => 'all'])->assertOk();
        $this->setOverride($super, $support->id, 'audit.view', ['effect' => 'deny'])->assertOk();

        $this->api($supportToken)->getJson('/api/v1/users')->assertOk();
        $this->api($supportToken)->getJson('/api/v1/audit-logs')->assertForbidden();
        $perms = $this->api($supportToken)->getJson('/api/v1/me')->assertOk()->json('data.permissions');
        $this->assertContains('users.manage', $perms);
        $this->assertNotContains('audit.view', $perms);

        // Inherit removes the override: back to the role.
        $this->setOverride($super, $support->id, 'audit.view', ['effect' => 'inherit'])->assertOk();
        $this->api($supportToken)->getJson('/api/v1/audit-logs')->assertOk();
        $this->assertSame(0, DB::table('user_permission_overrides')->where('user_id', $support->id)->where('permission', 'audit.view')->count());

        $actions = DB::table('audit_logs')->where('action', 'users.permission_override')->where('resource_id', $support->id)->pluck('meta');
        $this->assertCount(3, $actions);
    }

    public function test_the_effective_permissions_view_explains_each_result(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$support] = $this->member($org, 'support');
        $this->setOverride($super, $support->id, 'users.manage', ['effect' => 'allow', 'constraint' => 'read'])->assertOk();
        $this->setOverride($super, $support->id, 'logs.view', ['effect' => 'deny'])->assertOk();

        $data = $this->api($super)->getJson("/api/v1/users/{$support->id}/effective-permissions")->assertOk()->json('data');
        $rows = collect($data['permissions'])->keyBy('name');
        $this->assertSame('allow', $rows['users.manage']['source']);
        $this->assertSame('read', $rows['users.manage']['effective']['constraint']);
        $this->assertNull($rows['users.manage']['role_grant']);
        $this->assertSame('deny', $rows['logs.view']['source']);
        $this->assertNull($rows['logs.view']['effective']);
        $this->assertSame('all', $rows['logs.view']['role_grant']['constraint']);
        $this->assertSame('role', $rows['audit.view']['source']);
        $this->assertSame('not_granted', $rows['billing.manage']['source']);
        $this->assertTrue($rows['ssh.super_access']['role_only']);
        $this->assertSame(1, $data['summary']['allowed']);
        $this->assertSame(1, $data['summary']['denied']);
        $this->assertTrue($data['can_override']);
        $this->assertSame('platform restriction', $data['order'][0]);

        // The user details page lists effective permissions with their source.
        $details = collect($this->api($super)->getJson("/api/v1/users/{$support->id}")->assertOk()->json('data.permissions'))->keyBy('name');
        $this->assertSame('allow', $details['users.manage']['source']);
        $this->assertFalse($details->has('logs.view'));
    }

    public function test_an_expired_override_no_longer_counts(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$support, $token] = $this->member($org, 'support');
        $this->overrideRow($org->id, $support->id, 'users.manage', 'allow', ['expires_at' => now()->subMinute()]);
        $this->overrideRow($org->id, $support->id, 'audit.view', 'deny', ['expires_at' => now()->subMinute()]);
        $this->api($token)->getJson('/api/v1/users')->assertForbidden();
        $this->api($token)->getJson('/api/v1/audit-logs')->assertOk();

        // A future expiry is accepted and counts until then; a past one is refused.
        $this->setOverride($super, $support->id, 'users.manage', ['effect' => 'allow', 'constraint' => 'all', 'expires_at' => now()->subHour()->toIso8601String()])->assertStatus(422);
        $this->setOverride($super, $support->id, 'users.manage', ['effect' => 'allow', 'constraint' => 'all', 'expires_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->api($token)->getJson('/api/v1/users')->assertOk();
    }

    public function test_nobody_allows_more_than_they_hold(): void
    {
        [, $org, $super] = $this->org('super_admin');
        $this->api($super)->postJson('/api/v1/roles', ['label' => 'People admin', 'scope' => 'platform', 'permissions' => [
            ['name' => 'users.manage', 'constraint' => 'all'], ['name' => 'logs.view', 'constraint' => 'read'],
            ['name' => 'terminal', 'constraint' => 'all', 'requires_approval' => true],
        ]])->assertCreated();
        [$me, $admin] = $this->member($org, 'custom_people_admin');
        [$viewer] = $this->member($org, 'viewer');
        $this->api($super)->postJson('/api/v1/roles', ['label' => 'Empty', 'scope' => 'platform', 'permissions' => []])->assertCreated();
        [$nobody] = $this->member($org, 'custom_empty');

        // Not held at all, a wider reach than theirs, and a terminal without the approval theirs needs.
        $this->setOverride($admin, $nobody->id, 'servers.manage', ['effect' => 'allow', 'constraint' => 'all'])->assertForbidden();
        $this->setOverride($admin, $nobody->id, 'logs.view', ['effect' => 'allow', 'constraint' => 'all'])->assertForbidden();
        $this->setOverride($admin, $nobody->id, 'terminal', ['effect' => 'allow', 'constraint' => 'all', 'requires_approval' => false])->assertForbidden();
        $this->setOverride($admin, $nobody->id, 'terminal', ['effect' => 'allow', 'constraint' => 'all', 'requires_approval' => true])->assertOk();
        $this->setOverride($admin, $nobody->id, 'logs.view', ['effect' => 'allow', 'constraint' => 'read'])->assertOk();

        // The viewer reads servers, which the people admin doesn't: they outrank the admin, who can't touch them.
        $this->setOverride($admin, $viewer->id, 'logs.view', ['effect' => 'deny'])->assertForbidden();

        // Never yourself.
        $this->setOverride($admin, $me->id, 'logs.view', ['effect' => 'deny'])->assertStatus(409);

        // Someone with an Allow beyond the actor's access now outranks them too.
        $this->setOverride($super, $nobody->id, 'servers.manage', ['effect' => 'allow', 'constraint' => 'all'])->assertOk();
        $this->setOverride($admin, $nobody->id, 'logs.view', ['effect' => 'inherit'])->assertForbidden();
        $this->api($admin)->postJson("/api/v1/users/{$nobody->id}/status", ['status' => 'suspended'])->assertForbidden();

        // An actor's own Deny lowers what they may hand out.
        $this->setOverride($super, $me->id, 'terminal', ['effect' => 'deny'])->assertOk();
        [$other] = $this->member($org, 'custom_empty');
        $this->setOverride($admin, $other->id, 'terminal', ['effect' => 'allow', 'constraint' => 'all', 'requires_approval' => true])->assertForbidden();
        $this->api($admin)->postJson('/api/v1/roles', ['label' => 'T', 'scope' => 'platform', 'permissions' => [['name' => 'terminal', 'constraint' => 'all', 'requires_approval' => true]]])
            ->assertStatus(422); // a role they define can't hold the terminal either
    }

    public function test_platform_restrictions_and_the_customer_entitlement_boundary(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$devops] = $this->member($org, 'devops');
        // ssh.super_access comes from the Super Admin role only, even when a Super Admin asks.
        $this->setOverride($super, $devops->id, 'ssh.super_access', ['effect' => 'allow', 'constraint' => 'all'])->assertStatus(422);
        $this->setOverride($super, $devops->id, 'enterprise.deploy', ['effect' => 'allow', 'constraint' => 'all'])->assertStatus(422);
        // A Deny of a role-only permission is fine.
        $this->setOverride($super, $devops->id, 'ssh.super_access', ['effect' => 'deny'])->assertOk();

        // A row written behind the API's back is still ignored on read.
        $this->overrideRow($org->id, $devops->id, 'enterprise.deploy', 'allow');
        $this->assertNull($devops->fresh()->grant('enterprise.deploy'));

        // A customer owner can't give a member a staff-only permission (SSH, customers, settings of the platform).
        [, $cOrg, $owner] = $this->org();
        [$dev] = $this->member($cOrg, 'developer');
        $this->setOverride($owner, $dev->id, 'ssh.view', ['effect' => 'allow', 'constraint' => 'own_org'])->assertStatus(422);
        $this->setOverride($owner, $dev->id, 'customers.manage', ['effect' => 'allow', 'constraint' => 'own_org'])->assertStatus(422);
        // Inside the boundary and inside the owner's own access: fine.
        $this->setOverride($owner, $dev->id, 'billing.manage', ['effect' => 'allow', 'constraint' => 'own_org'])->assertOk();
        $this->assertSame('own_org', $dev->fresh()->grant('billing.manage')['constraint']);
        $this->overrideRow($cOrg->id, $dev->id, 'ssh.view', 'allow');
        $this->assertNull($dev->fresh()->grant('ssh.view'));
        $row = collect($this->api($owner)->getJson("/api/v1/users/{$dev->id}/effective-permissions")->json('data.permissions'))->firstWhere('name', 'ssh.view');
        $this->assertSame('outside_entitlement', $row['source']);

        // Overrides stay inside their organisation: the owner can't reach a member of another one.
        [$devops2] = $this->member($org, 'developer');
        $this->setOverride($owner, $devops2->id, 'logs.view', ['effect' => 'deny'])->assertNotFound();
    }

    public function test_service_accounts_and_cloud_managed_people(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$svc] = $this->member($org, 'enterprise_service');
        $this->setOverride($super, $svc->id, 'logs.view', ['effect' => 'allow', 'constraint' => 'all'])->assertStatus(409);
        $this->setOverride($super, $svc->id, 'enterprise.deploy', ['effect' => 'deny'])->assertStatus(409);

        [$managed] = $this->member($org, 'support');
        $managed->forceFill(['managed_by_wsc' => true])->save();
        $this->setOverride($super, $managed->id, 'users.manage', ['effect' => 'allow', 'constraint' => 'all'])->assertStatus(409);
        $this->setOverride($super, $managed->id, 'logs.view', ['effect' => 'deny'])->assertOk();
        $this->assertNull($managed->fresh()->grant('logs.view'));
    }

    public function test_the_last_super_admin_who_can_manage_people_is_protected(): void
    {
        [$a, $org, $tokenA] = $this->org('super_admin');
        [$b] = $this->member($org, 'super_admin');
        // Two full Super Admins: one may deny the other users.manage.
        $this->setOverride($tokenA, $b->id, 'users.manage', ['effect' => 'deny'])->assertOk();
        // Now A is the last who can manage people; B's denial means B no longer counts. A's own membership becomes an
        // unaccepted invitation (it can still act), so B... is not full either: nobody else may be stripped or demoted.
        [$c] = $this->member($org, 'super_admin');
        Membership::allTenants()->where('user_id', $a->id)->update(['invite_token_hash' => str_repeat('a', 64)]);
        $this->setOverride($tokenA, $c->id, 'users.manage', ['effect' => 'deny'])->assertStatus(409);
        $this->api($tokenA)->patchJson("/api/v1/users/{$c->id}", ['role' => 'devops'])->assertStatus(409);
        // B, already denied, can be demoted: B wasn't counted.
        $this->api($tokenA)->patchJson("/api/v1/users/{$b->id}", ['role' => 'devops'])->assertOk();
    }

    public function test_overrides_reach_the_ssh_grantee_check(): void
    {
        [, $org, $super] = $this->org('super_admin');
        [$support] = $this->member($org, 'support');
        $opts = fn () => collect($this->api($super)->getJson('/api/v1/ssh/options')->assertOk()->json('data.people'))->keyBy('id');
        $this->assertContains('ssh', $opts()[$support->id]['methods']);
        $this->setOverride($super, $support->id, 'ssh.connect.ssh', ['effect' => 'deny'])->assertOk();
        $this->assertNotContains('ssh', $opts()[$support->id]['methods']);
        $this->setOverride($super, $support->id, 'ssh.request', ['effect' => 'deny'])->assertOk();
        $this->assertFalse($opts()->has($support->id));
    }
}
