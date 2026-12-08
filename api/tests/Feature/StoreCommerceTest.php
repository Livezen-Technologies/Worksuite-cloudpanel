<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\StoreEntitlement;
use App\Models\Subscription;
use App\Support\FinanceBilling;
use App\Support\Payments;
use Tests\TestCase;

/**
 * Commerce rule (2026-12-08): plans are Store products (app `cloudpanel`), WorkSuite Finance takes every payment,
 * Cloud Admin sets the plan entitlement through POST /api/v1/service/plans, Stripe/PayPal are legacy (off).
 */
class StoreCommerceTest extends TestCase
{
    private const TOKEN = 'store-hook-token-0123456789abcdef0123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.legacy' => false, 'wsfinance.mode' => 'off', 'store.api_token' => self::TOKEN,
            'store.store_url' => 'https://account.example.test/account/store?app=cloudpanel', 'wsfinance.web_url' => 'https://finance.example.test']);
        $this->app->forgetInstance(\App\Contracts\PaymentGateway::class);
    }

    private function hook(array $body, ?string $token = self::TOKEN)
    {
        return $this->withHeaders(array_filter(['Authorization' => $token === null ? null : 'Bearer '.$token, 'Accept' => 'application/json']))
            ->postJson('/api/v1/service/plans', $body);
    }

    private function body(Organization $org, array $over = []): array
    {
        return $over + ['action' => 'activate', 'ref' => 'wscloud:svc_1', 'account_ref' => (string) $org->oneauth_org_id, 'email' => 'owner@example.test',
            'account_name' => 'Acme', 'plan' => 'standard', 'cycle' => 'monthly', 'period_start' => '2026-12-01T00:00:00Z', 'period_end' => '2027-01-01T00:00:00Z'];
    }

    private function linkedOrg(): array
    {
        [$user, $org, $token] = $this->org();
        $org->forceFill(['oneauth_org_id' => (string) random_int(1000, 999999)])->save();

        return [$user, $org->fresh(), $token];
    }

    private function sub(Organization $org): Subscription
    {
        return Subscription::allTenants()->where('organization_id', $org->id)->latest()->firstOrFail();
    }

    public function test_finance_is_on_and_no_provider_is_offered_without_the_legacy_switch(): void
    {
        $this->assertTrue(FinanceBilling::on());
        $this->assertSame(['finance'], app(Payments::class)->available());
        $this->assertSame('finance', app(\App\Contracts\PaymentGateway::class)->name());
        $this->assertNull(config('legacy_billing.stripe.secret'));
    }

    public function test_provider_webhooks_answer_404_without_the_legacy_switch(): void
    {
        $this->postJson('/api/v1/webhooks/stripe', [])->assertNotFound();
        $this->postJson('/api/v1/webhooks/paypal', [])->assertNotFound();
    }

    public function test_hook_rejects_missing_wrong_and_short_tokens(): void
    {
        [, $org] = $this->linkedOrg();
        $this->hook($this->body($org), null)->assertStatus(401);
        $this->hook($this->body($org), 'wrong-'.self::TOKEN)->assertStatus(401);
        config(['store.api_token' => 'short']);
        $this->hook($this->body($org), 'short')->assertStatus(401);
        $this->assertSame(0, StoreEntitlement::count());
    }

    public function test_unknown_plan_and_action_are_422(): void
    {
        [, $org] = $this->linkedOrg();
        $this->hook($this->body($org, ['plan' => 'galaxy']))->assertStatus(422);
        $this->hook($this->body($org, ['plan' => (string) config('partner.plan_code')]))->assertStatus(422);
        $this->hook($this->body($org, ['action' => 'refund']))->assertStatus(422);
    }

    public function test_activate_sets_the_plan_entitlement_and_is_idempotent(): void
    {
        [, $org] = $this->linkedOrg();
        $res = $this->hook($this->body($org))->assertOk()->assertJson(['ok' => true, 'entitlement' => ['plan' => 'standard', 'status' => 'active', 'period_end' => '2027-01-01T00:00:00Z'], 'applied' => true]);
        $sub = $this->sub($org);
        $this->assertSame(Plan::where('code', 'standard')->value('id'), $sub->plan_id);
        $this->assertSame('active', $sub->status);

        // Same (ref, action, period_end): same answer, nothing changes even if the body differs.
        $this->hook($this->body($org, ['plan' => 'pro']))->assertOk()->assertExactJson($res->json());
        $this->assertSame(Plan::where('code', 'standard')->value('id'), $this->sub($org)->plan_id);
        $this->assertSame(1, StoreEntitlement::count());
    }

    public function test_renew_suspend_unsuspend_cancel(): void
    {
        [, $org] = $this->linkedOrg();
        $this->hook($this->body($org))->assertOk();
        $this->hook($this->body($org, ['action' => 'renew', 'plan' => 'pro', 'period_end' => '2027-02-01T00:00:00Z']))->assertOk()->assertJsonPath('entitlement.plan', 'pro');
        $this->assertSame(Plan::where('code', 'pro')->value('id'), $this->sub($org)->plan_id);

        $this->hook($this->body($org, ['action' => 'suspend', 'plan' => 'pro', 'period_end' => '2027-02-01T00:00:00Z']))->assertOk()->assertJsonPath('entitlement.status', 'suspended');
        $this->assertSame('store', $org->fresh()->settings['suspension']['source'] ?? null);

        $this->hook($this->body($org, ['action' => 'unsuspend', 'plan' => 'pro', 'period_end' => '2027-02-01T00:00:00Z']))->assertOk()->assertJsonPath('entitlement.status', 'active');
        $this->assertArrayNotHasKey('suspension', $org->fresh()->settings ?? []);

        $this->hook($this->body($org, ['action' => 'cancel', 'plan' => 'pro', 'period_end' => '2027-02-01T00:00:00Z']))->assertOk()->assertJsonPath('entitlement.status', 'canceled');
        $this->assertSame('canceled', $this->sub($org)->status);
    }

    public function test_unknown_account_is_kept_unapplied(): void
    {
        $this->hook(['action' => 'activate', 'ref' => 'wscloud:svc_9', 'account_ref' => '424242', 'plan' => 'small'])
            ->assertOk()->assertJson(['ok' => true, 'applied' => false]);
        $this->assertNull(StoreEntitlement::where('ref', 'wscloud:svc_9')->value('organization_id'));
    }

    public function test_customer_billing_links_to_store_and_finance_and_plan_changes_go_to_the_store(): void
    {
        [, $org, $token] = $this->linkedOrg();
        $this->hook($this->body($org))->assertOk();
        $this->api($token)->getJson('/api/v1/app/billing')->assertOk()
            ->assertJsonPath('data.commerce.mode', 'store')
            ->assertJsonPath('data.commerce.store_url', 'https://account.example.test/account/store?app=cloudpanel')
            ->assertJsonPath('data.commerce.invoices_url', 'https://finance.example.test/finance')
            ->assertJsonPath('data.commerce.entitlement.plan', 'standard')
            ->assertJsonPath('data.commerce.usage_billing', 'owner_decision');
        $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertStatus(409)->assertJsonPath('error.code', 'plan_in_store');
        $this->api($token)->postJson('/api/v1/app/billing/cancel', [])->assertStatus(409);
    }
}
