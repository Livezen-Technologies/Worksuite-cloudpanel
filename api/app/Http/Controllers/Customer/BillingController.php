<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plan;
use App\Services\BillingService;
use App\Support\Lists;
use App\Support\Tenant;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function __construct(private BillingService $billing) {}

    public function show()
    {
        return $this->data($this->billing->summary());
    }

    public function plans()
    {
        $current = $this->billing->plan()->code;

        return $this->data(Plan::where('code', '<>', config('partner.plan_code'))->orderBy('sort')->get()->map(fn ($p) => $this->billing->planApi($p) + ['current' => $p->code === $current]));
    }

    public function changePlan(Request $request)
    {
        self::assertLegacy();
        $data = $request->validate(['plan' => 'required|exists:plans,code']);
        // C9: with FINANCE_BILLING=on the plan is bought in WorkSuite Finance; it switches here when Finance says so.
        if (\App\Support\FinanceBilling::on()) {
            $plan = Plan::where('code', $data['plan'])->firstOrFail();
            $this->billing->assertPlanFits($plan);
            $finance = app(\App\Services\Finance\FinanceSubscriptions::class)->requestPlan(Tenant::current(), $this->billing->subscription(), $plan);

            return response()->json(['data' => $this->billing->summary() + ['finance_request' => $finance]], 202);
        }
        $this->billing->changePlan($data['plan']);

        return $this->data($this->billing->summary());
    }

    /** Commerce rule: plans are bought, changed and cancelled in Account › Store unless CLOUDPANEL_LEGACY_BILLING=true. */
    private static function assertLegacy(): void
    {
        if (! \App\Support\LegacyBilling::on()) {
            throw new \App\Exceptions\ApiException('plan_in_store', 'Plans are managed in the WorkSuite Store.', 409, [], ['store_url' => (string) config('store.store_url')]);
        }
    }

    public function invoices(Request $request)
    {
        return response()->json(Lists::paginate(Invoice::query(), $request, ['number'], ['created_at', 'period_start'], ['status'], fn ($i) => $this->billing->invoiceApi($i)));
    }

    /** UBIL-003: only a provider token is accepted; card numbers never reach us. */
    public function paymentMethod(Request $request)
    {
        $data = $request->validate([
            'payment_method_token' => ['required', 'string', 'max:255', 'regex:/^(pm|tok)_[A-Za-z0-9_]+$/'],
            'billing_email' => 'nullable|email',
            'card_number' => 'prohibited', 'cvc' => 'prohibited',
        ]);
        $org = Tenant::current();
        $this->billing->updatePaymentMethod($org, $data['payment_method_token']);
        if (! empty($data['billing_email'])) {
            $org->update(['billing_email' => $data['billing_email']]);
        }

        return $this->data($this->billing->summary());
    }

    public function invoicePdf(string $id, \App\Services\InvoiceService $invoices)
    {
        $invoice = Invoice::findOrFail($id);

        return response($invoices->pdf($invoice), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$invoice->number.'.pdf"']);
    }

    /** Fresh Stripe Customer Portal (or Checkout setup) session; the browser is redirected there. */
    /** Pay by card (Stripe) or with PayPal, when both are offered. */
    public function provider(Request $request)
    {
        $data = $request->validate(['provider' => 'required|string|max:20']);

        return $this->data($this->billing->setProvider(Tenant::current(), $data['provider']));
    }

    public function cancel(Request $request)
    {
        self::assertLegacy();
        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        return $this->data($this->billing->cancel(Tenant::current(), $data['reason'] ?? null));
    }

    public function portal()
    {
        return $this->data(['url' => $this->billing->portalUrl(Tenant::current())]);
    }
}
