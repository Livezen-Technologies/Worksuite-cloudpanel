<?php

namespace Tests\Feature;

use App\Models\Plan;
use Tests\TestCase;

/**
 * WSCP-A2 (audit 2026-12-25, Critical): the Customers admin (directory, companies, contacts, people, groups) and the
 * hosting packages span every tenant, so they are for platform staff. A customer owner, or a customer's Billing
 * Manager, holds users.manage and billing.manage for their own organisation only.
 */
class CustomerAdminTenancyTest extends TestCase
{
    public function test_customer_admin_and_package_changes_are_closed_to_customer_roles(): void
    {
        [, $platform, $staff] = $this->org('super_admin');
        [, $victim] = $this->org();
        [, $attacker, $owner] = $this->org();   // what public sign-up creates
        [, $billing] = $this->member($attacker, 'billing');
        $plan = Plan::orderBy('code')->firstOrFail();
        $price = $plan->price_cents;

        foreach (['owner' => $owner, 'billing' => $billing] as $role => $token) {
            foreach ([
                ['GET', '/api/v1/customer-accounts'], ['GET', '/api/v1/customer-accounts/overview'], ['GET', '/api/v1/customer-accounts/filters'],
                ['GET', '/api/v1/customer-accounts/export'], ['GET', "/api/v1/customer-accounts/{$victim->id}"],
                ['GET', "/api/v1/customer-accounts/{$victim->id}/users"], ['GET', "/api/v1/customer-accounts/{$victim->id}/contacts"],
                ['GET', "/api/v1/customer-accounts/{$victim->id}/activities"], ['GET', "/api/v1/customer-accounts/{$victim->id}/services"],
                ['GET', '/api/v1/companies'], ['GET', "/api/v1/companies/{$victim->id}"],
                ['GET', '/api/v1/customer-groups'], ['GET', '/api/v1/customer-group-fields'],
                ['PATCH', "/api/v1/plans/{$plan->id}", ['price_cents' => 0]], ['DELETE', "/api/v1/plans/{$plan->id}"],
                ['POST', '/api/v1/plans', ['code' => 'free-for-me', 'name' => 'Free', 'vcpu' => 64, 'ram_mb' => 262144, 'storage_gb' => 1000, 'price_cents' => 0]],
                ['GET', '/api/v1/customers'],
            ] as $req) {
                [$method, $path, $body] = $req + [2 => []];
                $this->assertSame(403, $this->api($token)->json($method, $path, $body)->status(), "{$role} {$method} {$path}");
            }
            // The packages on sale are still listed, and their own account pages work.
            $this->api($token)->getJson('/api/v1/plans')->assertOk();
            $this->api($token)->getJson('/api/v1/app/billing')->assertOk();
        }
        $this->assertSame($price, Plan::find($plan->id)->price_cents);
        $this->assertFalse(Plan::where('code', 'free-for-me')->exists());

        // Platform staff, and a Billing Manager on the platform team, still get in.
        $this->api($staff)->getJson('/api/v1/customer-accounts')->assertOk()->assertJsonFragment(['id' => $victim->id]);
        $this->api($staff)->getJson("/api/v1/customer-accounts/{$victim->id}/users")->assertOk();
        $this->api($staff)->getJson('/api/v1/companies')->assertOk();
        $this->api($staff)->getJson('/api/v1/customer-groups')->assertOk();
        $this->api($staff)->patchJson("/api/v1/plans/{$plan->id}", ['price_cents' => $price + 100])->assertOk()->assertJsonPath('data.price_cents', $price + 100);
        [, $financeStaff] = $this->member($platform, 'billing');
        $this->api($financeStaff)->getJson("/api/v1/customer-accounts/{$victim->id}")->assertOk();
    }
}
