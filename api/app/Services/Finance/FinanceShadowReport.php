<?php

namespace App\Services\Finance;

use App\Models\FinanceAccountLink;
use App\Models\FinanceEvent;
use App\Models\FinanceUsageSend;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\UsageRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The shadow cycle's comparison (C9): per organisation, CloudPanel's own invoice for a month against what WorkSuite
 * Finance would bill — its rated usage (usage.rated events of the shadow records) plus the plan fee (the Finance
 * subscription's amount, or the catalogue price of the plan while no Finance subscription exists).
 *
 * Amounts are compared before tax: decision D8 drops CloudPanel's 19 % VAT for Finance's tax rules, so CloudPanel's tax
 * is shown, never compared. Quantities are compared too: CloudPanel's metered hours vs the hours Finance accepted
 * (finance_usage_sends sent/replayed). A row is `match` within FINANCE_SHADOW_TOLERANCE_MINOR.
 *
 * Known rating difference (documented in docs/finance-cutover.md §6): CloudPanel caps each app's hours at one plan
 * price a month (730 h); Finance rates the summed hours of a meter, so a 31-day month (744 h) of one app rates 14 h more
 * unless the meter's price tiers absorb it.
 */
class FinanceShadowReport
{
    public function __construct(private FinanceClient $finance) {}

    /** @return array{month: string, rows: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function build(string $month, bool $online = true, ?string $mode = 'shadow'): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->utc()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $tol = (int) config('wsfinance.shadow.tolerance_minor', 0);
        $links = FinanceAccountLink::all()->keyBy('organization_id');
        $prices = $online ? $this->cataloguePrices() : [];
        $rows = [];
        $totals = ['organizations' => 0, 'match' => 0, 'mismatch' => 0, 'incomplete' => 0];

        foreach (Organization::query()->orderBy('name')->get(['id', 'name']) as $org) {
            $inv = Invoice::allTenants()->where('organization_id', $org->id)->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'invoice'))
                ->whereDate('period_start', $start->toDateString())->first();
            $cpHours = UsageRecord::allTenants()->where('organization_id', $org->id)->whereBetween('period', [$start->toDateString(), $end->toDateString()])
                ->where(fn ($w) => $w->where('metric', 'like', 'app_hours.%')->orWhere('metric', 'like', 'replica_hours.%'))
                ->select('metric', DB::raw('SUM(quantity) as q'))->groupBy('metric')->pluck('q', 'metric')->map(fn ($q) => round((float) $q, 6))->all();
            $finHours = FinanceUsageSend::where('organization_id', $org->id)->where('mode', $mode)->whereIn('status', ['sent', 'replayed'])
                ->whereBetween('occurred_at', [$start, $end])->get(['metric', 'quantity'])
                ->groupBy('metric')->map(fn ($g) => round($g->sum(fn ($s) => (float) $s->quantity), 6))->all();
            if (! $inv && $cpHours === [] && $finHours === []) {
                continue;
            }
            $totals['organizations']++;
            $lines = collect($inv?->line_items ?? []);
            $cp = [
                'invoice' => $inv?->number, 'currency' => $inv ? strtoupper((string) $inv->currency) : null,
                'plan_minor' => (int) $lines->where('kind', 'plan')->sum('amount_cents'),
                'usage_minor' => (int) $lines->whereIn('kind', ['app', 'copies'])->sum('amount_cents'),
                'discount_minor' => (int) ($inv?->discount_cents ?? 0),
                'subtotal_minor' => (int) ($inv?->subtotal_cents ?? 0), 'tax_minor' => (int) ($inv?->tax_cents ?? 0), 'total_minor' => (int) ($inv?->amount_cents ?? 0),
            ];
            $link = $links[$org->id] ?? null;
            $rated = $this->rated($org->id, $month);
            $planFee = $this->planFee($org, $link, $prices, $online);
            $fin = [
                'profile_id' => $link?->profile_id, 'link' => $link?->verification ?? 'none',
                'currency' => $rated['currency'] ?? $planFee['currency'] ?? $link?->currency,
                'plan_minor' => $planFee['minor'], 'plan_source' => $planFee['source'],
                'usage_minor' => $rated['minor'], 'ratings' => $rated['count'], 'ratings_blocked' => $rated['blocked'],
            ];
            $fin['subtotal_minor'] = $fin['plan_minor'] === null ? null : $fin['plan_minor'] + $fin['usage_minor'];
            $quantityOk = $this->sameHours($cpHours, $finHours);
            [$status, $note] = match (true) {
                ! $inv => ['incomplete', 'CloudPanel has not invoiced this month yet (billing:invoice runs on the 1st).'],
                ! $link?->profile_id => ['incomplete', 'Not linked to a Finance profile.'],
                $finHours === [] && $cpHours !== [] => ['incomplete', 'No usage accepted by Finance for this month.'],
                $rated['count'] === 0 && $cpHours !== [] => ['incomplete', 'Finance has not rated this month yet (it closes 72 h after month end).'],
                $fin['plan_minor'] === null => ['incomplete', 'No Finance plan price or subscription for '.($planFee['plan'] ?? 'the plan').'.'],
                $fin['currency'] !== null && $cp['currency'] !== null && $fin['currency'] !== $cp['currency'] => ['mismatch', 'Currency differs: CloudPanel '.$cp['currency'].', Finance '.$fin['currency'].'.'],
                ! $quantityOk => ['mismatch', 'Metered hours differ.'],
                abs((int) $fin['subtotal_minor'] - $cp['subtotal_minor']) <= $tol => ['match', ''],
                $cp['discount_minor'] > 0 && abs((int) $fin['subtotal_minor'] - $cp['subtotal_minor'] - $cp['discount_minor']) <= $tol
                    => ['mismatch', 'The difference is CloudPanel\'s customer-group discount: Finance needs a price agreement or promo for this customer.'],
                default => ['mismatch', 'Before-tax amounts differ by '.((int) $fin['subtotal_minor'] - $cp['subtotal_minor']).' minor units.'],
            };
            $totals[$status]++;
            $rows[] = ['organization_id' => $org->id, 'name' => $org->name, 'status' => $status, 'note' => $note,
                'cloudpanel' => $cp, 'finance' => $fin, 'hours' => ['cloudpanel' => $cpHours, 'finance' => $finHours, 'same' => $quantityOk],
                'difference_minor' => $fin['subtotal_minor'] === null || ! $inv ? null : (int) $fin['subtotal_minor'] - $cp['subtotal_minor']];
        }

        return ['month' => $month, 'mode' => $mode, 'tolerance_minor' => $tol, 'rows' => $rows, 'totals' => $totals, 'generated_at' => now()->toIso8601ZuluString()];
    }

    /** Sum of the month's usage.rated events for the organisation. */
    private function rated(string $orgId, string $month): array
    {
        $out = ['minor' => 0, 'count' => 0, 'blocked' => 0, 'currency' => null];
        foreach (FinanceEvent::where('type', 'usage.rated')->where('organization_id', $orgId)->get() as $e) {
            $r = (array) ($e->payload['data']['rating'] ?? []);
            if (($r['productCode'] ?? config('wsfinance.product')) !== config('wsfinance.product') || substr((string) ($r['period'] ?? ''), 0, 7) !== $month) {
                continue;
            }
            $out['count']++;
            $out['minor'] += (int) ($r['amountMinor'] ?? 0);
            $out['currency'] ??= isset($r['currency']) ? strtoupper((string) $r['currency']) : null;
            if (($r['status'] ?? '') === 'blocked') {
                $out['blocked']++;
            }
        }

        return $out;
    }

    /** The plan fee Finance would charge: its subscription, else the catalogue price of the org's plan. */
    private function planFee(Organization $org, ?FinanceAccountLink $link, array $prices, bool $online): array
    {
        $sub = Subscription::withoutGlobalScopes()->with('plan')->where('organization_id', $org->id)->latest()->first();
        $code = $sub?->plan?->code;
        if ($online && $link?->profile_id) {
            $res = rescue(fn () => $this->finance->get('/service/subscriptions', ['profileId' => $link->profile_id, 'status' => 'active']), null, report: false);
            foreach ((array) ($res?->body['items'] ?? []) as $s) {
                if (($s['productCode'] ?? null) === config('wsfinance.product')) {
                    return ['minor' => (int) ($s['amountMinor'] ?? 0), 'currency' => strtoupper((string) ($s['currency'] ?? '')), 'source' => 'subscription', 'plan' => $code];
                }
            }
        }
        if ($code !== null && isset($prices[$code])) {
            return ['minor' => $prices[$code]['minor'], 'currency' => $prices[$code]['currency'], 'source' => 'catalogue', 'plan' => $code];
        }

        return ['minor' => null, 'currency' => null, 'source' => null, 'plan' => $code];
    }

    /** package code => [minor, currency] from Finance's catalogue for the default country. */
    private function cataloguePrices(): array
    {
        $res = rescue(fn () => $this->finance->get('/service/catalog/'.rawurlencode((string) config('wsfinance.product')).'/prices', ['country' => config('wsfinance.default_country')]), null, report: false);
        $out = [];
        foreach ((array) ($res?->body['prices'] ?? []) as $p) {
            if (($p['available'] ?? false) && isset($p['packageCode']) && ! isset($out[$p['packageCode']])) {
                $out[$p['packageCode']] = ['minor' => (int) $p['unitAmountMinor'], 'currency' => strtoupper((string) ($p['currency'] ?? ''))];
            }
        }
        return $out;
    }

    /** CloudPanel hours vs the hours Finance accepted, metric by metric (the empty size suffix mapped as the feed maps it). */
    private function sameHours(array $cp, array $fin): bool
    {
        $mapped = [];
        foreach ($cp as $metric => $q) {
            $m = FinanceUsageFeed::metric((string) $metric);
            $mapped[$m] = round(($mapped[$m] ?? 0) + $q, 6);
        }
        ksort($mapped);
        ksort($fin);

        return $mapped == $fin;
    }

    /** CSV of the report (one row per organisation). */
    public static function csv(array $report): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['organization_id', 'name', 'status', 'cp_invoice', 'cp_currency', 'cp_plan_minor', 'cp_usage_minor', 'cp_discount_minor', 'cp_subtotal_minor', 'cp_tax_minor',
            'fin_profile', 'fin_link', 'fin_currency', 'fin_plan_minor', 'fin_plan_source', 'fin_usage_minor', 'fin_ratings', 'fin_subtotal_minor', 'difference_minor', 'hours_same', 'note'], escape: '');
        foreach ($report['rows'] as $r) {
            $c = $r['cloudpanel'];
            $f = $r['finance'];
            fputcsv($h, [$r['organization_id'], self::cell((string) $r['name']), $r['status'], $c['invoice'], $c['currency'], $c['plan_minor'], $c['usage_minor'], $c['discount_minor'], $c['subtotal_minor'], $c['tax_minor'],
                $f['profile_id'], $f['link'], $f['currency'], $f['plan_minor'], $f['plan_source'], $f['usage_minor'], $f['ratings'], $f['subtotal_minor'], $r['difference_minor'], $r['hours']['same'] ? 'yes' : 'no', $r['note']], escape: '');
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }

    /** A spreadsheet must not run a customer-typed name as a formula. */
    private static function cell(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }
}
