<?php

namespace App\Services\Finance;

use App\Models\FinanceAccountLink;
use App\Models\Organization;
use App\Models\Subscription;

/**
 * Profile ↔ organisation links (C9). The customer — an owner or billing manager of a WorkSuite Finance billing
 * profile — bills CloudPanel to that profile in Finance (Billing profiles → Products, product `cloudpanel`, target =
 * the organisation's UUID); WorkSuite billing staff verify the link there. CloudPanel never creates or verifies a link:
 * it reads it (GET /v1/service/profiles?accountRef=, ws_finance 0.15.0 C6 companion) and learns changes from every
 * event's productAccounts. Staff see the result on Finance → Cut-over.
 */
class FinanceLinks
{
    public function __construct(private FinanceClient $finance) {}

    /** Re-read the link of every organisation (or one). Returns counts per verification. */
    public function sync(?string $organizationId = null): array
    {
        $counts = ['verified' => 0, 'unverified' => 0, 'none' => 0, 'ambiguous' => 0, 'error' => 0];
        $orgs = Organization::query()->when($organizationId, fn ($q) => $q->whereKey($organizationId))->orderBy('created_at')->get(['id']);
        foreach ($orgs as $org) {
            $link = FinanceAccountLink::firstOrNew(['organization_id' => $org->id]);
            try {
                $res = $this->finance->get('/service/profiles', ['accountRef' => $org->id])->orFail('Profile look-up');
                $this->apply($link, $org->id, (array) ($res->body['items'] ?? []));
                $link->last_error = null;
            } catch (FinanceRefused|FinanceUnavailable $e) {
                $link->last_error = mb_substr($e->getMessage(), 0, 300);
                $counts['error']++;
            }
            $link->checked_at = now();
            $link->save();
            if ($link->last_error === null) {
                $counts[$link->verification] = ($counts[$link->verification] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @param list<array<string, mixed>> $profiles the /service/profiles items */
    private function apply(FinanceAccountLink $link, string $orgId, array $profiles): void
    {
        $product = (string) config('wsfinance.product');
        $hits = [];
        foreach ($profiles as $p) {
            foreach ((array) ($p['links'] ?? []) as $l) {
                if (($l['product'] ?? null) === $product && (string) ($l['targetRef'] ?? '') === $orgId) {
                    $hits[] = ['profile' => $p, 'verification' => (string) ($l['verification'] ?? 'unverified')];
                }
            }
        }
        if ($hits === []) {
            $link->fill(['profile_id' => null, 'verification' => 'none', 'profile_status' => null, 'currency' => null]);

            return;
        }
        if (count($hits) > 1) {
            // Finance keeps one active link per target; two would be a Finance-side error staff must clear there.
            $link->fill(['profile_id' => null, 'verification' => 'ambiguous', 'profile_status' => null, 'currency' => null]);

            return;
        }
        $h = $hits[0];
        $link->fill([
            'profile_id' => (string) ($h['profile']['id'] ?? ''), 'verification' => $h['verification'] === 'verified' ? 'verified' : 'unverified',
            'profile_status' => isset($h['profile']['status']) ? (string) $h['profile']['status'] : null,
            'currency' => isset($h['profile']['currency']) ? strtoupper((string) $h['profile']['currency']) : null,
        ]);
    }

    /** Learn the link from an event envelope (profile + productAccounts). Returns the organisation ids it names. */
    public function fromEvent(array $env): array
    {
        $product = (string) config('wsfinance.product');
        $profileId = (string) ($env['profile']['id'] ?? '');
        $ids = [];
        foreach ((array) ($env['productAccounts'] ?? []) as $a) {
            if (($a['product'] ?? null) !== $product || ! is_string($a['ref'] ?? null)) {
                continue;
            }
            if (! Organization::whereKey($a['ref'])->exists()) {
                continue;
            }
            $ids[] = $a['ref'];
            if ($profileId !== '') {
                $link = FinanceAccountLink::firstOrNew(['organization_id' => $a['ref']]);
                $link->fill(['profile_id' => $profileId, 'checked_at' => now()]);
                if (isset($a['verification'])) {
                    $link->verification = $a['verification'] === 'verified' ? 'verified' : 'unverified';
                } elseif (! in_array($link->verification, ['verified', 'unverified'], true)) {
                    $link->verification = 'unverified';
                }
                $link->save();
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The one organisation an event is about, or null when it cannot be told (then the event is a dead letter for
     * staff). A profile may pay for several organisations; the subscription or order id then decides.
     */
    public function organizationFor(array $env): ?string
    {
        $ids = $this->fromEvent($env);
        $subId = (string) ($env['data']['subscription']['id'] ?? $env['data']['invoice']['subscriptionId'] ?? '');
        $orderId = (string) ($env['data']['order']['id'] ?? $env['data']['invoice']['orderId'] ?? '');
        foreach (['finance_subscription_id' => $subId, 'finance_order_id' => $orderId] as $col => $val) {
            if ($val === '') {
                continue;
            }
            $orgs = Subscription::withoutGlobalScopes()->where($col, $val)->pluck('organization_id')->unique()->values();
            if ($orgs->count() === 1) {
                return (string) $orgs->first();
            }
        }
        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === [] && ($profileId = (string) ($env['profile']['id'] ?? '')) !== '') {
            $orgs = FinanceAccountLink::where('profile_id', $profileId)->pluck('organization_id');

            return $orgs->count() === 1 ? (string) $orgs->first() : null;
        }

        return null;
    }

    /** Staff view: every organisation with its link, plan and subscription state. */
    public function overview(): array
    {
        $links = FinanceAccountLink::all()->keyBy('organization_id');

        return Organization::query()->orderBy('name')->get(['id', 'name', 'status'])->map(function (Organization $org) use ($links) {
            $l = $links[$org->id] ?? null;
            $sub = Subscription::withoutGlobalScopes()->with('plan')->where('organization_id', $org->id)->latest()->first();

            return [
                'organization_id' => $org->id, 'name' => $org->name, 'status' => $org->status,
                'plan' => $sub?->plan?->code, 'subscription_status' => $sub?->status,
                'finance_subscription_id' => $sub?->finance_subscription_id, 'finance_order_id' => $sub?->finance_order_id,
                'profile_id' => $l?->profile_id, 'verification' => $l?->verification ?? 'unknown', 'profile_status' => $l?->profile_status,
                'currency' => $l?->currency, 'checked_at' => $l?->checked_at?->toIso8601ZuluString(), 'last_error' => $l?->last_error,
                'link_url' => \App\Support\FinanceBilling::linkUrl($org->id),
            ];
        })->values()->all();
    }
}
