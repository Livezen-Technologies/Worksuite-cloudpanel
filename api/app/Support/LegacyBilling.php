<?php

namespace App\Support;

/**
 * Commerce rule (2026-12-08): WorkSuite Finance takes every payment for CloudPanel, plans are Store products.
 * CloudPanel's own invoicing and its Stripe/PayPal gateways are legacy and only run with CLOUDPANEL_LEGACY_BILLING=true
 * (default off). With the switch off, FINANCE_BILLING is always `on` (off/shadow need the legacy switch), no provider
 * gateway is built and the provider webhooks answer 404.
 */
class LegacyBilling
{
    public static function on(): bool
    {
        return (bool) config('billing.legacy', false);
    }
}
