<?php

namespace App\Support\WorkSuite;

use App\Exceptions\ApiException;
use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Fetches and caches a JSON Web Key Set; refetch on demand when a token names an unknown `kid`. */
class Jwks
{
    /** @var (\Closure(string): array)|null test hook */
    public static ?\Closure $fetcher = null;

    /** @return array<string, Key> */
    public static function keys(string $url, int $ttl, bool $refresh = false): array
    {
        $cacheKey = 'ws_jwks_'.sha1($url);
        // A refetch for an unknown `kid` happens at most once a minute per key set, so tokens with made-up
        // key ids cannot make every request call the issuer.
        if ($refresh && ! Cache::add($cacheKey.'_refetch', 1, 60)) {
            $refresh = false;
        }
        $set = $refresh ? null : Cache::get($cacheKey);
        if (! is_array($set)) {
            $set = self::fetch($url);
            Cache::put($cacheKey, $set, $ttl);
        }
        // firebase/php-jwt needs an algorithm per key; JWKS entries may omit it.
        foreach ($set['keys'] as &$k) {
            $k['alg'] ??= match ($k['kty'] ?? '') {
                'RSA' => 'RS256',
                'EC' => 'ES256',
                default => null,
            };
        }
        unset($k);

        return JWK::parseKeySet(['keys' => array_values(array_filter($set['keys'], fn ($k) => ! empty($k['alg'])))]);
    }

    private static function fetch(string $url): array
    {
        try {
            $set = self::$fetcher ? (self::$fetcher)($url) : Http::timeout(5)->acceptJson()->get($url)->json();
        } catch (Throwable) {
            $set = null;
        }
        if (! is_array($set) || empty($set['keys']) || ! is_array($set['keys'])) {
            throw new ApiException('server_error', 'Signing keys are unavailable. Try again in a minute.', 503);
        }

        return $set;
    }
}
