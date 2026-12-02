<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** docs/iam/PLAN.md §10 (phase 2, the rest): invitation statuses, bulk actions, role revisions, import/export, finding 7. */
class IamInvitationsBulkRolesTest extends TestCase
{
    private function inviteRow(string $email)
    {
        return Membership::allTenants()->whereHas('user', fn ($q) => $q->where('email', $email))->firstOrFail();
    }

    public function test_invitations_expire_after_seven_days_and_can_be_resent_or_revoked(): void
    {
        [, , $token] = $this->org('super_admin');
        $res = $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'Pat@Example.test', 'role' => 'viewer'])->assertCreated();
        $this->assertSame('pending', $res->json('data.invite_status'));
        $id = $res->json('data.id');
        $m = $this->inviteRow('pat@example.test');
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $m->invite_expires_at->timestamp, 5);

        // No duplicate invitation, and the refusal says what to do instead.
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'pat@example.test', 'role' => 'developer'])
            ->assertStatus(409)->assertJsonPath('error.message', fn ($msg) => str_contains($msg, 'already has an invitation'));
        $this->assertSame(1, Membership::allTenants()->where('user_id', $id)->count());

        // Past its expiry the link is dead and the list shows it as expired, not invited.
        Membership::allTenants()->whereKey($m->id)->update(['invite_expires_at' => now()->subMinute()]);
        $this->api($token)->getJson('/api/v1/users/stats')->assertJsonPath('data.invited', 0)->assertJsonPath('data.expired_invitations', 1);
        $this->assertSame([$id], array_column($this->api($token)->getJson('/api/v1/users?status=expired')->json('data'), 'id'));
        $this->assertSame([], $this->api($token)->getJson('/api/v1/users?status=invited')->json('data'));

        // Resend issues a new link with a fresh expiry.
        $url = $this->api($token)->postJson("/api/v1/users/{$id}/resend-invite")->assertOk()->assertJsonPath('data.invite_status', 'pending')->json('data.invite_url');
        $this->getJson('/api/v1/auth/invite/'.basename($url))->assertOk();

        // Revoke removes it; the link stops working and the person can be invited again.
        $this->api($token)->postJson("/api/v1/users/{$id}/revoke-invite")->assertOk();
        $this->assertSame(0, Membership::allTenants()->where('user_id', $id)->count());
        $this->getJson('/api/v1/auth/invite/'.basename($url))->assertStatus(422);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'users.invite_revoked')->count());
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'pat@example.test', 'role' => 'viewer'])->assertCreated();
    }

    public function test_an_existing_member_cannot_be_invited_again_and_an_accepted_member_cannot_be_revoked(): void
    {
        [, $org, $token] = $this->org('super_admin');
        [$dev] = $this->member($org, 'developer');
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => $dev->email, 'role' => 'viewer'])
            ->assertStatus(409)->assertJsonPath('error.message', fn ($msg) => str_contains($msg, 'already a member'));
        $this->api($token)->postJson("/api/v1/users/{$dev->id}/revoke-invite")->assertStatus(409);
    }

    public function test_bulk_actions_return_a_result_per_row_and_keep_every_guard(): void
    {
        [$admin, $org, $token] = $this->org('super_admin');
        [$a] = $this->member($org, 'developer');
        [$b] = $this->member($org, 'viewer');
        [$other] = $this->org(); // another organisation's person

        $r = $this->api($token)->postJson('/api/v1/users/bulk', ['action' => 'suspend', 'ids' => [$a->id, $b->id, $admin->id, $other->id]])->assertOk();
        $this->assertSame(2, $r->json('data.ok'));
        $this->assertSame(2, $r->json('data.failed'));
        $rows = collect($r->json('data.results'))->keyBy('id');
        $this->assertTrue($rows[$a->id]['ok']);
        $this->assertFalse($rows[$admin->id]['ok']); // never yourself
        $this->assertFalse($rows[$other->id]['ok']); // not in this organisation
        $this->assertSame('Not a member of this organisation.', $rows[$other->id]['message']);
        $this->assertSame('suspended', Membership::allTenants()->where('user_id', $b->id)->value('status'));

        // Role change through the same escalation guard: an owner cannot hand out Super Admin.
        [, $ownerToken] = $this->member($org, 'owner');
        $r = $this->api($ownerToken)->postJson('/api/v1/users/bulk', ['action' => 'role', 'role' => 'super_admin', 'ids' => [$a->id]])->assertOk();
        $this->assertFalse($r->json('data.results.0.ok'));
        $this->assertSame('developer', Membership::allTenants()->where('user_id', $a->id)->value('role'));
        $this->api($token)->postJson('/api/v1/users/bulk', ['action' => 'role', 'role' => 'viewer', 'ids' => [$a->id]])->assertJsonPath('data.ok', 1);
        $this->assertSame('viewer', Membership::allTenants()->where('user_id', $a->id)->value('role'));

        // Resend refuses accepted members, row by row.
        $inv = $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'new@example.test', 'role' => 'viewer'])->json('data.id');
        $r = $this->api($token)->postJson('/api/v1/users/bulk', ['action' => 'resend_invite', 'ids' => [$inv, $a->id]])->assertOk();
        $this->assertSame([true, false], array_column($r->json('data.results'), 'ok'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'users.bulk')->where('meta', 'like', '%resend_invite%')->count());

        // Export of the selected rows only.
        $csv = $this->api($token)->get('/api/v1/users/export?ids='.$a->id)->assertOk()->getContent();
        $this->assertStringContainsString($a->email, $csv);
        $this->assertStringNotContainsString($b->email, $csv);

        $this->api($token)->postJson('/api/v1/users/bulk', ['action' => 'delete', 'ids' => [$a->id]])->assertStatus(422);
    }

    public function test_staff_powers_come_from_the_organisation_the_request_acts_in_not_the_first_membership(): void
    {
        // Finding 7: a Super Admin of the platform organisation who is acting in a customer organisation as its owner.
        [$staff, $platformOrg] = $this->org('super_admin');
        [, $customerOrg] = $this->org();
        Membership::create(['organization_id' => $customerOrg->id, 'user_id' => $staff->id, 'role' => 'owner']);
        $staff->forceFill(['current_organization_id' => $customerOrg->id])->save();
        $token = $this->tokenFor($staff->fresh());
        $this->assertSame($platformOrg->id, Membership::allTenants()->where('user_id', $staff->id)->orderBy('created_at')->value('organization_id'));

        $staffRole = DB::table('roles')->where('scope', 'platform')->where('name', '!=', 'super_admin')->value('name');
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'x@example.test', 'role' => $staffRole])
            ->assertForbidden()->assertJsonPath('error.message', 'Only platform staff can give a staff role.');
    }

    public function test_role_changes_keep_a_revision_history_with_what_changed(): void
    {
        [, , $token] = $this->org('super_admin');
        $name = $this->api($token)->postJson('/api/v1/roles', ['label' => 'Night shift', 'scope' => 'customer',
            'permissions' => [['name' => 'logs.view', 'constraint' => 'all']]])->assertCreated()->json('data.name');
        $this->api($token)->patchJson("/api/v1/roles/{$name}", ['label' => 'Night shift', 'scope' => 'customer',
            'permissions' => [['name' => 'logs.view', 'constraint' => 'all'], ['name' => 'audit.view', 'constraint' => 'all']]])->assertOk();
        $this->api($token)->postJson("/api/v1/roles/{$name}/archive", ['archived' => true])->assertOk();

        $revs = $this->api($token)->getJson("/api/v1/roles/{$name}/revisions")->assertOk()->json('data');
        $this->assertSame(['archive', 'update', 'create'], array_column($revs, 'action'));
        $this->assertSame([3, 2, 1], array_column($revs, 'revision'));
        $this->assertSame(['audit.view'], $revs[1]['added']);
        $this->assertSame(['logs.view'], $revs[2]['added']);
        $this->assertSame(2, $revs[0]['permission_count']);

    }

    public function test_a_role_exports_and_imports_as_a_new_custom_role_through_the_same_guards(): void
    {
        [, , $token] = $this->org('super_admin');
        $export = $this->api($token)->getJson('/api/v1/roles/developer/export')->assertOk()->json('data');
        $this->assertSame('worksuite-cloudpanel-role', $export['format']);
        $this->assertContains('deploy', array_column($export['role']['permissions'], 'name'));

        $export['role']['label'] = 'Imported developer';
        $name = $this->api($token)->postJson('/api/v1/roles/import', $export)->assertCreated()->json('data.name');
        $this->assertSame('import', $this->api($token)->getJson("/api/v1/roles/{$name}/revisions")->json('data.0.action'));
        $this->assertEqualsCanonicalizing(array_column($export['role']['permissions'], 'name'),
            array_column($this->api($token)->getJson("/api/v1/roles/{$name}/export")->json('data.role.permissions'), 'name'));

        // Unknown permissions are refused, not dropped.
        $bad = $export;
        $bad['role']['label'] = 'Bad';
        $bad['role']['permissions'][] = ['name' => 'nuke.everything', 'constraint' => 'all'];
        $this->api($token)->postJson('/api/v1/roles/import', $bad)->assertStatus(422);
        $this->api($token)->postJson('/api/v1/roles/import', ['format' => 'other', 'version' => 1, 'role' => $export['role']])->assertStatus(422);

        // An owner can import nothing (custom roles are platform staff's).
        [, $org] = $this->org();
        [, $ownerToken] = $this->member($org, 'owner');
        $export['role']['label'] = 'Sneaky';
        $this->assertContains($this->api($ownerToken)->postJson('/api/v1/roles/import', $export)->status(), [403]);
    }
}
