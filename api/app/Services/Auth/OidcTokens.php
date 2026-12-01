<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The OpenID Connect token primitives both OneAuth clients share (the staff audience, WscStaffSso, and Sign in with
 * WorkSuite, OneAuth\OneAuth): an issuer's discovery document and JWKS (cached an hour per issuer; an unknown `kid`
 * refetches the JWKS once, for key rotation) and RS256 signature checks. Only RS256 is accepted: `none`, HS256 and
 * everything else are refused. Claim checks (aud, exp, nonce, …) stay with each caller.
 */
class OidcTokens
{
    /** The discovery document of `$iss` (cached per issuer). */
    public function discovery(string $iss): array
    {
        $iss = rtrim($iss, '/');

        return Cache::remember('wsc_oidc:disco:'.md5($iss), 3600, fn () => Http::timeout(8)->acceptJson()->get($iss.'/.well-known/openid-configuration')->throw()->json());
    }

    /** The claims of an RS256 JWS signed by the JWKS of its `iss`, when that issuer is one of `$issuers`; else null. */
    public function signed(string $jwt, array $issuers): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::b64($h), true);
        $claims = json_decode(self::b64($p), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? '') !== 'RS256') {
            return null;
        }
        $iss = rtrim((string) ($claims['iss'] ?? ''), '/');
        if ($iss === '' || ! in_array($iss, array_map(fn ($i) => rtrim((string) $i, '/'), $issuers), true)) {
            return null;
        }
        try {
            $key = $this->jwk((string) ($this->discovery($iss)['jwks_uri'] ?? ''), (string) ($header['kid'] ?? ''));
        } catch (\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException) {
            return null;
        }
        if (! $key || openssl_verify("{$h}.{$p}", self::b64($s), $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        return $claims;
    }

    /** The RSA public key for `kid`; refetches the JWKS once when the kid is unknown (key rotation). */
    private function jwk(string $uri, string $kid): mixed
    {
        if ($uri === '') {
            return null;
        }
        $ck = 'wsc_oidc:jwks:'.md5($uri);
        foreach ([false, true] as $fresh) {
            if ($fresh) {
                Cache::forget($ck);
            }
            $keys = Cache::remember($ck, 3600, fn () => Http::timeout(8)->acceptJson()->get($uri)->throw()->json('keys') ?? []);
            foreach ($keys as $k) {
                if (($k['kty'] ?? '') === 'RSA' && ($kid === '' || ($k['kid'] ?? '') === $kid) && ! empty($k['n']) && ! empty($k['e'])) {
                    return openssl_pkey_get_public(self::rsaPem(self::b64($k['n']), self::b64($k['e'])));
                }
            }
        }

        return null;
    }

    /** base64url decode. */
    public static function b64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
    }

    /** base64url encode without padding. */
    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function der(int $tag, string $body): string
    {
        $len = strlen($body);
        $l = $len < 128 ? chr($len) : (($b = ltrim(pack('N', $len), "\0")) ? chr(0x80 | strlen($b)).$b : '');

        return chr($tag).$l.$body;
    }

    private static function rsaPem(string $n, string $e): string
    {
        $int = fn ($v) => self::der(0x02, (ord($v[0] ?? "\0") > 0x7F ? "\0" : '').$v);
        $rsa = self::der(0x30, $int($n).$int($e));
        $spki = self::der(0x30, self::der(0x30, self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01").self::der(0x05, '')).self::der(0x03, "\0".$rsa));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }
}
