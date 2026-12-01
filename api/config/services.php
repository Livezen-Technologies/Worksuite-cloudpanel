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
        // Comma list of emails that keep password sign-in under oneauth_required.
        'breakglass' => env('WSC_SSO_BREAKGLASS', ''),
        // always (default, today) | when_idp_lacks_mfa: skip the panel's own code when the id_token shows MFA.
        'local_2fa' => env('APP_LOCAL_2FA', 'always'),
    ],

    // Sign in with WorkSuite (docs/oneauth.md): OneAuth for every panel account, staff and customers, through
    // identity links each person makes themselves. Off (policy `local`) until ONEAUTH_POLICY says otherwise.
    'oneauth' => [
        'issuer' => env('ONEAUTH_ISSUER', 'https://account.worksuitecloud.com/oauth'),
        'client_id' => env('ONEAUTH_CLIENT_ID'),
        'client_secret' => env('ONEAUTH_CLIENT_SECRET'),
        // Default: <PANEL_URL>/auth/oneauth/callback
        'redirect_uri' => env('ONEAUTH_REDIRECT_URI'),
        // Comma list. Unset: both WorkSuite issuers when the issuer is one of them (one identity), else the issuer.
        'accepted_issuers' => env('ONEAUTH_ACCEPTED_ISSUERS'),
        // local (default: no change) | oneauth_optional | oneauth_preferred | oneauth_required
        'policy' => env('ONEAUTH_POLICY', 'local'),
        // Comma list of emails that keep password and passkey sign-in under oneauth_required.
        'breakglass' => env('ONEAUTH_BREAKGLASS', ''),
        // true: a OneAuth sign-in whose id_token `amr` has `mfa` counts as the panel's second step. Default off.
        'trust_idp_mfa' => (bool) env('ONEAUTH_TRUST_IDP_MFA', false),
    ],

];
