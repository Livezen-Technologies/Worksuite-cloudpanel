<?php

namespace App\Services\Finance;

use App\Models\FinanceAccountLink;
use App\Models\FinanceEvent;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\FinanceBilling;
use Illuminate\Support\Facades\DB;

/** status and verify for the C9 runbook (finance:cutover status | verify, Finance → Cut-over). */
class FinanceCutover
{
    public function __construct(private FinanceClient $finance, private FinanceUsageFeed $usage) {}

    public function status(): array
    {
        $auth = (array) config('wsfinance.auth');

        return [
            'mode' => FinanceBilling::mode(),
            'freeze' => FinanceBilling::freeze(),
            'payment_driver' => app(\App\Contracts\PaymentGateway::class)->name(),
            'payment_providers' => app(\App\Support\Payments::class)->available(),
            'finance' => [
                'api_base' => config('wsfinance.api_base'), 'web_url' => config('wsfinance.web_url'), 'product' => config('wsfinance.product'),
                'auth' => $auth['mode'] ?? 'oneauth', 'client_id' => $auth['client_id'] ?? null,
                'credentials_set' => ($auth['mode'] ?? 'oneauth') === 'api_key' ? ($auth['api_key'] ?? '') !== '' : ($auth['client_secret'] ?? '') !== '',
                'events_secret_set' => trim((string) config('wsfinance.events.secret')) !== '',
            ],
            'links' => FinanceAccountLink::query()->select('verification', DB::raw('COUNT(*) as n'))->groupBy('verification')->pluck('n', 'verification')->map(fn ($n) => (int) $n),
            'events' => FinanceEvent::query()->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            'events_cursor' => FinanceBilling::state('events_cursor'),
            'events_pulled_at' => FinanceBilling::state('events_pulled_at'),
            'usage' => $this->usage->stats(),
            'usage_pushed_at' => ['shadow' => FinanceBilling::state('usage_pushed_at_shadow'), 'live' => FinanceBilling::state('usage_pushed_at_live')],
            'usage_start' => ['shadow' => FinanceBilling::state('usage_start_shadow'), 'live' => FinanceBilling::state('usage_start_live')],
            'shadow_halt' => FinanceBilling::state('shadow_halt'),
            'cloudpanel_open_invoices' => $this->openInvoices(),
        ];
    }

    /** CloudPanel invoices still open (O9: re-issue in Finance or write off before the switch). */
    public function openInvoices(): array
    {
        return Invoice::allTenants()->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'invoice'))
            ->whereIn('status', ['open', 'overdue', 'partially_paid', 'failed', 'past_due', 'uncollectible'])
            ->select('currency', DB::raw('COUNT(*) as n'), DB::raw('SUM(amount_cents) as total'))->groupBy('currency')->get()
            ->map(fn ($r) => ['currency' => strtoupper((string) $r->currency), 'count' => (int) $r->n, 'total_minor' => (int) $r->total])->values()->all();
    }

    /**
     * Every check of the runbook's verify step. Returns [ok, checks]; a check is {check, ok, level, detail} where level
     * `warn` never fails the run.
     *
     * @return array{0: bool, 1: list<array<string, mixed>>}
     */
    public function verify(): array
    {
        $mode = FinanceBilling::mode();
        $checks = [];
        $add = function (string $check, bool $ok, string $detail, string $level = 'fail') use (&$checks) {
            $checks[] = ['check' => $check, 'ok' => $ok, 'level' => $ok ? 'ok' : $level, 'detail' => $detail];
        };
        $product = (string) config('wsfinance.product');

        $who = null;
        try {
            $who = $this->finance->get('/service/whoami');
            $caps = (array) ($who->body['capabilities'] ?? []);
            $missing = [];
            foreach (['write' => 'wsc_billing.service', 'read' => 'wsc_billing.service_read', 'usage' => 'wsc_billing.usage', 'events' => 'wsc_billing.events'] as $cap => $scope) {
                if (! in_array($product, (array) ($caps[$cap] ?? []), true)) {
                    $missing[] = $scope;
                }
            }
            $add('finance_client', $who->ok() && $missing === [], $who->ok()
                ? ($missing === [] ? 'Client '.($who->body['clientId'] ?? '?').' may act for '.$product.'.' : 'Not listed for '.$product.': '.implode(', ', $missing).' (Finance .env service lists / OneAuth scopes).')
                : 'whoami: '.$who->summary());
        } catch (FinanceUnavailable $e) {
            $add('finance_client', false, $e->getMessage());
        }
        $live = $who?->body['livemode'] ?? null;
        if ($mode === 'shadow') {
            $add('finance_test_mode', $live === false, $live === false ? 'Finance is in test mode: shadow usage may be posted.' : 'Shadow needs a test-mode Finance that reports livemode (ws_finance 0.13.1+); it says '.var_export($live, true).'.');
            $halt = FinanceBilling::state('shadow_halt');
            $add('shadow_feed', ! $halt, $halt ? 'Halted: '.($halt['reason'] ?? '') : 'Running.');
        } elseif ($mode === 'on') {
            $add('finance_live_mode', $live === true, $live === true ? 'Finance is live.' : 'Finance does not say it is live: usage is stored as test records and never billed.', 'warn');
        }
        if ($mode !== 'off') {
            $add('events_secret', trim((string) config('wsfinance.events.secret')) !== '', 'FINANCE_EVENTS_SECRET '.(trim((string) config('wsfinance.events.secret')) !== '' ? 'is set.' : 'is missing (push events answer 503; pull still works).'), 'warn');
        }

        // Paying customers must be linked (and, once on, subscribed in Finance on the same plan).
        $subs = Subscription::withoutGlobalScopes()->with('plan')->whereIn('status', ['active', 'trialing', 'past_due', 'restricted'])->get()
            ->filter(fn ($s) => ($s->plan?->price_cents ?? 0) > 0)->unique('organization_id');
        $links = FinanceAccountLink::whereIn('organization_id', $subs->pluck('organization_id'))->get()->keyBy('organization_id');
        $unlinked = $subs->filter(fn ($s) => ($links[$s->organization_id]->verification ?? 'none') !== 'verified');
        $add('links_verified', $unlinked->isEmpty(), $unlinked->isEmpty()
            ? $subs->count().' paying organisation(s), all linked and verified.'
            : $unlinked->count().' of '.$subs->count().' paying organisation(s) not linked + verified: '.$unlinked->pluck('organization_id')->take(10)->implode(', '), $mode === 'on' ? 'fail' : 'warn');
        if ($mode === 'on') {
            $bad = [];
            foreach ($subs as $s) {
                $pid = $links[$s->organization_id]->profile_id ?? null;
                if (! $s->finance_subscription_id || ! $pid) {
                    $bad[] = $s->organization_id.' (no Finance subscription)';
                    continue;
                }
                $res = rescue(fn () => $this->finance->get('/service/subscriptions/'.rawurlencode($s->finance_subscription_id)), null, report: false);
                $fs = (array) ($res?->body ?? []);
                $fs = (array) ($fs['subscription'] ?? $fs);
                if (! $res?->ok() || ($fs['packageCode'] ?? null) !== $s->plan?->code) {
                    $bad[] = $s->organization_id.' (Finance '.($fs['packageCode'] ?? '?').' vs '.$s->plan?->code.')';
                }
            }
            $add('subscriptions_match', $bad === [], $bad === [] ? 'Every paying organisation has the same plan in Finance.' : implode('; ', array_slice($bad, 0, 10)));
            $open = $this->openInvoices();
            $add('cloudpanel_open_invoices', $open === [], $open === [] ? 'No open CloudPanel invoices.' : 'Open CloudPanel invoices remain (O9: re-issue in Finance or write off): '.json_encode($open), 'warn');
            $add('payments_off', app(\App\Contracts\PaymentGateway::class)->name() === 'finance', 'Payment driver: '.app(\App\Contracts\PaymentGateway::class)->name().' (Stripe/PayPal webhooks answer 410).');
        }

        // Usage feed and events.
        $feedMode = FinanceUsageFeed::currentMode();
        if ($feedMode !== null) {
            $stats = $this->usage->stats()[$feedMode] ?? [];
            $stuck = (int) ($stats['rejected'] ?? 0) + (int) ($stats['conflict'] ?? 0);
            $old = \App\Models\FinanceUsageSend::where('mode', $feedMode)->where('status', 'pending')->where('created_at', '<', now()->subHours(2))->count();
            $add('usage_feed', $stuck === 0 && $old === 0, sprintf('%s: %s; %d pending for over 2 h.', $feedMode, json_encode($stats), $old));
            $add('usage_late', (int) ($stats['late'] ?? 0) === 0, ((int) ($stats['late'] ?? 0)).' row(s) missed the late window (report them to WorkSuite billing).', 'warn');
        }
        $dead = FinanceEvent::where('status', 'dead')->count();
        $failed = FinanceEvent::where('status', 'failed')->count();
        $add('events_dead_letters', $dead === 0, $dead.' dead letter(s), '.$failed.' failed event(s) waiting for a retry.');

        $ok = collect($checks)->every(fn ($c) => $c['ok'] || $c['level'] === 'warn');

        return [$ok, $checks];
    }
}
