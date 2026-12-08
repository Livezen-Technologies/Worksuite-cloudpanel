<?php

/** Invoices (UBIL-004) and the payment provider (UBIL-003). */
return [
    'currency' => env('BILLING_CURRENCY', 'EUR'),
    'tax_rate' => (float) env('BILLING_TAX_RATE', 0.19),   // 0.19 = 19 % VAT
    'tax_label' => env('BILLING_TAX_LABEL', 'VAT'),
    'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'INV'),
    'disk' => env('BILLING_INVOICE_DISK', 'local'),
    'seller' => [
        'name' => env('BILLING_SELLER_NAME', 'LiveZen Hosting'),
        'address' => env('BILLING_SELLER_ADDRESS', ''),
        'vat_id' => env('BILLING_SELLER_VAT_ID', ''),
    ],
    'pdf_ttl_minutes' => 30,
    'hours_per_month' => 730,

    // Commerce rule (2026-12-08): plans are Store products (app code `cloudpanel`) and WorkSuite Finance takes every
    // payment. CloudPanel's own Stripe/PayPal billing only runs with CLOUDPANEL_LEGACY_BILLING=true (default off); its
    // provider settings live in config/legacy_billing.php and are empty unless that switch is on.
    'legacy' => filter_var(env('CLOUDPANEL_LEGACY_BILLING', false), FILTER_VALIDATE_BOOL),
];
