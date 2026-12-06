<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Staff SSO: "Sign in with WorkSuite Cloud" for panel staff (OneAuth, staff audience). Hidden while unset.
    'wsc_oidc' => [
        'issuer' => env('WSC_OIDC_ISSUER'),
        'client_id' => env('WSC_OIDC_CLIENT_ID'),
        'client_secret' => env('WSC_OIDC_CLIENT_SECRET'),
        'redirect_uri' => env('WSC_OIDC_REDIRECT_URI'),
        // Part 2: the organisation staff accounts are created in (defaults to the oldest super admin's).
        'staff_organization_id' => env('WSC_STAFF_ORGANIZATION_ID'),
        // SSO Phase B (docs/sso-phase-b.md). Issuers accepted on provisioning events and back-channel logout
        // tokens (comma list). Unset: both WorkSuite issuers when the configured issuer is one of them.
        'accepted_issuers' => env('WSC_OIDC_ACCEPTED_ISSUERS'),
        // local | oneauth_optional (default, today) | oneauth_preferred | oneauth_required
        'policy' => env('WSC_SSO_POLICY', 'oneauth_optional'),
        // The ONE break-glass path: comma list of emails that keep password sign-in under oneauth_required.
        // Empty (default) = off. Every use is audited as auth.breakglass_used.
        'breakglass' => env('WSC_SSO_BREAKGLASS', ''),
        // always (default, today) | when_idp_lacks_mfa: skip the panel's own code when the id_token shows MFA.
        'local_2fa' => env('APP_LOCAL_2FA', 'always'),
    ],

    // SSO-ONEAUTH (BFF, docs/sso-oneauth.md): off (default, today: the SPA keeps a bearer token) | on (the session
    // token lives only in the httpOnly, Secure, SameSite=Lax `panel_session` cookie). Needs php artisan config:cache.
    'panel_session' => [
        'mode' => env('PANEL_SESSION_COOKIE', 'off'),
        // Secure flag on the cookies; false only for a plain-http local stack.
        'secure' => (bool) env('PANEL_SESSION_COOKIE_SECURE', true),
    ],


    // OneAuth sign-in for everyone with a panel account (customers and org members), behind a flag that is off by
    // default (docs/api-manager.md, "OneAuth client"). OIDC authorization code + PKCE S256 against the WorkSuite
    // tenant issuer. It links a OneAuth identity to an existing panel account only on a verified e-mail match (and
    // keeps the subject, so later sign-ins follow the subject); it never creates an account. Password, passkey and
    // the other sign-in apps keep working.
    'oneauth' => [
        'enabled' => filter_var(env('ONEAUTH_SIGNIN_ENABLED', false), FILTER_VALIDATE_BOOL),
        'issuer' => env('ONEAUTH_ISSUER', 'https://auth.worksuitecloud.com/t/worksuite'),
        'client_id' => env('ONEAUTH_CLIENT_ID', 'cloudpanel-web'),
        // Empty: a public PKCE client. Set: sent as client_secret (a confidential client).
        'client_secret' => env('ONEAUTH_CLIENT_SECRET', ''),
        'scopes' => env('ONEAUTH_SCOPES', 'openid email profile'),
        // Invite wizard → OneAuth directory look-up (docs/iam/PLAN.md D17/D25), off by default. It works only when the
        // sign-in above is a confidential client (a secret) and its scopes include wsc_orgs: OneAuth refuses anything else.
        'directory_lookup' => filter_var(env('ONEAUTH_DIRECTORY_LOOKUP', false), FILTER_VALIDATE_BOOL),
        'directory_url' => env('ONEAUTH_DIRECTORY_URL', 'https://auth.worksuitecloud.com/api/v1/directory/lookup'),
        // The panel's own budget, below OneAuth's (30 per person, 120 per organization, per 10 minutes).
        'directory_per_user' => (int) env('ONEAUTH_DIRECTORY_PER_USER', 20),
        'directory_per_org' => (int) env('ONEAUTH_DIRECTORY_PER_ORG', 100),
    ],

];
