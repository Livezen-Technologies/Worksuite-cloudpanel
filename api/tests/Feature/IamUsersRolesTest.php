<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Permission;
use Tests\TestCase;

/** docs/iam/PLAN.md phase 1: Users & Teams overview, Role Manager, permission matrix and server-side guards. */
class IamUsersRolesTest extends TestCase
{
    /**
     * A staff "people admin": manages users, sees resources, reads logs, opens the terminal only with approval.
     * Returns [org, super admin token, people admin token].
     */
    private function peopleAdmin(): array
    {
        [, $org, $super] = $this->org('super_admin');
        $this->api($super)->postJson('/api/v1/roles', ['label' => 'People admin', 'scope' => 'platform', 'permissions' => [
            ['name' => 'users.manage', 'constraint' => 'all'], ['name' => 'resources.view', 'constraint' => 'all'], ['name' => 'servers.view', 'constraint' => 'read'],
            ['name' => 'logs.view', 'constraint' => 'read'], ['name' => 'audit.view', 'constraint' => 'read'], ['name' => 'firewall.view', 'constraint' => 'read'],
            ['name' => 'ssh.view', 'constraint' => 'read'], ['name' => 'ssh.view_all', 'constraint' => 'read'],
            ['name' => 'terminal', 'constraint' => 'all', 'requires_approval' => true],
        ]])->assertCreated();
        [, $token] = $this->member($org, 'custom_people_admin');

        return [$org, $super, $token];
    }

    public function test_an_admin_cannot_give_a_role_with_more_access_than_their_own(): void
    {
        [$org, $super, $admin] = $this->peopleAdmin();
        $this->api($super)->postJson('/api/v1/roles', ['label' => 'Reader', 'scope' => 'platform', 'permissions' => [['name' => 'logs.view', 'constraint' => 'read']]])->assertCreated();
        $this->api($super)->postJson('/api/v1/roles', ['label' => 'Auditor', 'scope' => 'platform', 'permissions' => [['name' => 'audit.view', 'constraint' => 'read']]])->assertCreated();
        [$dev] = $this->member($org, 'custom_auditor');

        // Billing Manager holds billing.manage, DevOps holds servers.manage: the people admin has neither.
        $this->api($admin)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'billing'])->assertForbidden();
        $this->api($admin)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'devops'])->assertForbidden();
        $this->api($admin)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'super_admin'])->assertForbidden();
        $this->api($admin)->postJson('/api/v1/users/invite', ['email' => 'new@example.test', 'role' => 'billing'])->assertForbidden();
        $this->assertSame('custom_auditor', Membership::allTenants()->where('user_id', $dev->id)->value('role'));

        // A read-only role is inside what the people admin holds.
        $this->api($admin)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'custom_reader'])->assertOk()->assertJsonPath('data.role', 'custom_reader');
        // But they can't act on a Developer, whose role deploys (more than they hold).
        [$realDev] = $this->member($org, 'developer');
        $this->api($admin)->patchJson("/api/v1/users/{$realDev->id}", ['role' => 'custom_reader'])->assertForbidden();
    }

    public function test_a_customer_owner_cannot_give_a_staff_role(): void
    {
        [, $org, $owner] = $this->org();
        [$dev] = $this->member($org, 'developer');

        // A staff (platform) role would let the member see every customer's organisation.
        $this->api($owner)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'infra_admin'])->assertForbidden();
        $this->api($owner)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'viewer'])->assertForbidden();
        $this->api($owner)->postJson('/api/v1/users/invite', ['email' => 'x@example.test', 'role' => 'devops'])->assertForbidden();
        // Customer roles within the owner's own access are fine.
        $this->api($owner)->patchJson("/api/v1/users/{$dev->id}", ['role' => 'billing'])->assertOk();
    }

    public function test_nobody_acts_on_a_member_whose_role_reaches_further_than_theirs(): void
    {
        [$org, , $admin] = $this->peopleAdmin();
        [$devops] = $this->member($org, 'devops');
        $this->api($admin)->postJson("/api/v1/users/{$devops->id}/status", ['status' => 'suspended'])->assertForbidden();
        $this->api($admin)->patchJson("/api/v1/users/{$devops->id}", ['role' => 'viewer'])->assertForbidden();
        $this->api($admin)->deleteJson("/api/v1/users/{$devops->id}")->assertForbidden();
        $this->api($admin)->postJson("/api/v1/users/{$devops->id}/password-reset")->assertForbidden();

        // An organisation owner could remove a Super Admin before; now only a Super Admin can.
        [, $org2, $owner] = $this->org();
        [$sa] = $this->member($org2, 'super_admin');
        $this->api($owner)->deleteJson("/api/v1/users/{$sa->id}")->assertForbidden();
        $this->assertTrue(Membership::allTenants()->where('user_id', $sa->id)->exists());
    }

    public function test_the_last_super_admin_cannot_be_removed_or_demoted(): void
    {
        [$a, $org, $tokenA] = $this->org('super_admin');
        $this->api($tokenA)->deleteJson("/api/v1/users/{$a->id}")->assertStatus(409);

        [$b, $tokenB] = $this->member($org, 'super_admin');
        // Two active Super Admins: one may step the other down.
        $this->api($tokenA)->patchJson("/api/v1/users/{$b->id}", ['role' => 'devops'])->assertOk();

        // B is a Super Admin again; A's membership is only an unaccepted invitation, so B is the last active one.
        Membership::allTenants()->where('user_id', $b->id)->update(['role' => 'super_admin']);
        Membership::allTenants()->where('user_id', $a->id)->update(['invite_token_hash' => str_repeat('a', 64)]);
        $this->api($tokenA)->patchJson("/api/v1/users/{$b->id}", ['role' => 'devops'])->assertStatus(409);
        $this->api($tokenA)->postJson("/api/v1/users/{$b->id}/status", ['status' => 'suspended'])->assertStatus(409);
        $this->api($tokenA)->deleteJson("/api/v1/users/{$b->id}")->assertStatus(409);
        $this->assertSame('super_admin', Membership::allTenants()->where('user_id', $b->id)->value('role'));
    }

    public function test_system_and_template_roles_cannot_be_deleted_changed_or_archived(): void
    {
        [, , $token] = $this->org('super_admin');
        foreach (['super_admin', 'owner', 'viewer', 'enterprise_service'] as $role) {
            $this->api($token)->deleteJson("/api/v1/roles/{$role}")->assertStatus(409);
            $this->api($token)->postJson("/api/v1/roles/{$role}/archive", ['archived' => true])->assertStatus(409);
            $this->api($token)->patchJson("/api/v1/roles/{$role}", ['label' => 'X', 'scope' => 'both', 'permissions' => []])->assertStatus(409);
        }
        $roles = collect($this->api($token)->getJson('/api/v1/roles')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame('system', $roles['super_admin']['kind']);
        $this->assertSame('system', $roles['owner']['kind']);
        $this->assertTrue($roles['enterprise_service']['service']);
        $this->assertSame('template', $roles['devops']['kind']);
    }

    public function test_a_custom_role_cannot_skip_approval_the_creator_needs(): void
    {
        [, , $admin] = $this->peopleAdmin();
        // The people admin's terminal needs approval, so a role they make must too.
        $body = ['label' => 'Terminal', 'scope' => 'platform', 'permissions' => [['name' => 'terminal', 'constraint' => 'all', 'requires_approval' => false]]];
        $this->api($admin)->postJson('/api/v1/roles', $body)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        $body['permissions'][0]['requires_approval'] = true;
        $this->api($admin)->postJson('/api/v1/roles', $body)->assertCreated();

        // Their read-only logs cannot become full access in a role they make.
        $this->api($admin)->postJson('/api/v1/roles', ['label' => 'Wide', 'scope' => 'platform', 'permissions' => [['name' => 'logs.view', 'constraint' => 'all']]])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
        $this->api($admin)->postJson('/api/v1/roles', ['label' => 'Narrow', 'scope' => 'platform', 'permissions' => [['name' => 'logs.view', 'constraint' => 'read']]])
            ->assertCreated();
    }

    public function test_archive_duplicate_and_restore_a_custom_role(): void
    {
        [, $org, $token] = $this->org('super_admin');
        [$dev] = $this->member($org, 'developer');
        $role = $this->api($token)->postJson('/api/v1/roles', ['label' => 'Release', 'scope' => 'both', 'permissions' => [['name' => 'deploy', 'constraint' => 'all']]])
            ->assertCreated()->assertJsonPath('data.kind', 'custom')->json('data.name');
        // Duplicate = create from a copy.
        $copy = $this->api($token)->getJson("/api/v1/roles/{$role}")->json('data');
        $this->api($token)->postJson('/api/v1/roles', ['label' => 'Release (copy)', 'scope' => $copy['scope'],
            'permissions' => collect($copy['permissions'])->where('granted', true)->map(fn ($p) => ['name' => $p['name'], 'constraint' => $p['constraint']])->values()->all()])
            ->assertCreated();

        $this->api($token)->postJson("/api/v1/roles/{$role}/archive", ['archived' => true])->assertOk()->assertJsonPath('data.archived', true);
        $this->api($token)->patchJson("/api/v1/users/{$dev->id}", ['role' => $role])->assertStatus(422);
        $this->api($token)->patchJson("/api/v1/roles/{$role}", ['label' => 'R', 'scope' => 'both', 'permissions' => []])->assertStatus(409);
        $this->api($token)->postJson("/api/v1/roles/{$role}/archive", ['archived' => false])->assertOk()->assertJsonPath('data.archived', false);
        $this->api($token)->patchJson("/api/v1/users/{$dev->id}", ['role' => $role])->assertOk();
        $this->assertSame(1, $this->api($token)->getJson("/api/v1/roles/{$role}")->json('data.members'));
    }

    public function test_the_permission_catalog_places_every_permission_once(): void
    {
        [, , $token] = $this->org('super_admin');
        $cat = $this->api($token)->getJson('/api/v1/permissions')->assertOk()->json('data');
        $names = collect($cat['modules'])->flatMap(fn ($m) => array_column($m['permissions'], 'name'));
        $this->assertSame(Permission::count(), $cat['total']);
        $this->assertSame($names->count(), $names->unique()->count());
        $this->assertEqualsCanonicalizing(Permission::pluck('name')->all(), $names->all());
        foreach ($cat['modules'] as $m) {
            $actions = array_column($m['permissions'], 'action');
            $this->assertSame(count($actions), count(array_unique($actions)), "two permissions share a cell in {$m['key']}");
        }
        $servers = collect($cat['modules'])->firstWhere('key', 'servers');
        $this->assertEqualsCanonicalizing(['view', 'manage'], array_column($servers['permissions'], 'action'));

        // A permission added later without a placement still lands in a sensible module.
        Permission::create(['name' => 'widgets.view', 'label' => 'Widgets: see them', 'group' => 'Widgets']);
        $mod = collect($this->api($token)->getJson('/api/v1/permissions')->json('data.modules'))->firstWhere('key', 'widgets');
        $this->assertSame('Widgets', $mod['label']);
        $this->assertSame('view', $mod['permissions'][0]['action']);
    }

    public function test_users_overview_stats_tabs_search_export_and_details(): void
    {
        [$admin, $org, $token] = $this->org('super_admin');
        [$dev] = $this->member($org, 'developer');
        $dev->update(['name' => 'Dana Developer']);
        [$sus] = $this->member($org, 'viewer');
        Membership::allTenants()->where('user_id', $sus->id)->update(['status' => 'suspended']);
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'invitee@example.test', 'role' => 'viewer'])->assertCreated();

        $this->api($token)->getJson('/api/v1/users/stats')->assertOk()
            ->assertJsonPath('data.total', 4)->assertJsonPath('data.active', 2)->assertJsonPath('data.invited', 1)->assertJsonPath('data.suspended', 1);
        $this->assertSame(['invitee@example.test'], array_column($this->api($token)->getJson('/api/v1/users?status=invited')->json('data'), 'email'));
        $this->assertSame([$sus->id], array_column($this->api($token)->getJson('/api/v1/users?status=suspended')->json('data'), 'id'));
        $this->assertSame([$dev->id], array_column($this->api($token)->getJson('/api/v1/users?search=dana')->json('data'), 'id'));
        $this->assertSame([$dev->id], array_column($this->api($token)->getJson('/api/v1/users?role=developer')->json('data'), 'id'));

        $csv = $this->api($token)->get('/api/v1/users/export?role=developer');
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Dana Developer', $csv->getContent());
        $this->assertStringNotContainsString('invitee@', $csv->getContent());

        $d = $this->api($token)->getJson("/api/v1/users/{$dev->id}")->assertOk()->json('data');
        $this->assertSame('Developer', $d['role_label']);
        $this->assertSame('template', $d['role_kind']);
        $this->assertContains('deploy', array_column($d['permissions'], 'name'));
        $this->assertArrayHasKey('sessions', $d['security']);
        $this->assertTrue($d['can_manage']);
        $this->assertFalse($this->api($token)->getJson("/api/v1/users/{$admin->id}")->json('data.can_manage'));

        // Another organisation's member is not visible here.
        [$other] = $this->org();
        $this->api($token)->getJson("/api/v1/users/{$other->id}")->assertNotFound();
    }
}
