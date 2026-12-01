<?php

namespace App\Drivers\Concerns;

/**
 * DEVOPS `domain.redirects`: follows a URL's redirects one hop at a time with the probe's own fetch() (never
 * auto-following), and says whether the chain ends, loops, or runs past the hop limit. A loop is a URL seen twice;
 * the Cloudflare Flexible case (http → https → http …) is the one that took onesource.pmm.lk down on 2026-12-01.
 */
trait TracesRedirects
{
    /**
     * @return array{outcome: string, hops: list<array{url: string, status: ?int, location: ?string}>, final_status: ?int, error?: string}
     *         outcome: ok | loop | too_many | error
     */
    public function redirects(string $url, int $maxHops = 10): array
    {
        $hops = [];
        $seen = [];
        $current = $url;
        for ($i = 0; $i <= $maxHops; $i++) {
            $key = self::normalise($current);
            if (isset($seen[$key])) {
                return ['outcome' => 'loop', 'hops' => $hops, 'final_status' => $hops[count($hops) - 1]['status'] ?? null];
            }
            $seen[$key] = true;
            $r = $this->fetch($current);
            if (! ($r['ok'] ?? false)) {
                return ['outcome' => 'error', 'hops' => $hops, 'final_status' => null, 'error' => (string) ($r['error'] ?? 'request failed')];
            }
            $status = (int) ($r['status'] ?? 0);
            $location = $r['location'] ?? null;
            $hops[] = ['url' => $current, 'status' => $status, 'location' => $location];
            if (! in_array($status, [301, 302, 303, 307, 308], true) || ! $location) {
                return ['outcome' => 'ok', 'hops' => $hops, 'final_status' => $status];
            }
            $current = self::resolve($current, (string) $location);
        }

        return ['outcome' => 'too_many', 'hops' => $hops, 'final_status' => $hops[count($hops) - 1]['status'] ?? null];
    }

    private static function normalise(string $url): string
    {
        $p = parse_url($url) ?: [];
        $scheme = strtolower($p['scheme'] ?? 'http');
        $host = strtolower($p['host'] ?? '');
        $port = isset($p['port']) && ! (($scheme === 'http' && $p['port'] == 80) || ($scheme === 'https' && $p['port'] == 443)) ? ':'.$p['port'] : '';

        return $scheme.'://'.$host.$port.($p['path'] ?? '/').(isset($p['query']) ? '?'.$p['query'] : '');
    }

    private static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $p = parse_url($base) ?: [];
        $origin = ($p['scheme'] ?? 'http').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($p['scheme'] ?? 'http').':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');

        return $origin.$dir.$location;
    }
}
