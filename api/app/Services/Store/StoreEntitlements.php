<?php

namespace App\Services\Store;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\StoreEntitlement;
use App\Models\Subscription;
use App\Services\AuditLogger;
use App\Services\CustomerSuspension;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies Cloud Admin's Store provisioning calls (commerce rule, POST /api/v1/service/plans) to CloudPanel:
 * stores the entitlement and switches the organisation's subscription plan/status. Never prices or money.
 *
 *   activate | renew | unsuspend  subscription → plan, active, period; lifts a suspension the Store or Finance set
 *   suspend                       subscription suspended + the CUS-2 suspension switch (source `store`)
 *   cancel                        subscription canceled; apps keep running until period_end (existing grace rules)
 *
 * The organisation is the one whose oneauth_org_id is the Cloud Admin account (account_ref). When none matches yet
 * the entitlement is kept unapplied (organization_id null) and applied on the next call after the account is linked.
 * Idempotent per (ref, action, period_end): a repeat returns the first answer and changes nothing.
 */
class StoreEntitlements
{
    public const ACTIONS = ['activate', 'renew', 'suspend', 'unsuspend', 'cancel'];

    /** Plan codes a Store product may name (every plan but the partner plan). @return string[] */
    public static function planCodes(): array
    {
        return Plan::query()->where('code', '<>', (string) config('partner.plan_code'))->pluck('code')->all();
    }

    /** @param array<string, mixed> $in validated body  @return array<string, mixed> response body */
    public function apply(array $in): array
    {
        $periodEnd = isset($in['period_end']) ? Carbon::parse($in['period_end'])->utc() : null;
        $key = ['ref' => $in['ref'], 'action' => $in['action'], 'period_end' => $periodEnd?->toIso8601ZuluString() ?? '-'];

        return DB::transaction(function () use ($in, $periodEnd, $key) {
            $seen = DB::table('store_entitlement_events')->where($key)->lockForUpdate()->value('response');
            if ($seen !== null) {
                return json_decode((string) $seen, true);
            }
            $status = match ($in['action']) {
                'suspend' => 'suspended',
                'cancel' => 'canceled',
                default => 'active',
            };
            $org = $this->organizationFor((string) $in['account_ref']);
            $ent = StoreEntitlement::firstOrNew(['ref' => $in['ref']]);
            $ent->fill([
                'account_ref' => (string) $in['account_ref'],
                'organization_id' => $org?->id ?? $ent->organization_id,
                'email' => $in['email'] ?? $ent->email,
                'account_name' => $in['account_name'] ?? $ent->account_name,
                'plan' => $in['plan'],
                'cycle' => $in['cycle'] ?? $ent->cycle ?? 'monthly',
                'status' => $status,
                'quantity' => (int) ($in['quantity'] ?? $ent->quantity ?? 1),
                'period_start' => isset($in['period_start']) ? Carbon::parse($in['period_start'])->utc() : $ent->period_start,
                'period_end' => $periodEnd ?? $ent->period_end,
                'last_action' => $in['action'],
            ])->save();

            $applied = false;
            if ($org) {
                $this->applyToOrganization($org, $ent);
                $applied = true;
                app(AuditLogger::class)->log('store.entitlement', 'organizations', $org->id, ['ref' => $ent->ref, 'action' => $in['action'], 'plan' => $ent->plan, 'status' => $status], $org->id, null, 'store');
            }
            $response = ['ok' => true, 'entitlement' => [
                'plan' => $ent->plan,
                'status' => $ent->status,
                'period_end' => $ent->period_end?->toIso8601ZuluString(),
            ], 'applied' => $applied];
            DB::table('store_entitlement_events')->insert($key + ['response' => json_encode($response), 'created_at' => now(), 'updated_at' => now()]);

            return $response;
        });
    }

    public function organizationFor(string $accountRef): ?Organization
    {
        $id = preg_replace('/^wscloud:/', '', trim($accountRef));
        if ($id === '' || ! ctype_digit($id)) {
            return null;
        }

        return Organization::query()->where('oneauth_org_id', $id)->first();
    }

    private function applyToOrganization(Organization $org, StoreEntitlement $ent): void
    {
        $plan = Plan::query()->where('code', $ent->plan)->firstOrFail();
        $sub = Subscription::withoutGlobalScopes()->where('organization_id', $org->id)->latest()->first()
            ?? new Subscription;
        $sub->forceFill([
            'organization_id' => $org->id,
            'plan_id' => $plan->id,
            'status' => $ent->status,
            'current_period_start' => $ent->period_start ?? $sub->current_period_start ?? now(),
            'current_period_end' => $ent->period_end ?? $sub->current_period_end,
        ])->save();

        $suspension = app(CustomerSuspension::class);
        if ($ent->status === 'suspended') {
            if (! $suspension->suspended($org)) {
                $suspension->suspend($org, 'Suspended by WorkSuite Store', 'store', 'store');
            }
        } elseif ($ent->status === 'active') {
            $org->refresh();
            if (in_array((($org->settings ?? [])['suspension']['source'] ?? null), ['store', 'finance'], true)) {
                $suspension->reactivate($org, 'store');
            }
        }
    }
}
