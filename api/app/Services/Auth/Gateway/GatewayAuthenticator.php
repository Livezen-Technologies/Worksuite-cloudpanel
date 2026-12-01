<?php

namespace App\Services\Auth\Gateway;

use App\Exceptions\GatewayAuthException;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Receiver side of the API gateway's identity assertion (data-plane contract §8, api_maanger docs/WIRING.md §1):
 * checks the trusted network path and the token, then maps the caller to a panel principal.
 *
 *  - `sub_type: user`: `sub` is the OneAuth subject; the panel user linked to it (`users.wsc_sub`, set by WorkSuite
 *    Cloud sign-in, or an `oneauth` sso_identities subject, set by "Sign in with WorkSuite") acts in their own
 *    current organisation. Nobody is created or linked here: no link → 401.
 *  - `sub_type: credential`: `org` (the API console organisation) must have a `gateway_organizations` row naming the
 *    panel organisation and the service user (a member, normally role `enterprise_service`) that acts for it.
 *  - anything else (`anonymous`) is refused: public routes never reach an asserting upstream.
 */
class GatewayAuthenticator
{
    /** Route names served through the gateway; the IP-restricted admin root (AdminNetwork) refuses the scheme. */
    public const ROUTE_PREFIXES = ['app.', 'me.', 'auth.', 'jobs.', 'enterprise.'];

    private ?GatewayAssertion $verifier = null;

    /** @var callable(string): mixed|null */
    private $keys = null;

    /** @var callable(): float|null */
    private $now = null;

    public function enabled(): bool
    {
        return (bool) config('apim_gateway.enabled');
    }

    public static function present(Request $request): bool
    {
        return GatewayAssertion::hasScheme($request->header('Authorization'));
    }

    /** Tests: fixed keys and clock. */
    public function using(callable $keys, ?callable $now = null): static
    {
        $this->keys = $keys;
        $this->now = $now;
        $this->verifier = null;

        return $this;
    }

    /**
     * Verifies the request's assertion (trusted peer first, as Go `VerifyRequest`) and stores the claims on the
     * request (`gateway` attribute, read by AuditLogger). Throws GatewayAuthException.
     *
     * @return array<string, mixed>
     */
    public function verify(Request $request): array
    {
        if (! $this->enabled()) {
            throw new GatewayAuthException('GATEWAY_DISABLED', 'Requests through the API gateway are not accepted here yet.');
        }
        if (is_array($c = $request->attributes->get('gateway'))) {
            return $c; // already verified for this request (the jti is spent)
        }
        try {
            $cidrs = GatewayAssertion::parseCidrs((string) config('apim_gateway.trusted_cidrs'));
        } catch (\RuntimeException $e) {
            report($e);
            throw new GatewayAuthException('untrusted_peer', 'The API gateway trust list is misconfigured.');
        }
        // request()->ip() honours TRUSTED_PROXIES, so it is the address that connected to our own proxy (the last hop
        // nginx appended to X-Forwarded-For), never one the client wrote.
        if (! GatewayAssertion::inCidrs($request->ip(), $cidrs)) {
            throw new GatewayAuthException('untrusted_peer', 'The request did not arrive over the trusted network path.');
        }
        $token = GatewayAssertion::token($request->header('Authorization'));
        if ($token === null) {
            throw new GatewayAuthException('missing', 'No WS-API-Gateway authorization.');
        }
        try {
            $claims = $this->verifier()->verify($token, $request->getMethod(), GatewayAssertion::requestPath($request->getRequestUri()));
        } catch (GatewayAssertionError $e) {
            throw new GatewayAuthException($e->reason, 'The API gateway assertion was refused ('.$e->reason.').');
        }
        $request->attributes->set('gateway', $claims);

        return $claims;
    }

    /**
     * The `gateway` guard (Auth::viaRequest): null without the scheme, so `auth:sanctum,gateway` falls through to
     * AuthenticationException as before; otherwise the mapped user (with a GatewayAccessToken) or a 401.
     */
    public function user(Request $request): ?User
    {
        if (! self::present($request)) {
            return null;
        }
        if (! $this->enabled()) {
            throw new GatewayAuthException('GATEWAY_DISABLED', 'Requests through the API gateway are not accepted here yet.');
        }
        $name = (string) $request->route()?->getName();
        if (! array_filter(self::ROUTE_PREFIXES, fn ($p) => str_starts_with($name, $p))) {
            throw new GatewayAuthException('GATEWAY_ROUTE', 'This endpoint is not available through the API gateway.');
        }
        $c = $this->verify($request);

        if ($c['sub_type'] === 'user') {
            $user = $c['sub'] !== '' ? User::where('wsc_sub', $c['sub'])->whereNull('wsc_disabled_at')->first() : null;
            $blocked = $user && DB::table('sso_identities')->where('user_id', $user->id)->where('provider', \App\Services\Auth\WscStaffSso::KEY)->whereNotNull('blocked_at')->exists();
            if (! $user && $c['sub'] !== '') {
                // A panel account linked to this OneAuth subject by "Sign in with WorkSuite" (OneAuthSignIn), unless the
                // person turned that sign-in off for their account.
                $link = DB::table('sso_identities')->where('provider', \App\Services\Auth\OneAuthSignIn::KEY)->where('subject', $c['sub'])->whereNull('blocked_at')->first();
                $user = $link ? User::find($link->user_id) : null;
            }
            if (! $user || $blocked) {
                throw new GatewayAuthException('GATEWAY_UNMAPPED', 'No panel account is linked to this WorkSuite Cloud account.');
            }
            $orgId = $user->current_organization_id;
        } elseif ($c['sub_type'] === 'credential') {
            $link = $c['org'] !== '' ? DB::table('gateway_organizations')->where('console_organization_id', $c['org'])->first() : null;
            $user = $link ? User::find($link->service_user_id) : null;
            if (! $user) {
                throw new GatewayAuthException('GATEWAY_UNMAPPED', 'This API console organisation is not linked to a panel organisation.');
            }
            $orgId = $link->organization_id;
        } else {
            throw new GatewayAuthException('GATEWAY_UNMAPPED', 'Anonymous callers cannot use this endpoint.');
        }

        return $user->withAccessToken(new GatewayAccessToken($c, $orgId, $request));
    }

    private function verifier(): GatewayAssertion
    {
        return $this->verifier ??= new GatewayAssertion(
            $this->keys ?? GatewayAssertion::remoteKeys(
                (string) config('apim_gateway.jwks_url'),
                fn () => Cache::get('apim:gateway:jwks'),
                fn (array $state) => Cache::put('apim:gateway:jwks', $state, now()->addDay()),
                function (string $url): string {
                    $r = Http::timeout(5)->accept('application/jwk-set+json, application/json')->get($url);
                    if ($r->status() !== 200) {
                        throw new \RuntimeException('gateway JWKS: HTTP '.$r->status());
                    }

                    return $r->body();
                },
            ),
            (string) config('apim_gateway.issuer'),
            (string) config('apim_gateway.audience'),
            // Shared across replicas through the cache store (Redis/database in production).
            fn (string $id, int $until) => Cache::add('apim:jti:'.hash('sha256', $id), 1, max(1, $until - time())),
            $this->now,
        );
    }
}
