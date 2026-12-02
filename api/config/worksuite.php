<?php

/*
| WorkSuite integration: OneAuth sign-in and the API Manager gateway.
| Both are off by default; local Sanctum tokens keep working either way.
| See ../docs/worksuite-integration.md.
*/

$csv = fn (string $key, string $default = '') => array_values(array_filter(array_map('trim', explode(',', (string) env($key, $default)))));

return [
    'oneauth' => [
        // Accept OneAuth access tokens (JWT, typ at+jwt) as `Authorization: Bearer`.
        'enabled' => (bool) env('ONEAUTH_ENABLED', false),
        // Accepted issuers. Per-tenant issuers are https://auth.worksuitecloud.com/t/{tenant};
        // a trailing "/t/*" accepts every tenant issuer under that host.
        'issuers' => $csv('ONEAUTH_ISSUERS', 'https://auth.worksuitecloud.com/t/*'),
        // Required `aud` value (this API's resource identifier in OneAuth).
        'audience' => env('ONEAUTH_AUDIENCE', 'cloudpanel'),
        // Optional fixed JWKS URL; default is <iss>/oauth/jwks of the token's (accepted) issuer (OneAuth api-contract §1).
        'jwks_url' => env('ONEAUTH_JWKS_URL', ''),
        'leeway' => (int) env('ONEAUTH_LEEWAY', 30),
        // First-party clients whose user tokens get the user's full role (other clients need cloudpanel.* scopes).
        'first_party_clients' => $csv('ONEAUTH_FIRST_PARTY_CLIENTS', 'cloudpanel-web'),
        // Link an unlinked local account by verified e-mail when it is an active member of the token's tenant.
        'link_by_email' => (bool) env('ONEAUTH_LINK_BY_EMAIL', true),
        // Create a local user (role below) on first sign-in when the tenant is linked but the user is not.
        'provision' => (bool) env('ONEAUTH_PROVISION', false),
        'provision_role' => env('ONEAUTH_PROVISION_ROLE', 'viewer'),
        // The web app's sign-in (reported by GET /auth/methods): the per-tenant issuer it sends people to
        // (the WorkSuite central realm is the tenant `worksuite`) and its public PKCE client.
        'browser' => [
            'issuer' => env('ONEAUTH_BROWSER_ISSUER', 'https://auth.worksuitecloud.com/t/worksuite'),
            'client_id' => env('ONEAUTH_CLIENT_ID', 'cloudpanel-web'),
        ],
    ],

    'gateway' => [
        // Accept `Authorization: WS-API-Gateway <jwt>` from WorkSuite API Manager (data-plane contract §8).
        'enabled' => (bool) env('APIM_GATEWAY_ASSERTIONS', false),
        'issuer' => env('APIM_GATEWAY_ISSUER', 'https://api.worksuitecloud.com'),
        // Must equal the upstream's identity.audience in API Manager.
        'audience' => env('APIM_GATEWAY_AUDIENCE', 'cloudpanel'),
        // Default: <issuer>/.well-known/apim-gateway-jwks.json
        'jwks_url' => env('APIM_GATEWAY_JWKS_URL', ''),
        // Networks the gateway reaches this API from (CIDRs, comma separated). When set, an assertion from any other
        // address is refused (§8: "the request came over its trusted network path"). Empty: enforce it in the network.
        'trusted_networks' => $csv('APIM_GATEWAY_TRUSTED_NETWORKS'),
    ],

    // Password, passkey and self-registration endpoints (break-glass / demo). Set false once OneAuth is live.
    'local_login' => (bool) env('LOCAL_LOGIN_ENABLED', true),
];
