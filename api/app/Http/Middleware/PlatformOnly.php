<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\PlatformOrganizations;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;

/**
 * WSCP-A2: admin areas whose data spans every tenant -- Finance, the Customers admin and the hosting packages -- are
 * open only to someone acting in a platform organisation (PlatformOrganizations: one with a staff member). The route's
 * own perm: check still decides what they may do there, so a Billing Manager on the platform team keeps Finance.
 *
 * A customer owner holds billing.manage and users.manage for their own organisation only; these controllers read and
 * write across all organisations, so a customer never gets past here. Their own billing is /app/billing.
 */
class PlatformOnly
{
    public function __construct(private Tenant $tenant) {}

    public function handle(Request $request, Closure $next)
    {
        if (! PlatformOrganizations::contains($this->tenant->id())) {
            throw ApiException::forbidden('Only platform staff can open this: it covers every customer, not just your organisation.');
        }

        return $next($request);
    }
}
