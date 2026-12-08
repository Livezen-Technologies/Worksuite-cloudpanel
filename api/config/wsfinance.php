<?php

/*
 * WorkSuite Finance cut-over (centralization C9; docs/finance-cutover.md).
 *
 * CloudPanel keeps metering, quotas, provisioning and the suspension switch; WorkSuite Finance
 * (finance.worksuitecloud.com, repo ws_finance) owns prices, subscriptions, invoices, payments and
 * refunds once FINANCE_BILLING=on. With the default `off` nothing here runs and CloudPanel bills
 * exactly as before. The panel caches its config: run `php artisan config:cache` after a change.
 */
return [
    // Commerce rule (2026-12-08): `on` is the default and the only mode without CLOUDPANEL_LEGACY_BILLING=true.
    // off (legacy: CloudPanel bills itself) | shadow (CloudPanel still bills; usage goes to a TEST-mode
    // Finance under shadow event ids, events are recorded but not applied) | on (Finance bills).
    'mode' => in_array($m = strtolower((string) env('FINANCE_BILLING', 'on')), ['off', 'shadow', 'on'], true) ? $m : 'on',

    // The URL that stands for Finance's /v1: direct https://finance.worksuitecloud.com/v1, or
    // through the API Manager https://api.worksuitecloud.com/v1/finance (it rewrites to /v1).
    'api_base' => rtrim((string) env('FINANCE_API_BASE', 'https://api.worksuitecloud.com/v1/finance'), '/'),
    // Finance's web app, for the deep links customers and staff follow.
    'web_url' => rtrim((string) env('FINANCE_WEB_URL', 'https://finance.worksuitecloud.com'), '/'),
    // Where a customer bills CloudPanel to a profile (Billing profiles → Products). {ref} = organisation UUID.
    'link_url' => (string) env('FINANCE_LINK_URL', 'https://finance.worksuitecloud.com/finance/profiles?linkProduct=cloudpanel&targetRef={ref}'),
    // Finance's product family for CloudPanel (Config\Finance::$productCodes).
    'product' => (string) env('FINANCE_PRODUCT', 'cloudpanel'),

    'auth' => [
        // oneauth: client_credentials token of the panel's OneAuth service client (direct or via the gateway).
        // api_key: a static `wsk_…` console credential key, only through the API Manager.
        'mode' => env('FINANCE_AUTH', 'oneauth') === 'api_key' ? 'api_key' : 'oneauth',
        'token_url' => (string) env('FINANCE_TOKEN_URL', rtrim((string) env('ONEAUTH_ISSUER', 'https://auth.worksuitecloud.com/t/worksuite'), '/').'/oauth/token'),
        'client_id' => (string) env('FINANCE_CLIENT_ID', 'worksuite-cloudpanel'),
        'client_secret' => (string) env('FINANCE_CLIENT_SECRET', ''),
        'scopes' => (string) env('FINANCE_SCOPES', 'wsc_billing.service wsc_billing.service_read wsc_billing.usage wsc_billing.events'),
        // RFC 8707 resource: https://finance.worksuitecloud.com (direct) or ws-finance (gateway). Empty = not sent.
        'resource' => (string) env('FINANCE_RESOURCE', ''),
        'api_key' => (string) env('FINANCE_API_KEY', ''),
    ],

    'timeout' => (int) env('FINANCE_TIMEOUT', 15),
    'retries' => (int) env('FINANCE_RETRIES', 2),

    'events' => [
        // The subscriber secret Finance shows once (Admin → Events → Subscribers). A comma list during a rotation.
        'secret' => (string) env('FINANCE_EVENTS_SECRET', ''),
        'tolerance' => (int) env('FINANCE_EVENTS_TOLERANCE', 300),
        'pull' => filter_var(env('FINANCE_EVENTS_PULL', true), FILTER_VALIDATE_BOOL),
        'pull_page' => (int) env('FINANCE_EVENTS_PULL_PAGE', 100),
        // Processing attempts before an event becomes a dead letter (staff retry it from the Cut-over page).
        'max_attempts' => (int) env('FINANCE_EVENTS_MAX_ATTEMPTS', 8),
        // With FINANCE_BILLING=on only live-mode events change anything. A rehearsal against a test-mode Finance sets this.
        'apply_test' => filter_var(env('FINANCE_EVENTS_APPLY_TEST', false), FILTER_VALIDATE_BOOL),
    ],

    'usage' => [
        // Event ids are unique per Finance client and never reused, so shadow and live posts carry different prefixes
        // (a shadow record must never be "replayed" as the live one after the switch).
        'event_prefix' => 'cp-usage-',
        'shadow_event_prefix' => 'cp-shadow-usage-',
        'batch' => min(500, max(1, (int) env('FINANCE_USAGE_BATCH', 500))),
        // Finance refuses usage older than finance.usageLateWindowHours (72); rows older than this are reported, not sent.
        'late_window_hours' => (int) env('FINANCE_USAGE_LATE_HOURS', 72),
        // Rows the customer has not linked yet wait and are retried this often.
        'wait_retry_hours' => (int) env('FINANCE_USAGE_WAIT_RETRY_HOURS', 24),
        // The first row the feed takes (ISO date). Empty = rows created from the moment the switch left `off`.
        'start' => (string) env('FINANCE_USAGE_START', ''),
        // Metrics posted (prefix match). CloudPanel meters app and extra-copy hours today (InvoiceService::meter).
        'metrics' => array_values(array_filter(array_map('trim', explode(',', (string) env('FINANCE_USAGE_METRICS', 'app_hours.,replica_hours.'))))),
        // What a metric with an empty size suffix (C0: 23,243 `app_hours.` rows) is sent as. Empty = sent as is
        // (Finance maps the trailing-dot alias). e.g. FINANCE_USAGE_EMPTY_SIZE=small sends app_hours.small.
        'empty_size' => (string) env('FINANCE_USAGE_EMPTY_SIZE', ''),
    ],

    // CloudPanel plan code => Finance price id (price_…) of product `cloudpanel`, monthly, e.g.
    // FINANCE_PLAN_PRICES=small=price_abc,standard=price_def. Missing codes are looked up in Finance's catalogue
    // (GET /v1/service/catalog/cloudpanel/prices?country=) by package code.
    'plan_prices' => collect(explode(',', (string) env('FINANCE_PLAN_PRICES', '')))
        ->map(fn ($p) => array_map('trim', explode('=', $p, 2)))
        ->filter(fn ($p) => count($p) === 2 && $p[0] !== '' && $p[1] !== '')
        ->mapWithKeys(fn ($p) => [$p[0] => $p[1]])->all(),
    'default_country' => strtoupper((string) env('FINANCE_DEFAULT_COUNTRY', 'LK')),

    'shadow' => [
        // Differences at or under this many minor units count as a match in the shadow report.
        'tolerance_minor' => (int) env('FINANCE_SHADOW_TOLERANCE_MINOR', 0),
    ],
];
