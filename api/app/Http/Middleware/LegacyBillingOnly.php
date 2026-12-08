<?php

namespace App\Http\Middleware;

use App\Support\LegacyBilling;
use Closure;
use Illuminate\Http\Request;

/** Routes of the panel's own (legacy) payment providers: 404 unless CLOUDPANEL_LEGACY_BILLING=true. */
class LegacyBillingOnly
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(LegacyBilling::on(), 404);

        return $next($request);
    }
}
