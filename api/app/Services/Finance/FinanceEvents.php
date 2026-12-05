<?php

namespace App\Services\Finance;

use App\Models\FinanceEvent;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\AuditLogger;
use App\Services\CustomerSuspension;
use App\Support\FinanceBilling;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * WorkSuite Finance events → CloudPanel entitlements (C9; ws_finance MIGRATION-INTEGRATION "Events to apps").
 *
 * Two ways in, one envelope: the signed push (POST /api/v1/webhooks/finance, X-WS-Signature t=,v1= HMAC-SHA256 of
 * "t.<raw body>") and the pull fallback (GET /v1/service/events?after= + POST /v1/service/events/ack). Every event is
 * stored once per id (finance_events.event_id UNIQUE): a retry, a staff replay or the same event arriving by both paths
 * is a duplicate and changes nothing.
 *
 * What an event does (FINANCE_BILLING=on, live-mode events only unless FINANCE_EVENTS_APPLY_TEST):
 *   order.paid                         the plan the order was for (CloudPanel placed it) becomes the organisation's plan
 *   order.cancelled                    the plan change it carried is dropped
 *   subscription.activated/.renewed/.changed   plan = the subscription's package, status and period copied
 *   subscription.past_due              status past_due (a notice; nothing is blocked yet)
 *   subscription.restricted            status restricted: no new apps, no resizes up (BillingService::assertQuota)
 *   subscription.suspended             the CUS-2 suspension switch (apps show the suspended page)
 *   subscription.reactivated           reactivated (only a suspension Finance made is lifted by Finance)
 *   subscription.cancelled             status canceled with the period end: the expired page after the grace days
 *   everything else (invoice.*, payment.*, usage.*, …)  recorded for staff and the shadow report, nothing changes
 *
 * shadow: the same mapping is worked out and written to `result`, but nothing is changed (status `shadowed`).
 * A failure is retried by finance:cutover retry (scheduled); after FINANCE_EVENTS_MAX_ATTEMPTS it is a dead letter.
 */
class FinanceEvents
{
    private const ENTITLEMENT = [
        'order.paid', 'order.cancelled', 'subscription.activated', 'subscription.renewed', 'subscription.changed',
        'subscription.past_due', 'subscription.restricted', 'subscription.suspended', 'subscription.reactivated', 'subscription.cancelled',
    ];

    public function __construct(private FinanceClient $finance, private FinanceLinks $links) {}

    /** Check X-WS-Signature against every configured secret (a rotation lists two). */
    public static function verify(string $raw, string $header, ?int $now = null): bool
    {
        $secrets = array_values(array_filter(array_map('trim', explode(',', (string) config('wsfinance.events.secret')))));
        if ($secrets === [] || ! preg_match('/(?:^|,)\s*t=(\d+)/', $header, $t)) {
            return false;
        }
        preg_match_all('/(?:^|,)\s*v1=([0-9a-f]{64})/', $header, $sigs);
        if (abs(($now ?? time()) - (int) $t[1]) > (int) config('wsfinance.events.tolerance', 300)) {
            return false;
        }
        foreach ($secrets as $secret) {
            $want = hash_hmac('sha256', $t[1].'.'.$raw, $secret);
            foreach ($sigs[1] as $sig) {
                if (hash_equals($want, $sig)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Store an envelope (once) and process it. Returns [event row, duplicate?].
     *
     * @param array<string, mixed> $env
     */
    public function receive(array $env, string $source): array
    {
        $id = (string) ($env['id'] ?? '');
        $type = (string) ($env['type'] ?? '');
        if (! preg_match('/^evt_[A-Za-z0-9]{6,60}$/', $id) || $type === '') {
            throw new \InvalidArgumentException('Not a Finance event envelope (id evt_…, type).');
        }
        if ($existing = FinanceEvent::where('event_id', $id)->first()) {
            return [$existing, true];
        }
        try {
            $event = FinanceEvent::create([
                'event_id' => $id, 'type' => mb_substr($type, 0, 60), 'source' => $source, 'livemode' => (bool) ($env['livemode'] ?? false),
                'payload' => $env, 'status' => 'received', 'received_at' => now(),
            ]);
        } catch (QueryException $e) {
            // The same event arriving at once by push and pull: the other one won.
            if ($existing = FinanceEvent::where('event_id', $id)->first()) {
                return [$existing, true];
            }
            throw $e;
        }
        $this->process($event);

        return [$event->fresh(), false];
    }

    /** Work out (and, when on, apply) what one stored event means. Never throws: a failure is recorded. */
    public function process(FinanceEvent $event): FinanceEvent
    {
        $env = (array) $event->payload;
        $event->attempts++;
        try {
            [$status, $result, $orgId] = $this->handle($env, (string) $event->type, (bool) $event->livemode);
            $event->fill(['status' => $status, 'result' => mb_substr($result, 0, 300), 'organization_id' => $orgId, 'last_error' => null, 'processed_at' => now()]);
        } catch (\Throwable $e) {
            $dead = $event->attempts >= max(1, (int) config('wsfinance.events.max_attempts', 8));
            $event->fill(['status' => $dead ? 'dead' : 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 500), 'processed_at' => now()]);
            if ($dead) {
                report($e);
            }
        }
        $event->save();

        return $event;
    }

    /** @return array{0: string, 1: string, 2: ?string} status, result, organisation id */
    private function handle(array $env, string $type, bool $live): array
    {
        if (! in_array($type, self::ENTITLEMENT, true)) {
            $this->links->fromEvent($env);

            return ['recorded', 'Recorded (no entitlement change for '.$type.').', $this->links->organizationFor($env)];
        }
        $product = (string) config('wsfinance.product');
        $products = (array) ($env['products'] ?? []);
        if ($products !== [] && ! in_array($product, $products, true)) {
            return ['ignored', 'Not about '.$product.'.', null];
        }
        $orgId = $this->links->organizationFor($env);
        if ($orgId === null) {
            throw new \RuntimeException('No single CloudPanel organisation matches this event (its productAccounts, subscription and order ids name none or several). Link the profile in Finance, then retry.');
        }
        $org = Organization::findOrFail($orgId);
        $apply = FinanceBilling::on() && ($live || (bool) config('wsfinance.events.apply_test', false));
        $plan = $this->plan($org, $type, $env);
        if (! $apply) {
            $why = FinanceBilling::on() ? 'test-mode event, not applied' : 'shadow, not applied';

            return [FinanceBilling::on() ? 'ignored' : 'shadowed', 'Would: '.$plan['describe'].' ('.$why.').', $orgId];
        }
        ($plan['run'])();
        app(AuditLogger::class)->log('finance.event', 'organizations', $org->id, ['event' => $env['id'] ?? null, 'type' => $type, 'did' => $plan['describe']], $org->id);

        return ['applied', $plan['describe'], $orgId];
    }

    /**
     * What an entitlement event does to $org: a description and the closure that does it.
     *
     * @return array{describe: string, run: \Closure}
     */
    private function plan(Organization $org, string $type, array $env): array
    {
        $sub = Subscription::withoutGlobalScopes()->where('organization_id', $org->id)->latest()->first();
        $fs = (array) ($env['data']['subscription'] ?? []);
        $noop = fn () => null;
        if ($fs !== [] && ($fs['productCode'] ?? config('wsfinance.product')) !== config('wsfinance.product')) {
            return ['describe' => 'nothing (another product\'s subscription)', 'run' => $noop];
        }

        switch ($type) {
            case 'order.paid':
            case 'order.cancelled':
                $orderId = (string) ($env['data']['order']['id'] ?? '');
                if (! $sub || $orderId === '' || $sub->finance_order_id !== $orderId) {
                    return ['describe' => 'nothing (not an order this panel placed)', 'run' => $noop];
                }
                if ($type === 'order.cancelled') {
                    return ['describe' => 'drop the plan change to '.$sub->finance_order_plan, 'run' => fn () => $sub->forceFill(['finance_order_id' => null, 'finance_order_plan' => null])->save()];
                }
                $target = Plan::where('code', (string) $sub->finance_order_plan)->first() ?? throw new \RuntimeException('The order was for plan '.$sub->finance_order_plan.', which CloudPanel no longer has.');

                return ['describe' => 'plan '.$target->code.' (order '.$orderId.' paid)', 'run' => function () use ($sub, $target, $org) {
                    $sub->forceFill(['plan_id' => $target->id, 'finance_order_id' => null, 'finance_order_plan' => null,
                        'status' => in_array($sub->status, ['suspended', 'restricted'], true) ? $sub->status : 'active'])->save();
                    $this->unsuspendIfFinance($org);
                }];

            case 'subscription.activated':
            case 'subscription.renewed':
            case 'subscription.changed':
            case 'subscription.reactivated':
                $code = (string) ($fs['packageCode'] ?? '');
                $target = $code === '' ? null : (Plan::where('code', $code)->first() ?? throw new \RuntimeException('Finance\'s package '.$code.' has no CloudPanel plan with that code.'));
                $status = match ((string) ($fs['status'] ?? 'active')) {
                    'trialing' => 'trialing', 'past_due' => 'past_due', 'restricted' => 'restricted', 'suspended' => 'suspended', 'cancelled' => 'canceled',
                    default => 'active',
                };

                return ['describe' => trim(($target ? 'plan '.$target->code.', ' : '').'status '.$status.($type === 'subscription.reactivated' ? ', reactivate' : '')), 'run' => function () use ($org, $sub, $target, $fs, $status) {
                    $sub ??= new Subscription(['organization_id' => $org->id]);
                    $sub->forceFill(array_filter([
                        'plan_id' => $target?->id ?? $sub->plan_id,
                        'finance_subscription_id' => isset($fs['id']) ? (string) $fs['id'] : $sub->finance_subscription_id,
                        'current_period_start' => self::time($fs['currentPeriodStart'] ?? null) ?? $sub->current_period_start,
                        'current_period_end' => self::time($fs['currentPeriodEnd'] ?? null) ?? $sub->current_period_end,
                    ], fn ($v) => $v !== null) + ['status' => $status])->save();
                    if ($status === 'active' || $status === 'trialing') {
                        $this->unsuspendIfFinance($org);
                    }
                }];

            case 'subscription.past_due':
            case 'subscription.restricted':
                $status = $type === 'subscription.past_due' ? 'past_due' : 'restricted';

                return ['describe' => 'status '.$status, 'run' => function () use ($org, $sub, $status) {
                    if ($sub && $sub->status !== 'suspended') {
                        $sub->forceFill(['status' => $status])->save();
                    }
                }];

            case 'subscription.suspended':
                return ['describe' => 'suspend the organisation\'s apps', 'run' => function () use ($org) {
                    if (! app(CustomerSuspension::class)->suspended($org)) {
                        app(CustomerSuspension::class)->suspend($org, 'Unpaid: suspended by WorkSuite Finance', 'finance', 'finance');
                    }
                }];

            case 'subscription.cancelled':
                $end = self::time($fs['currentPeriodEnd'] ?? null) ?? now();

                return ['describe' => 'status canceled, ends '.$end->toDateString(), 'run' => function () use ($sub, $end) {
                    $sub?->forceFill(['status' => 'canceled', 'current_period_end' => $end, 'cancelled_at' => now()])->save();
                }];
        }

        return ['describe' => 'nothing', 'run' => $noop];
    }

    /** Lift a suspension only Finance made; a staff suspension stays until staff lift it. */
    private function unsuspendIfFinance(Organization $org): void
    {
        $org->refresh();
        if ((($org->settings ?? [])['suspension']['source'] ?? null) === 'finance') {
            app(CustomerSuspension::class)->reactivate($org, 'finance');
        }
    }

    private static function time(mixed $v): ?Carbon
    {
        return is_string($v) && $v !== '' ? rescue(fn () => Carbon::parse($v)->utc(), null, report: false) : null;
    }

    /** The pull fallback: fetch events after the cursor, store and process them, acknowledge. Returns counts. */
    public function pull(int $maxPages = 10): array
    {
        $counts = ['received' => 0, 'duplicates' => 0, 'pages' => 0];
        $cursor = FinanceBilling::state('events_cursor');
        for ($page = 0; $page < $maxPages; $page++) {
            $query = ['limit' => (int) config('wsfinance.events.pull_page', 100)] + (is_string($cursor) && $cursor !== '' ? ['after' => $cursor] : []);
            $res = $this->finance->get('/service/events', $query)->orFail('Event pull');
            $counts['pages']++;
            $last = null;
            foreach ((array) ($res->body['items'] ?? []) as $env) {
                [, $dup] = $this->receive((array) $env, 'pull');
                $counts[$dup ? 'duplicates' : 'received']++;
                $last = (string) ($env['id'] ?? $last);
            }
            if ($last !== null) {
                $this->finance->post('/service/events/ack', ['upTo' => $last])->orFail('Event ack');
                $cursor = $last;
                FinanceBilling::putState('events_cursor', $cursor);
            }
            if (! ($res->body['hasMore'] ?? false) || $last === null) {
                break;
            }
        }
        FinanceBilling::putState('events_pulled_at', now()->toIso8601ZuluString());

        return $counts;
    }

    /** Re-process failed events (not dead letters). Returns [retried, now ok]. */
    public function retryFailed(): array
    {
        $retried = $ok = 0;
        foreach (FinanceEvent::where('status', 'failed')->orderBy('id')->limit(200)->get() as $event) {
            $retried++;
            if (! in_array($this->process($event)->status, ['failed', 'dead'], true)) {
                $ok++;
            }
        }

        return [$retried, $ok];
    }

    /** A staff retry of one event (a dead letter gets a fresh attempt budget). */
    public function retry(FinanceEvent $event): FinanceEvent
    {
        if (in_array($event->status, ['dead', 'failed'], true)) {
            $event->attempts = 0;
        }

        return $this->process($event);
    }
}
