<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** docs/iam/PLAN.md finding 8 (D21): an invitation that has not been accepted is not a membership. */
class IamPendingInviteTest extends TestCase
{
    /** Invites through the API; returns [membership row, accept token]. */
    private function invite(string $token, string $email, string $role): array
    {
        $url = $this->api($token)->postJson('/api/v1/users/invite', ['email' => $email, 'role' => $role])->assertCreated()->json('data.invite_url');
        $m = Membership::allTenants()->whereHas('user', fn ($q) => $q->where('email', strtolower($email)))->firstOrFail();

        return [$m, basename($url)];
    }

    public function test_an_invited_existing_user_has_no_membership_or_permissions_until_accepting(): void
    {
        [, $org, $adminToken] = $this->org('super_admin');
        // An existing account (another organisation of their own) is invited as an admin here.
        [$pat, $own, $patToken] = $this->org('owner');
        [$m, $invite] = $this->invite($adminToken, $pat->email, 'super_admin');
        $this->assertSame('active', $m->status);

        $pat = $pat->fresh();
        $this->assertNull($pat->membership($org->id));
        $pat->forceFill(['current_organization_id' => $org->id]);
        $this->assertNull($pat->roleName());
        $this->assertSame([], $pat->effectivePermissions());
        $this->assertNull($pat->grant('users.manage'));

        // An Allow override on the pending row grants nothing either.
        DB::table('user_permission_overrides')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org->id, 'user_id' => $pat->id,
            'permission' => 'users.manage', 'effect' => 'allow', 'reason' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($pat->fresh()->forceFill(['current_organization_id' => $org->id])->grant('users.manage'));

        // API enforcement: they can't switch in, it isn't offered, and a token bound to it is refused.
        $this->api($patToken)->postJson('/api/v1/me/organization', ['organization_id' => $org->id])->assertForbidden();
        $this->assertNotContains($org->id, array_column($this->api($patToken)->getJson('/api/v1/me')->assertOk()->json('data.organizations'), 'id'));
        $bound = $pat->createToken('session', ['*']);
        $bound->accessToken->forceFill(['organization_id' => $org->id])->save();
        $this->api($bound->plainTextToken)->getJson('/api/v1/users')->assertForbidden();
        // Their own organisation still works.
        $this->api($patToken)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.organization.id', $own->id);

        // Accepting makes them a member with the invited role.
        $this->postJson('/api/v1/auth/invite/'.$invite)->assertOk()->assertJsonPath('data.accepted', true);
        $this->assertNull($m->fresh()->invite_token_hash);
        $this->assertSame('super_admin', $pat->fresh()->membership($org->id)?->role);
        $this->api($patToken)->postJson('/api/v1/me/organization', ['organization_id' => $org->id])->assertOk()->assertJsonPath('data.role', 'super_admin');
        $this->api($bound->plainTextToken)->getJson('/api/v1/users')->assertOk();
    }

    public function test_a_new_invitee_gets_the_membership_by_accepting_and_resend_and_revoke_still_work(): void
    {
        [, $org, $token] = $this->org('owner');
        [$m, $first] = $this->invite($token, 'new@example.test', 'billing');
        $user = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertSame($org->id, $user->current_organization_id);
        $this->assertNull($user->membership());

        // Resend replaces the link; the old one is dead and the new one accepts.
        $second = basename($this->api($token)->postJson("/api/v1/users/{$user->id}/resend-invite")->assertOk()->json('data.invite_url'));
        $this->getJson('/api/v1/auth/invite/'.$first)->assertStatus(422);
        $this->postJson('/api/v1/auth/invite/'.$second, ['name' => 'New Person', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertOk();
        $this->assertSame('billing', $user->fresh()->roleName());

        // Revoking a pending invitation still works and leaves nothing behind.
        [, $third] = $this->invite($token, 'gone@example.test', 'billing');
        $gone = User::where('email', 'gone@example.test')->firstOrFail();
        $this->api($token)->postJson("/api/v1/users/{$gone->id}/revoke-invite")->assertOk();
        $this->assertSame(0, Membership::allTenants()->where('user_id', $gone->id)->count());
        $this->postJson('/api/v1/auth/invite/'.$third)->assertStatus(422);
    }

    public function test_pending_invitees_do_not_count_toward_the_last_owner_guard(): void
    {
        [$owner, $org, $token] = $this->org('owner');
        [$pending] = $this->invite($token, 'second-owner@example.test', 'owner');

        // The only accepted owner can't leave just because an owner invitation is pending.
        $this->api($token)->deleteJson("/api/v1/users/{$owner->id}")->assertStatus(409);
        $this->assertSame(1, Membership::allTenants()->where('user_id', $owner->id)->count());

        // The pending owner is not protected: their role can change and the row can go.
        $this->api($token)->patchJson("/api/v1/users/{$pending->user_id}", ['role' => 'billing'])->assertOk();
        $this->api($token)->deleteJson("/api/v1/users/{$pending->user_id}")->assertNoContent();
    }

    public function test_the_customer_team_and_staff_guards_ignore_pending_owners_too(): void
    {
        [, , $staff] = $this->org('super_admin');
        [$owner, $customer, $token] = $this->org('owner', 'Acme Lanka');
        $res = $this->api($staff)->postJson("/api/v1/customers/{$customer->id}/members", ['email' => 'co-owner@acme.test', 'role' => 'owner'])->assertCreated();
        $pendingId = $res->json('data.id');

        // The customer's team page: the only accepted owner can't step down with an owner invitation pending.
        $this->api($token)->patchJson("/api/v1/app/account/team/{$owner->id}", ['role' => 'developer'])->assertStatus(409);
        // Staff on the customer page: the same.
        $this->api($staff)->patchJson("/api/v1/customers/{$customer->id}/members/{$owner->id}", ['role' => 'developer'])->assertStatus(409);
        $this->api($staff)->deleteJson("/api/v1/customers/{$customer->id}/members/{$owner->id}")->assertStatus(409);
        $this->assertSame('owner', Membership::allTenants()->where('user_id', $owner->id)->value('role'));

        // The pending owner is not protected.
        $this->api($staff)->deleteJson("/api/v1/customers/{$customer->id}/members/{$pendingId}")->assertNoContent();
    }

    public function test_you_cannot_demote_the_last_accepted_super_admin_because_a_pending_one_exists(): void
    {
        [$a, $org, $tokenA] = $this->org('super_admin');
        [$pending] = $this->invite($tokenA, 'pending-sa@example.test', 'super_admin');

        // A is the last accepted Super Admin: removing A is refused even with a pending Super Admin invitation.
        $this->api($tokenA)->deleteJson("/api/v1/users/{$a->id}")->assertStatus(409);

        // A second accepted Super Admin can't be stepped down to leave only the pending one either.
        [$b, $tokenB] = $this->member($org, 'super_admin');
        $this->api($tokenA)->patchJson("/api/v1/users/{$b->id}", ['role' => 'devops'])->assertOk();
        $this->api($tokenA)->deleteJson("/api/v1/users/{$a->id}")->assertStatus(409);
        $this->assertSame('super_admin', Membership::allTenants()->where('user_id', $a->id)->value('role'));

        // The pending Super Admin is not protected by the guard: revoking is fine.
        $this->api($tokenA)->postJson("/api/v1/users/{$pending->user_id}/revoke-invite")->assertOk();
    }
}
