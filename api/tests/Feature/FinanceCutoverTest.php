<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\FinanceAccountLink;
use App\Models\FinanceEvent;
use App\Models\FinanceUsageSend;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Services\Finance\FinanceEvents;
use App\Services\InvoiceService;
use App\Support\FinanceBilling;
use App\Support\Tenant;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * C9 — WorkSuite Finance cut-over (docs/finance-cutover.md): the switch (off | shadow | on), the freeze, profile links,
 * signed events (push + pull, idempotent, dead letters), the usage feed, plan changes through Finance, Stripe off, the
 * O9 archive and the shadow report.
 */
class FinanceCutoverTest extends TestCase
{
    private const SECRET = 'whsec_test_cloudpanel';

    private const API = 'https://finance.test/v1';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'wsfinance.api_base' => self::API, 'wsfinance.web_url' => 'https://finance.test',
            'wsfinance.auth.mode' => 'api_key', 'wsfinance.auth.api_key' => 'wsk_test',
            'wsfinance.events.secret' => self::SECRET,
        ]);
    }

    private function mode(string $mode): void
    {
        config(['wsfinance.mode' => $mode]);
        $this->app->forgetInstance(\App\Contracts\PaymentGateway::class);
    }

    /** An organisation with one running Standard app and its (Small) subscription. */
    private function customer(): array
    {
        [$user, $org, $token] = $this->org();
        $server = $this->server($org);
        $app = app(Tenant::class)->as($org->id, fn () => Application::create(['name' => 'shop', 'kind' => 'customer', 'source_type' => 'image', 'image' => 'nginx', 'size' => 'standard', 'server_id' => $server->id, 'status' => 'running']));
        $this->api($token)->getJson('/api/v1/app/billing')->assertOk();   // creates the Small subscription

        return [$user, $org, $token, $app];
    }

    private function sub(Organization $org): Subscription
    {
        return Subscription::withoutGlobalScopes()->where('organization_id', $org->id)->latest()->firstOrFail();
    }

    private function envelope(string $type, Organization $org, array $data = [], bool $live = true, ?string $id = null): array
    {
        return [
            'id' => $id ?? 'evt_'.\Illuminate\Support\Str::random(20), 'type' => $type, 'apiVersion' => '2026-12-05', 'createdAt' => now()->toIso8601ZuluString(),
            'livemode' => $live, 'products' => ['cloudpanel'], 'profile' => ['id' => 'bp_profile1', 'organizationRef' => null],
            'productAccounts' => [['product' => 'cloudpanel', 'ref' => $org->id, 'verification' => 'verified']], 'data' => $data,
        ];
    }

    private function push(array $env, ?string $secret = self::SECRET, ?int $t = null)
    {
        $raw = json_encode($env);
        $t ??= time();
        $sig = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$raw, (string) $secret);

        return $this->call('POST', '/api/v1/webhooks/finance', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WS_SIGNATURE' => $sig, 'HTTP_ACCEPT' => 'application/json'], $raw);
    }

    private function staffToken(): string
    {
        [, , $token] = $this->org('super_admin');

        return $token;
    }

    /* ── off: today's behaviour ─────────────────────────────────────────────────────────────────── */

    public function test_off_changes_nothing(): void
    {
        Storage::fake('local');
        Http::fake();
        $this->mode('off');
        [, $org, $token] = $this->customer();

        $summary = $this->api($token)->getJson('/api/v1/app/billing')->assertOk()->json('data');
        $this->assertArrayNotHasKey('finance', $summary, 'no new key in the customer API while off');
        $this->assertSame('fake', $summary['payment_provider']);
        $this->push($this->envelope('subscription.suspended', $org))->assertNotFound();
        $this->artisan('finance:usage-push')->expectsOutputToContain('FINANCE_BILLING=off')->assertSuccessful();
        $this->artisan('finance:events-pull')->assertSuccessful();
        app(Tenant::class)->set(null);
        $this->artisan('billing:invoice', ['--org' => $org->id])->assertSuccessful();
        $this->assertSame(1, Invoice::allTenants()->where('organization_id', $org->id)->count(), 'CloudPanel still invoices');
        $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertOk();
        $this->assertSame('pro', $this->sub($org)->plan->code);
        Http::assertNothingSent();
        $this->assertSame(0, FinanceUsageSend::count());
    }

    /* ── the freeze ─────────────────────────────────────────────────────────────────────────────── */

    public function test_freeze_blocks_cloudpanel_billing_writes_and_runs_until_lifted(): void
    {
        Storage::fake('local');
        $this->mode('off');
        [, $org, $token] = $this->customer();
        $staff = $this->staffToken();

        $this->api($staff)->postJson('/api/v1/finance/cutover/freeze', ['frozen' => true, 'note' => 'C9 window'])->assertOk()->assertJsonPath('data.freeze.note', 'C9 window');
        $this->assertTrue(FinanceBilling::frozen());
        $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertStatus(409)->assertJsonPath('error.code', 'billing_frozen');
        $this->api($staff)->postJson('/api/v1/finance/invoices', ['organization_id' => $org->id, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_cents' => 100]]])
            ->assertStatus(409)->assertJsonPath('error.code', 'billing_frozen');
        $this->api($token)->getJson('/api/v1/app/billing')->assertOk();   // reads stay open
        app(Tenant::class)->set(null);
        $this->artisan('billing:invoice', ['--org' => $org->id])->expectsOutputToContain('frozen')->assertSuccessful();
        $this->artisan('billing:dunning')->expectsOutputToContain('frozen')->assertSuccessful();
        $this->assertSame(0, Invoice::allTenants()->count());

        $this->artisan('finance:cutover', ['action' => 'unfreeze'])->assertSuccessful();
        $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertOk();
    }

    /* ── signed events ─────────────────────────────────────────────────────────────────────────── */

    public function test_signature_rules(): void
    {
        $raw = '{"id":"evt_x"}';
        $t = time();
        $good = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$raw, self::SECRET);
        $this->assertTrue(FinanceEvents::verify($raw, $good));
        $this->assertFalse(FinanceEvents::verify($raw.' ', $good), 'body changed');
        $this->assertFalse(FinanceEvents::verify($raw, 't='.($t - 301).',v1='.hash_hmac('sha256', ($t - 301).'.'.$raw, self::SECRET)), 'stale');
        $this->assertFalse(FinanceEvents::verify($raw, 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$raw, 'other')), 'wrong secret');
        config(['wsfinance.events.secret' => 'old_secret, '.self::SECRET]);
        $this->assertTrue(FinanceEvents::verify($raw, $good), 'a rotation lists both secrets');
        config(['wsfinance.events.secret' => '']);
        $this->assertFalse(FinanceEvents::verify($raw, $good));
    }

    public function test_receiver_refuses_bad_signatures_and_unset_secret(): void
    {
        $this->mode('on');
        [, $org] = $this->customer();
        $env = $this->envelope('subscription.suspended', $org);
        $this->push($env, 'wrong')->assertStatus(401);
        config(['wsfinance.events.secret' => '']);
        $this->push($env)->assertStatus(503)->assertJsonPath('error.code', 'WEBHOOK_NOT_CONFIGURED');
        $this->assertSame(0, FinanceEvent::count());
    }

    public function test_on_suspends_and_reactivates_once_per_event_id(): void
    {
        $this->mode('on');
        [, $org, , $app] = $this->customer();
        $env = $this->envelope('subscription.suspended', $org, ['subscription' => ['id' => 'sub_1', 'productCode' => 'cloudpanel', 'packageCode' => 'small', 'status' => 'suspended']]);

        $this->push($env)->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('duplicate', false);
        $this->assertSame('suspended', Application::allTenants()->find($app->id)->status);
        $this->assertSame('finance', $org->fresh()->settings['suspension']['source']);
        $this->assertSame('suspended', $this->sub($org)->status);
        $this->push($env)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, FinanceEvent::count());

        $this->push($this->envelope('subscription.reactivated', $org, ['subscription' => ['id' => 'sub_1', 'productCode' => 'cloudpanel', 'packageCode' => 'small', 'status' => 'active']]))->assertOk();
        $this->assertSame('running', Application::allTenants()->find($app->id)->status);
        $this->assertSame('active', $this->sub($org)->status);
        $this->assertArrayNotHasKey('suspension', $org->fresh()->settings ?? []);
    }

    public function test_a_staff_suspension_is_not_lifted_by_finance(): void
    {
        $this->mode('on');
        [, $org, , $app] = $this->customer();
        app(\App\Services\CustomerSuspension::class)->suspend($org, 'abuse', 'staff@example.test');
        $this->push($this->envelope('subscription.activated', $org, ['subscription' => ['id' => 'sub_1', 'productCode' => 'cloudpanel', 'packageCode' => 'small', 'status' => 'active']]))->assertOk();
        $this->assertSame('suspended', Application::allTenants()->find($app->id)->status);
    }

    public function test_activation_restriction_and_cancellation_follow_finance(): void
    {
        $this->mode('on');
        [, $org, $token] = $this->customer();
        $fs = ['id' => 'sub_abc', 'productCode' => 'cloudpanel', 'packageCode' => 'pro', 'status' => 'active', 'currentPeriodStart' => '2026-12-01T00:00:00Z', 'currentPeriodEnd' => '2027-01-01T00:00:00Z'];
        $this->push($this->envelope('subscription.activated', $org, ['subscription' => $fs]))->assertOk()->assertJsonPath('status', 'applied');
        $sub = $this->sub($org);
        $this->assertSame('pro', $sub->plan->code);
        $this->assertSame('sub_abc', $sub->finance_subscription_id);
        $this->assertSame('2027-01-01', $sub->current_period_end->toDateString());

        $this->push($this->envelope('subscription.restricted', $org, ['subscription' => ['status' => 'restricted'] + $fs]))->assertOk();
        $this->assertSame('restricted', $this->sub($org)->status);
        $this->expectQuotaRefusal($org);

        $this->push($this->envelope('subscription.cancelled', $org, ['subscription' => ['status' => 'cancelled'] + $fs]))->assertOk();
        $this->assertSame('canceled', $this->sub($org)->status);
    }

    private function expectQuotaRefusal(Organization $org): void
    {
        try {
            app(Tenant::class)->as($org->id, fn () => app(\App\Services\BillingService::class)->assertQuota('small'));
            $this->fail('A restricted account must not add apps.');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('restricted', $e->extra['limit']);
        } finally {
            app(Tenant::class)->set(null);
        }
    }

    public function test_shadow_records_without_changing_and_test_events_never_apply_when_on(): void
    {
        $this->mode('shadow');
        [, $org, , $app] = $this->customer();
        $this->push($this->envelope('subscription.suspended', $org))->assertOk()->assertJsonPath('status', 'shadowed');
        $this->assertSame('running', Application::allTenants()->find($app->id)->status);
        $this->assertStringContainsString('Would: suspend', FinanceEvent::first()->result);

        $this->mode('on');
        $this->push($this->envelope('subscription.suspended', $org, [], false))->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame('running', Application::allTenants()->find($app->id)->status);
    }

    public function test_unmatched_events_fail_then_dead_letter_and_staff_retry(): void
    {
        $this->mode('on');
        config(['wsfinance.events.max_attempts' => 2]);
        [, $org] = $this->customer();
        $env = $this->envelope('subscription.suspended', $org);
        $env['productAccounts'] = [];
        $env['profile']['id'] = 'bp_nobody';
        $this->push($env)->assertOk()->assertJsonPath('status', 'failed');
        $this->artisan('finance:cutover', ['action' => 'retry'])->assertSuccessful();
        $event = FinanceEvent::firstOrFail();
        $this->assertSame('dead', $event->status);
        $this->assertSame(2, $event->attempts);

        // Staff link the profile in Finance; the next look-up knows it, and the retry applies the dead letter.
        FinanceAccountLink::create(['organization_id' => $org->id, 'profile_id' => 'bp_nobody', 'verification' => 'verified']);
        $staff = $this->staffToken();
        $this->api($staff)->getJson('/api/v1/finance/cutover/events?status=dead')->assertOk()->assertJsonCount(1, 'data');
        $this->api($staff)->postJson('/api/v1/finance/cutover/events/'.$event->id.'/retry')->assertOk()->assertJsonPath('data.status', 'applied');
        $this->api($staff)->postJson('/api/v1/finance/cutover/events/'.$event->id.'/retry')->assertStatus(409);
    }

    public function test_pull_fetches_acknowledges_and_skips_duplicates(): void
    {
        $this->mode('on');
        [, $org, , $app] = $this->customer();
        $e1 = $this->envelope('invoice.issued', $org, ['invoice' => ['id' => 'inv_1']], true, 'evt_aaaaaaaa1');
        $e2 = $this->envelope('subscription.suspended', $org, [], true, 'evt_aaaaaaaa2');
        Http::fake([
            self::API.'/service/events/ack' => Http::response(['cursor' => 'evt_aaaaaaaa2']),
            // Laravel evaluates every stub per request, so the GET pattern must not also match the ack URL.
            self::API.'/service/events?*' => Http::sequence()->push(['items' => [$e1, $e2], 'next' => 'evt_aaaaaaaa2', 'hasMore' => false])->push(['items' => [$e2], 'hasMore' => false]),
        ]);
        $this->artisan('finance:events-pull')->expectsOutputToContain('Pulled 2 new event(s)')->assertSuccessful();
        $this->assertSame('evt_aaaaaaaa2', FinanceBilling::state('events_cursor'));
        $this->assertSame('recorded', FinanceEvent::where('event_id', 'evt_aaaaaaaa1')->value('status'));
        $this->assertSame('suspended', Application::allTenants()->find($app->id)->status);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/service/events/ack') && $r['upTo'] === 'evt_aaaaaaaa2');
        $this->artisan('finance:events-pull')->expectsOutputToContain('1 already held')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'after=evt_aaaaaaaa2'));
    }

    /* ── links ─────────────────────────────────────────────────────────────────────────────────── */

    public function test_links_sync_reads_finance_and_staff_see_status(): void
    {
        $this->mode('shadow');
        [, $org] = $this->customer();
        [, $other] = $this->org();
        Http::fake(function (HttpRequest $r) use ($org) {
            if (str_contains($r->url(), 'accountRef='.$org->id)) {
                return Http::response(['items' => [['id' => 'bp_1', 'kind' => 'business', 'currency' => 'LKR', 'country' => 'LK', 'status' => 'active',
                    'links' => [['product' => 'cloudpanel', 'targetKind' => 'product_account', 'targetRef' => $org->id, 'verification' => 'verified']]]]]);
            }

            return Http::response(['items' => []]);
        });
        $this->artisan('finance:links-sync')->assertSuccessful();
        $this->assertSame('verified', FinanceAccountLink::where('organization_id', $org->id)->value('verification'));
        $this->assertSame('bp_1', FinanceAccountLink::where('organization_id', $org->id)->value('profile_id'));
        $this->assertSame('none', FinanceAccountLink::where('organization_id', $other->id)->value('verification'));
        $rows = collect($this->api($this->staffToken())->getJson('/api/v1/finance/cutover/links')->assertOk()->json('data'))->keyBy('organization_id');
        $this->assertSame('verified', $rows[$org->id]['verification']);
        $this->assertStringContainsString($other->id, $rows[$other->id]['link_url'], 'an unlinked customer gets the link flow');
    }

    /* ── usage feed ────────────────────────────────────────────────────────────────────────────── */

    private function meterHours(Organization $org, int $hours): void
    {
        app(Tenant::class)->set(null);
        $svc = app(InvoiceService::class);
        for ($h = 0; $h < $hours; $h++) {
            Carbon::setTestNow(now()->startOfHour()->subHours($hours - $h));
            $svc->meter();
        }
        Carbon::setTestNow();
    }

    public function test_shadow_usage_posts_to_a_test_mode_finance_under_shadow_ids(): void
    {
        $this->mode('shadow');
        config(['wsfinance.usage.start' => now()->subDays(2)->toIso8601ZuluString()]);
        [, $org] = $this->customer();
        $this->meterHours($org, 3);
        UsageRecord::allTenants()->create(['organization_id' => $org->id, 'metric' => 'app_hours.', 'quantity' => 1, 'period' => now()->toDateString()]);
        config(['wsfinance.usage.empty_size' => 'small']);
        $posted = [];
        Http::fake(function (HttpRequest $r) use (&$posted) {
            if (str_ends_with($r->url(), '/service/whoami')) {
                return Http::response(['clientId' => 'worksuite-cloudpanel', 'livemode' => false]);
            }
            $records = $r['records'];
            $posted = array_merge($posted, $records);
            $results = [];
            foreach ($records as $i => $rec) {
                $results[] = match (true) {
                    $i === 0 => ['index' => $i, 'eventId' => $rec['eventId'], 'status' => 201, 'result' => 'created', 'record' => ['id' => 'usg_'.$i, 'livemode' => false]],
                    $i === 1 => ['index' => $i, 'eventId' => $rec['eventId'], 'status' => 403, 'result' => 'rejected', 'error' => ['code' => 'PROFILE_NOT_LINKED', 'message' => 'link']],
                    $i === 2 => ['index' => $i, 'eventId' => $rec['eventId'], 'status' => 422, 'result' => 'rejected', 'error' => ['code' => 'METER_UNKNOWN', 'message' => 'meter']],
                    default => ['index' => $i, 'eventId' => $rec['eventId'], 'status' => 200, 'result' => 'replayed', 'record' => ['id' => 'usg_'.$i, 'livemode' => false]],
                };
            }

            return Http::response(['results' => $results, 'created' => 1], 207);
        });
        $this->artisan('finance:usage-push')->assertSuccessful();

        $this->assertCount(4, $posted);
        foreach ($posted as $rec) {
            $this->assertStringStartsWith('cp-shadow-usage-', $rec['eventId']);
            $this->assertSame($org->id, $rec['accountRef']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:00:00Z$/', $rec['occurredAt']);
        }
        $this->assertContains('app_hours.small', array_column($posted, 'metric'), 'the empty size suffix is mapped');
        $this->assertSame(['rejected' => 1, 'replayed' => 1, 'sent' => 1, 'waiting' => 1], collect(FinanceUsageSend::pluck('status'))->countBy()->sortKeys()->all());

        // Nothing is resent: sent rows are done, the waiting row waits a day.
        $posted = [];
        $this->artisan('finance:usage-push')->assertSuccessful();
        $this->assertSame([], $posted);
    }

    public function test_shadow_never_posts_to_a_live_finance(): void
    {
        $this->mode('shadow');
        config(['wsfinance.usage.start' => now()->subDays(2)->toIso8601ZuluString()]);
        [, $org] = $this->customer();
        $this->meterHours($org, 1);
        Http::fake([self::API.'/service/whoami' => Http::response(['clientId' => 'worksuite-cloudpanel', 'livemode' => true]), '*' => Http::response([], 500)]);
        $this->artisan('finance:usage-push')->expectsOutputToContain('halted')->assertExitCode(2);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/usage/records'));
        $this->assertNotNull(FinanceBilling::state('shadow_halt'));
    }

    public function test_live_usage_uses_its_own_ids_and_waits_out_a_refused_batch(): void
    {
        $this->mode('on');
        config(['wsfinance.usage.start' => now()->subDays(2)->toIso8601ZuluString()]);
        [, $org] = $this->customer();
        $this->meterHours($org, 2);
        Http::fake([self::API.'/usage/records' => Http::response(['error' => ['code' => 'USAGE_OFF', 'message' => 'off']], 503)]);
        $this->artisan('finance:usage-push')->assertExitCode(1);
        $this->assertSame(2, FinanceUsageSend::where('status', 'pending')->where('mode', 'live')->count());
        $this->assertStringStartsWith('cp-usage-', FinanceUsageSend::first()->event_id);
    }

    /* ── on: plan changes through Finance, Stripe off ─────────────────────────────────────────── */

    public function test_on_plan_change_is_a_finance_order_and_switches_when_paid(): void
    {
        $this->mode('on');
        config(['wsfinance.plan_prices' => ['pro' => 'price_pro_lkr']]);
        [, $org, $token] = $this->customer();
        FinanceAccountLink::create(['organization_id' => $org->id, 'profile_id' => 'bp_1', 'verification' => 'verified']);
        Http::fake([
            self::API.'/service/orders/quote' => Http::response(['quote' => ['quoteHash' => str_repeat('a', 64), 'totalMinor' => 3500]]),
            self::API.'/service/orders' => Http::response(['order' => ['id' => 'ord_1', 'status' => 'open'], 'invoice' => ['id' => 'inv_9', 'number' => 'LZP-2026-000009', 'payUrl' => 'https://finance.test/finance/invoices/inv_9']], 201),
        ]);
        $res = $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertStatus(202);
        $res->assertJsonPath('data.finance_request.order_id', 'ord_1')->assertJsonPath('data.finance_request.pay_url', 'https://finance.test/finance/invoices/inv_9');
        $res->assertJsonPath('data.finance.managed', true)->assertJsonPath('data.finance.pending_plan', 'pro');
        $this->assertSame('small', $this->sub($org)->plan->code, 'unchanged until Finance says paid');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/service/orders') && $r['accountRef'] === $org->id && $r['items'][0]['priceId'] === 'price_pro_lkr' && $r->hasHeader('Idempotency-Key'));

        $this->push($this->envelope('order.paid', $org, ['order' => ['id' => 'ord_1']]))->assertOk()->assertJsonPath('status', 'applied');
        $sub = $this->sub($org);
        $this->assertSame('pro', $sub->plan->code);
        $this->assertNull($sub->finance_order_id);
    }

    public function test_on_needs_a_link_before_ordering(): void
    {
        $this->mode('on');
        [, $org, $token] = $this->customer();
        Http::fake([self::API.'/service/profiles*' => Http::response(['items' => []])]);
        $this->api($token)->postJson('/api/v1/app/billing/plan', ['plan' => 'pro'])->assertStatus(409)
            ->assertJsonPath('error.code', 'finance_profile_not_linked')->assertJsonPath('error.link_url', FinanceBilling::linkUrl($org->id));
    }

    public function test_on_turns_the_panels_own_payments_off(): void
    {
        Storage::fake('local');
        $this->mode('on');
        [, $org, $token] = $this->customer();
        $staff = $this->staffToken();
        $summary = $this->api($token)->getJson('/api/v1/app/billing')->assertOk()->json('data');
        $this->assertSame('finance', $summary['payment_provider']);
        $this->assertSame('https://finance.test/finance', $summary['payment_portal_url']);
        $this->postJson('/api/v1/webhooks/stripe', [])->assertStatus(410)->assertJsonPath('error.code', 'finance_owns_payments');
        $this->postJson('/api/v1/webhooks/paypal', [])->assertStatus(410);
        $this->api($token)->postJson('/api/v1/app/billing/payment-method', ['payment_method_token' => 'pm_card_visa'])->assertStatus(409)->assertJsonPath('error.code', 'billing_moved');
        $this->api($staff)->postJson('/api/v1/finance/invoices', ['organization_id' => $org->id, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_cents' => 100]]])
            ->assertStatus(409)->assertJsonPath('error.code', 'billing_moved');
        app(Tenant::class)->set(null);
        $this->artisan('billing:invoice', ['--org' => $org->id])->expectsOutputToContain('WorkSuite Finance bills')->assertSuccessful();
        $this->assertSame(0, Invoice::allTenants()->count());
        $this->assertSame(['finance'], app(\App\Support\Payments::class)->available());
    }

    /* ── archive and shadow report ─────────────────────────────────────────────────────────────── */

    public function test_archive_renders_pdfs_and_totals_without_writing_the_database(): void
    {
        Storage::fake('local');
        $this->mode('off');
        [, $org] = $this->customer();
        $this->meterHours($org, 5);
        app(Tenant::class)->set(null);
        $this->artisan('billing:invoice', ['--org' => $org->id, '--month' => now()->format('Y-m')])->assertSuccessful();
        $inv = Invoice::allTenants()->firstOrFail();
        $inv->forceFill(['status' => 'open', 'paid_at' => null, 'pdf_path' => null])->saveQuietly();
        $before = $inv->fresh()->toArray();

        $dir = sys_get_temp_dir().'/cp-c9-archive-'.uniqid();
        $this->artisan('finance:cutover', ['action' => 'archive', '--out' => $dir])->expectsOutputToContain('Archived 1 invoice(s)')->assertSuccessful();
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        $this->assertSame('cloudpanel-imported-invoices/1', $manifest['format']);
        $row = $manifest['invoices'][0];
        $this->assertSame($inv->number, $row['number']);
        $this->assertSame($org->id, $row['accountRef']);
        $this->assertSame($inv->amount_cents, $row['totalMinor']);
        $this->assertSame($inv->amount_cents, $row['amountDueMinor']);
        $this->assertSame(1900, $row['taxRateBp']);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($dir.'/'.$row['pdf']['path']));
        $this->assertSame(hash_file('sha256', $dir.'/'.$row['pdf']['path']), $row['pdf']['sha256']);
        $this->assertSame(1, $manifest['summary'][0]['count']);
        $this->assertStringContainsString($inv->number, (string) file_get_contents($dir.'/imported-totals.csv'));
        $this->assertSame($before, $inv->fresh()->toArray(), 'read-only: not even pdf_path is written');
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
    }

    public function test_shadow_report_compares_cloudpanel_invoice_with_finance_rating(): void
    {
        Storage::fake('local');
        $this->mode('shadow');
        config(['wsfinance.usage.start' => '2026-01-01T00:00:00Z', 'billing.tax_rate' => 0.19]);
        [, $org] = $this->customer();
        $month = Carbon::parse('2026-09-01');
        app(Tenant::class)->set(null);
        $svc = app(InvoiceService::class);
        foreach (range(1, 365) as $h) {
            $svc->meter($month->copy()->addHours($h));
        }
        $this->artisan('billing:invoice', ['--org' => $org->id, '--month' => '2026-09'])->assertSuccessful();
        $inv = Invoice::allTenants()->firstOrFail();   // Small plan 500 + half a Standard month 600 = 1100 before tax
        $this->assertSame(1100, $inv->subtotal_cents);
        FinanceAccountLink::create(['organization_id' => $org->id, 'profile_id' => 'bp_1', 'verification' => 'verified']);
        foreach (UsageRecord::allTenants()->where('organization_id', $org->id)->get() as $u) {
            FinanceUsageSend::create(['usage_record_id' => $u->id, 'mode' => 'shadow', 'event_id' => 'cp-shadow-usage-'.$u->id, 'organization_id' => $org->id,
                'metric' => $u->metric, 'quantity' => '1', 'occurred_at' => Carbon::parse($u->period)->setHour(10), 'status' => 'sent']);
        }
        $rating = fn (int $minor) => $this->envelope('usage.rated', $org, ['rating' => ['id' => 'urt_1', 'productCode' => 'cloudpanel', 'meter' => 'cloudpanel.app_hours.standard', 'period' => '2026-09', 'quantity' => '365', 'currency' => 'EUR', 'amountMinor' => $minor, 'status' => 'pending']], false);
        app(FinanceEvents::class)->receive($rating(600), 'push');
        Http::fake([self::API.'/service/subscriptions*' => Http::response(['items' => []]), self::API.'/service/catalog/*' => Http::response(['prices' => [['packageCode' => 'small', 'available' => true, 'unitAmountMinor' => 500, 'currency' => 'EUR', 'priceId' => 'price_s']]])]);

        $report = app(\App\Services\Finance\FinanceShadowReport::class)->build('2026-09');
        $row = collect($report['rows'])->firstWhere('organization_id', $org->id);
        $this->assertSame('match', $row['status'], $row['note']);
        $this->assertSame(1100, $row['finance']['subtotal_minor']);
        $this->assertSame('catalogue', $row['finance']['plan_source']);
        $this->assertTrue($row['hours']['same']);
        $this->assertSame(209, $row['cloudpanel']['tax_minor'], 'shown, never compared (D8)');

        FinanceEvent::query()->delete();
        app(FinanceEvents::class)->receive($rating(650), 'push');
        $this->artisan('finance:cutover', ['action' => 'shadow-report', '--month' => '2026-09'])->assertExitCode(2);
        $this->api($this->staffToken())->getJson('/api/v1/finance/cutover/shadow-report?month=2026-09')->assertOk()->assertJsonPath('data.totals.mismatch', 1);
    }

    /* ── the client ────────────────────────────────────────────────────────────────────────────── */

    public function test_client_credentials_token_is_cached_and_renewed_on_401(): void
    {
        config(['wsfinance.auth.mode' => 'oneauth', 'wsfinance.auth.client_secret' => 's3cret', 'wsfinance.auth.token_url' => 'https://auth.test/oauth/token', 'wsfinance.auth.resource' => 'ws-finance']);
        \Illuminate\Support\Facades\Cache::flush();
        Http::fake([
            'https://auth.test/oauth/token' => Http::sequence()->push(['access_token' => 'tok1', 'expires_in' => 300])->push(['access_token' => 'tok2', 'expires_in' => 300]),
            self::API.'/service/whoami' => Http::sequence()->push(['ok' => 1])->push(['ok' => 2])->push(['error' => ['code' => 'UNAUTHENTICATED']], 401)->push(['ok' => 3]),
        ]);
        $c = app(\App\Services\Finance\FinanceClient::class);
        $c->get('/service/whoami');
        $c->get('/service/whoami');
        $this->assertSame(3, $c->get('/service/whoami')->body['ok']);
        Http::assertSentCount(6);   // 2 tokens + 4 whoami (one refused, then retried with a fresh token)
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://auth.test/oauth/token' && $r['grant_type'] === 'client_credentials'
            && $r['resource'] === 'ws-finance' && str_contains($r['scope'], 'wsc_billing.usage') && $r->hasHeader('Authorization', 'Basic '.base64_encode('worksuite-cloudpanel:s3cret')));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/service/whoami') && $r->hasHeader('Authorization', 'Bearer tok2'));
    }

    /* ── status and verify ─────────────────────────────────────────────────────────────────────── */

    public function test_status_and_verify(): void
    {
        $this->mode('shadow');
        [, $org] = $this->customer();
        Http::fake([self::API.'/service/whoami' => Http::response(['clientId' => 'worksuite-cloudpanel', 'livemode' => false,
            'capabilities' => ['read' => ['cloudpanel'], 'write' => ['cloudpanel'], 'usage' => ['cloudpanel'], 'events' => ['cloudpanel']]])]);
        $this->api($this->staffToken())->getJson('/api/v1/finance/cutover')->assertOk()->assertJsonPath('data.mode', 'shadow')->assertJsonPath('data.finance.events_secret_set', true);
        $this->artisan('finance:cutover', ['action' => 'verify'])->expectsOutputToContain('verify: OK')->assertSuccessful();

        FinanceEvent::create(['event_id' => 'evt_deadletter', 'type' => 'subscription.suspended', 'source' => 'push', 'payload' => [], 'status' => 'dead', 'received_at' => now()]);
        $this->artisan('finance:cutover', ['action' => 'verify'])->assertExitCode(2);
        $this->api($this->member($org, 'owner')[1])->getJson('/api/v1/finance/cutover')->assertForbidden();
    }
}
