<?php

namespace App\Support\WorkSuite;

use App\Exceptions\ApiException;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * WorkSuite API Manager identity assertion (api_maanger docs/contracts/data-plane.md §8). Behind the gateway the
 * caller's credentials are removed and replaced by `Authorization: WS-API-Gateway <jwt>`. Accepted only when every
 * check in §8 holds: ES256 under a gateway JWKS key, `typ: wsapi-gateway+jwt`, configured `iss`, exact `aud`,
 * `exp - iat <= 60` with 30 s leeway, `iat` not in the future, `htm`/`htp` equal to this request, `jti` unseen
 * for 2 minutes. Off unless APIM_GATEWAY_ASSERTIONS=true.
 */
class GatewayAssertionVerifier
{
    public const LEEWAY = 30;

    public function verify(string $jwt, string $method, string $path): Principal
    {
        $cfg = config('worksuite.gateway');
        if (! $cfg['enabled'] || $cfg['audience'] === '') {
            throw self::fail('Gateway assertions are not accepted by this deployment.');
        }
        $header = OneAuthTokenVerifier::header($jwt);
        if (($header['alg'] ?? '') !== 'ES256' || ($header['typ'] ?? '') !== 'wsapi-gateway+jwt') {
            throw self::fail('Gateway assertion must be an ES256 wsapi-gateway+jwt.');
        }
        $jwksUrl = $cfg['jwks_url'] !== '' ? $cfg['jwks_url'] : rtrim($cfg['issuer'], '/').'/.well-known/apim-gateway-jwks.json';

        JWT::$leeway = self::LEEWAY;
        try {
            $c = (array) JWT::decode($jwt, Jwks::keys($jwksUrl, 300));
        } catch (ApiException $e) {
            throw $e;
        } catch (\UnexpectedValueException $e) {
            if (! str_contains($e->getMessage(), '"kid"')) {
                throw self::fail('Gateway assertion is not valid.');
            }
            try {
                $c = (array) JWT::decode($jwt, Jwks::keys($jwksUrl, 300, refresh: true));
            } catch (Throwable) {
                throw self::fail('Gateway assertion signature is not valid.');
            }
        } catch (Throwable) {
            throw self::fail('Gateway assertion is not valid.');
        }

        $iat = is_int($c['iat'] ?? null) ? $c['iat'] : 0;
        $exp = is_int($c['exp'] ?? null) ? $c['exp'] : 0;
        $checks = [
            'iss' => rtrim((string) ($c['iss'] ?? ''), '/') === rtrim($cfg['issuer'], '/'),
            'aud' => ($c['aud'] ?? null) === $cfg['audience'],
            'lifetime' => $iat > 0 && $exp > 0 && $exp - $iat <= 60,
            'iat' => $iat <= time() + self::LEEWAY,
            'htm' => is_string($c['htm'] ?? null) && strtoupper($c['htm']) === strtoupper($method),
            'htp' => ($c['htp'] ?? null) === $path,
            'jti' => is_string($c['jti'] ?? null) && $c['jti'] !== '',
        ];
        if ($failed = array_keys(array_filter($checks, fn ($ok) => ! $ok))) {
            throw self::fail('Gateway assertion rejected: '.implode(', ', $failed).'.');
        }
        // Single use: keep seen ids for 2 minutes (longer than any assertion can live).
        if (! Cache::add('ws_gw_jti_'.hash('sha256', $c['jti']), 1, 120)) {
            throw self::fail('Gateway assertion was already used.');
        }

        $subType = $c['sub_type'] ?? 'anonymous';
        $org = $c['org'] ?? null;
        if (! in_array($subType, ['user', 'credential'], true) || ! is_string($org) || $org === '' || ! is_string($c['sub'] ?? null) || $c['sub'] === '') {
            throw self::fail('Sign in to continue.');
        }

        return new Principal(
            source: 'gateway',
            subject: $c['sub'],
            tenant: $org,
            scopes: array_values(array_filter((array) ($c['scopes'] ?? []), 'is_string')),
            clientId: is_string($c['client_id'] ?? null) ? $c['client_id'] : null,
            isClient: $subType === 'credential',
            sessionId: $c['jti'],
        );
    }

    private static function fail(string $message): ApiException
    {
        return new ApiException('unauthenticated', $message, 401);
    }
}
