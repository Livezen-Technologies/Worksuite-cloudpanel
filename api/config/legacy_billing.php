<?php

/*
 * DEPRECATED: CloudPanel's own payment providers (UBIL-003), kept only for CLOUDPANEL_LEGACY_BILLING=true.
 * Under the commerce rule WorkSuite Finance takes every payment and the panel holds no provider keys: with the switch
 * off (the default) every value here is empty, the gateways are never built and the provider webhooks answer 404.
 * The variables are intentionally not in .env.example. Never put live keys on a dev or test host.
 */
$legacy = filter_var(env('CLOUDPANEL_LEGACY_BILLING', false), FILTER_VALIDATE_BOOL);
$e = fn (string $key, mixed $default = null) => $legacy ? env($key, $default) : null;
$panel = env('PANEL_URL', 'http://localhost');

return [
    'stripe' => [
        'secret' => $e('STRIPE_SECRET'),
        'webhook_secret' => $e('STRIPE_WEBHOOK_SECRET'),
        'webhook_tolerance' => 300,
        'prices' => ['small' => $e('STRIPE_PRICE_SMALL'), 'standard' => $e('STRIPE_PRICE_STANDARD'), 'pro' => $e('STRIPE_PRICE_PRO')],
        'return_url' => $e('STRIPE_RETURN_URL', $panel.'/app/billing') ?? $panel.'/app/billing',
    ],
    'paypal' => [
        'client_id' => $e('PAYPAL_CLIENT_ID'),
        'secret' => $e('PAYPAL_SECRET'),
        'webhook_id' => $e('PAYPAL_WEBHOOK_ID'),
        'mode' => $e('PAYPAL_MODE', 'sandbox') ?? 'sandbox',
        'plans' => ['small' => $e('PAYPAL_PLAN_SMALL'), 'standard' => $e('PAYPAL_PLAN_STANDARD'), 'pro' => $e('PAYPAL_PLAN_PRO')],
        'return_url' => $e('PAYPAL_RETURN_URL', $panel.'/app/billing') ?? $panel.'/app/billing',
    ],
];
