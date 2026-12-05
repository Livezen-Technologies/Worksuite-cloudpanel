<?php

namespace App\Http\Middleware;

use App\Support\FinanceBilling;
use Closure;
use Illuminate\Http\Request;

/**
 * C9: CloudPanel's own billing writes during and after the move to WorkSuite Finance.
 *
 *   finance.billing:local   writes that only make sense while CloudPanel bills (manual invoices, payments, refunds,
 *                           payment methods, provider portal): 409 billing_moved once FINANCE_BILLING=on, 409
 *                           billing_frozen while the freeze is set.
 *   finance.billing:frozen  writes that move to Finance with the switch (customer plan change, cancel): only the freeze
 *                           blocks them.
 *
 * With FINANCE_BILLING=off and no freeze this passes everything, as before.
 */
class FinanceBillingGuard
{
    public function handle(Request $request, Closure $next, string $kind = 'local')
    {
        if (! $request->isMethodSafe()) {
            if ($kind === 'local' && FinanceBilling::on()) {
                throw FinanceBilling::moved();
            }
            if (FinanceBilling::frozen()) {
                throw FinanceBilling::frozenError();
            }
        }

        return $next($request);
    }
}
