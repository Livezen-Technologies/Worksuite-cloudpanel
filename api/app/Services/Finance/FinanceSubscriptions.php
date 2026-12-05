<?php

namespace App\Services\Finance;

use App\Exceptions\ApiException;
use App\Models\FinanceAccountLink;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\AuditLogger;
use App\Support\FinanceBilling;

/**
 * Plan purchase, change and cancel through WorkSuite Finance (C9, FINANCE_BILLING=on). CloudPanel never decides a
 * price or takes money: it asks Finance (service writes, wsc_billing.service, C3a) and changes the organisation's plan
 * only when Finance's event says the money side is done (FinanceEvents).
 *
 *  - No Finance subscription yet: a service order (quote → place, bank transfer; the customer pays the invoice in
 *    Finance). The order id and the plan wait on the local subscription; `order.paid` / `subscription.activated`
 *    switch the plan.
 *  - A Finance subscription: a package change through the seats endpoint (preview → apply with its changeHash);
 *    `subscription.changed` switches the plan.
 *  - Cancel: at the period end (POST /v1/service/subscriptions/{id}/cancel, ws_finance 0.15.0 C6 companion);
 *    `subscription.cancelled` ends it here.
 */
class FinanceSubscriptions
{
    public function __construct(private FinanceClient $finance, private FinanceLinks $links) {}

    /** The verified profile an organisation bills CloudPanel to, re-read from Finance when unknown. */
    public function profileFor(Organization $org): FinanceAccountLink
    {
        $link = FinanceAccountLink::where('organization_id', $org->id)->first();
        if (! $link || ! $link->profile_id) {
            $this->links->sync($org->id);
            $link = FinanceAccountLink::where('organization_id', $org->id)->first();
        }
        if (! $link || ! $link->profile_id) {
            throw new ApiException('finance_profile_not_linked', 'Bill CloudPanel to a WorkSuite Finance billing profile first, then try again.', 409, [], [
                'link_url' => FinanceBilling::linkUrl($org->id), 'finance_url' => FinanceBilling::webUrl(),
            ]);
        }

        return $link;
    }

    /** Finance's price id for a CloudPanel plan (FINANCE_PLAN_PRICES, else the catalogue by package code). */
    public function priceFor(Plan $plan, ?string $country = null): string
    {
        $map = (array) config('wsfinance.plan_prices');
        if (! empty($map[$plan->code])) {
            return (string) $map[$plan->code];
        }
        $res = $this->finance->get('/service/catalog/'.rawurlencode((string) config('wsfinance.product')).'/prices', ['country' => $country ?: config('wsfinance.default_country')])
            ->orFail('Price look-up');
        foreach ((array) ($res->body['prices'] ?? []) as $p) {
            if (($p['packageCode'] ?? null) === $plan->code && ($p['available'] ?? false) && ($p['recurring'] ?? true)) {
                return (string) $p['priceId'];
            }
        }
        throw new ApiException('finance_price_missing', "WorkSuite Finance has no price on sale for the {$plan->name} plan yet.", 409);
    }

    /** Ask Finance for a plan. Returns what the customer sees next (an invoice to pay, or a pending change). */
    public function requestPlan(Organization $org, Subscription $sub, Plan $plan): array
    {
        $link = $this->profileFor($org);
        try {
            if ($sub->finance_subscription_id) {
                $path = '/service/subscriptions/'.rawurlencode($sub->finance_subscription_id).'/seats';
                $body = ['quantity' => 1, 'packageCode' => $plan->code, 'prorate' => true];
                $preview = $this->finance->post($path.'/preview', $body)->orFail('Plan change preview');
                $hash = (string) ($preview->body['changeHash'] ?? $preview->body['preview']['changeHash'] ?? '');
                $res = $this->finance->post($path, $body + ['changeHash' => $hash], 'cp-plan-'.$sub->id.'-'.$plan->code.'-'.$hash)->orFail('Plan change');
                $invoice = (array) ($res->body['invoice'] ?? []);
                $out = ['kind' => 'change', 'plan' => $plan->code, 'invoice' => $invoice ?: null];
            } else {
                $items = [['priceId' => $this->priceFor($plan, null), 'quantity' => 1]];
                $base = ['profileId' => $link->profile_id, 'items' => $items, 'accountRef' => $org->id];
                $quote = $this->finance->post('/service/orders/quote', $base)->orFail('Order quote');
                $hash = (string) ($quote->body['quote']['quoteHash'] ?? '');
                $res = $this->finance->post('/service/orders', $base + ['quoteHash' => $hash, 'paymentPath' => 'bank_transfer'], 'cp-order-'.$org->id.'-'.$plan->code.'-'.$hash)->orFail('Order');
                $orderId = (string) ($res->body['order']['id'] ?? '');
                $sub->forceFill(['finance_order_id' => $orderId ?: null, 'finance_order_plan' => $plan->code])->save();
                $out = ['kind' => 'order', 'plan' => $plan->code, 'order_id' => $orderId, 'invoice' => $res->body['invoice'] ?? null];
            }
        } catch (FinanceRefused $e) {
            throw new ApiException('finance_refused', 'WorkSuite Finance did not accept the plan change: '.$e->response->errorMessage(), 409, [], ['finance_code' => $e->response->errorCode()]);
        } catch (FinanceUnavailable $e) {
            throw new ApiException('finance_unavailable', 'WorkSuite Finance cannot be reached right now. Try again in a few minutes.', 503);
        }
        app(AuditLogger::class)->log('billing.finance_plan_requested', 'subscriptions', $sub->id, ['plan' => $plan->code, 'kind' => $out['kind'], 'order' => $out['order_id'] ?? null]);

        return $out + ['pay_url' => $out['invoice']['payUrl'] ?? (isset($out['invoice']['id']) ? FinanceBilling::webUrl('/finance/invoices/'.$out['invoice']['id']) : FinanceBilling::webUrl())];
    }

    /** Cancel at the period end in Finance. */
    public function cancel(Organization $org, Subscription $sub, ?string $reason): array
    {
        if (! $sub->finance_subscription_id) {
            throw new ApiException('finance_subscription_missing', 'This plan is not billed through WorkSuite Finance yet, so there is nothing to cancel there.', 409);
        }
        try {
            $res = $this->finance->post('/service/subscriptions/'.rawurlencode($sub->finance_subscription_id).'/cancel', array_filter(['reason' => $reason ? mb_substr($reason, 0, 300) : null]))->orFail('Cancel');
        } catch (FinanceRefused $e) {
            throw new ApiException('finance_refused', 'WorkSuite Finance did not accept the cancellation: '.$e->response->errorMessage(), 409);
        } catch (FinanceUnavailable) {
            throw new ApiException('finance_unavailable', 'WorkSuite Finance cannot be reached right now. Try again in a few minutes.', 503);
        }
        app(AuditLogger::class)->log('billing.finance_cancel_requested', 'subscriptions', $sub->id, array_filter(['reason' => $reason]));

        return ['cancel_at_period_end' => (bool) ($res->body['cancelAtPeriodEnd'] ?? true), 'ends_at' => $res->body['currentPeriodEnd'] ?? null];
    }
}
