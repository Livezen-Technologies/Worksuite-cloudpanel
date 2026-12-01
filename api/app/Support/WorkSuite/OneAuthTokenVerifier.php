<?php

namespace App\Support\WorkSuite;

use App\Exceptions\ApiException;
use Firebase\JWT\JWT;
use Throwable;

/**
 * Validates WorkSuite OneAuth access tokens (worksuite_auth docs/api-contract.md §1): JWT `typ: at+jwt`,
 * RS256/ES256 signature from the issuer's JWKS (cached, refetched once on an unknown `kid`), an accepted
 * per-tenant `iss`, our `aud`, `exp`/`nbf`, `sub` and `tenant_id`.
 */
class OneAuthTokenVerifier
{
    public function verify(string $jwt): Principal
    {
        $cfg = config('worksuite.oneauth');
        $header = self::header($jwt);
        if (! in_array($header['alg'] ?? '', ['RS256', 'ES256'], true) || strtolower((string) ($header['typ'] ?? '')) !== 'at+jwt') {
            throw self::fail('Access token must be a OneAuth at+jwt.');
        }
        // Read the issuer before verifying only to choose which accepted issuer's keys to use.
        $unverified = self::payload($jwt);
        $issuer = rtrim((string) ($unverified['iss'] ?? ''), '/');
        if (! self::issuerAccepted($issuer, $cfg['issuers'])) {
            throw self::fail('Token issuer is not accepted.');
        }
        $jwksUrl = $cfg['jwks_url'] !== '' ? $cfg['jwks_url'] : $issuer.'/oauth/jwks';

        JWT::$leeway = $cfg['leeway'];
        try {
            $claims = (array) JWT::decode($jwt, Jwks::keys($jwksUrl, 3600));
        } catch (ApiException $e) {
            throw $e;
        } catch (\UnexpectedValueException $e) {
            if (! str_contains($e->getMessage(), '"kid"')) {
                throw self::fail('Access token is not valid: '.$e->getMessage());
            }
            try {
                $claims = (array) JWT::decode($jwt, Jwks::keys($jwksUrl, 3600, refresh: true));
            } catch (ApiException $e) {
                throw $e;
            } catch (Throwable) {
                throw self::fail('Access token signature is not valid.');
            }
        } catch (Throwable) {
            throw self::fail('Access token is not valid.');
        }

        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== $issuer) {
            throw self::fail('Token issuer is not accepted.');
        }
        $aud = (array) ($claims['aud'] ?? []);
        if (! in_array($cfg['audience'], $aud, true)) {
            throw self::fail('Token audience is not accepted.');
        }
        $tenant = $claims['tenant_id'] ?? null;
        $sub = $claims['sub'] ?? null;
        if (! is_string($tenant) || $tenant === '' || ! is_string($sub) || $sub === '') {
            throw self::fail('Token has no subject or tenant.');
        }
        $clientId = is_string($claims['client_id'] ?? null) ? $claims['client_id'] : null;
        $scopes = is_string($claims['scope'] ?? null) ? preg_split('/\s+/', trim($claims['scope']), -1, PREG_SPLIT_NO_EMPTY) : [];

        return new Principal(
            source: 'oneauth',
            subject: $sub,
            tenant: $tenant,
            scopes: $scopes,
            clientId: $clientId,
            // Client-credentials tokens carry the client id as the subject.
            isClient: $clientId !== null && $clientId === $sub,
            sessionId: is_string($claims['sid'] ?? null) ? $claims['sid'] : null,
            issuer: $issuer,
            token: $jwt,
            mfa: ($claims['acr'] ?? null) === 'urn:worksuite:acr:mfa' || (bool) array_intersect(['mfa', 'otp', 'hwk'], (array) ($claims['amr'] ?? [])),
        );
    }

    /** Exact issuer, or "<base>/t/*" for every per-tenant issuer under <base>. */
    public static function issuerAccepted(string $issuer, array $accepted): bool
    {
        foreach ($accepted as $a) {
            $a = rtrim($a, '/');
            if ($a === $issuer) {
                return true;
            }
            if (str_ends_with($a, '/t/*')) {
                $base = substr($a, 0, -1);
                if (str_starts_with($issuer, $base) && preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', substr($issuer, strlen($base)))) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function header(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $h = count($parts) === 3 ? json_decode(JWT::urlsafeB64Decode($parts[0]), true) : null;

        return is_array($h) ? $h : [];
    }

    private static function payload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        try {
            $p = count($parts) === 3 ? json_decode(JWT::urlsafeB64Decode($parts[1]), true) : null;
        } catch (Throwable) {
            $p = null;
        }

        return is_array($p) ? $p : [];
    }

    private static function fail(string $message): ApiException
    {
        return new ApiException('unauthenticated', $message, 401);
    }
}
