<?php

/*
 * Commerce rule (2026-12-08): CloudPanel's hosting plans are Store products in Cloud Admin (worksuite-cloud
 * catalogue, provisioning module `worksuite_app`, settings {app: "cloudpanel", plan: "<plan code>"}). Customers buy
 * in Account › Store, WorkSuite Finance takes the payment, and Cloud Admin calls POST /api/v1/service/plans here to
 * activate/renew/suspend/unsuspend/cancel the plan entitlement. CloudPanel stores the entitlement only, never money.
 */
return [
    'app' => 'cloudpanel',
    // Bearer token Cloud Admin sends (CLOUDPANEL_STORE_API_TOKEN, at least 32 characters). Empty/short = hook closed (401).
    'api_token' => (string) env('CLOUDPANEL_STORE_API_TOKEN', ''),
    // "Manage plan" on the customer Billing page.
    'store_url' => (string) env('CLOUDPANEL_STORE_URL', 'https://account.worksuitecloud.com/account/store?app=cloudpanel'),
];
