<?php

/*
| WorkSuite API Gateway (api.worksuitecloud.com), API Management STEP 2 (api_maanger docs/WIRING.md §1).
| Behind the gateway a request carries `Authorization: WS-API-Gateway <jwt>`, the gateway's signed ES256 assertion of
| who the caller is (data-plane contract §8), instead of the caller's own token.
|
| Off (the default): every request with that scheme is refused with 401 GATEWAY_DISABLED; nothing else changes.
| On: those requests are verified and mapped to a panel principal; requests without the scheme keep today's sign-in.
*/
return [
    'enabled' => filter_var(env('APIM_GATEWAY_ENABLED', false), FILTER_VALIDATE_BOOL),
    // The gateway's public keys; cached 5 minutes, refetched at most every 30 s on an unknown kid.
    'jwks_url' => env('APIM_GATEWAY_JWKS_URL', 'https://api.worksuitecloud.com/.well-known/apim-gateway-jwks.json'),
    'issuer' => env('APIM_GATEWAY_ISSUER', 'https://api.worksuitecloud.com'),
    'audience' => env('APIM_GATEWAY_AUDIENCE', 'cloudpanel'),
    // The gateway node's egress address(es), comma separated (CIDRs or single addresses). Empty trusts nothing.
    // The peer is request()->ip(), so the hops of TRUSTED_PROXIES (nginx, Traefik) are already peeled off; do NOT add
    // the gateway's addresses to TRUSTED_PROXIES.
    'trusted_cidrs' => env('APIM_GATEWAY_TRUSTED_CIDRS', ''),
];
