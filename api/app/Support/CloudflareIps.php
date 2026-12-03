<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * CF-PROXY: Cloudflare's published edge ranges. A customer who turns the Cloudflare proxy on
 * (orange cloud) for their own record makes it resolve to these addresses instead of ours. The
 * bundled list lives in config('platform.cloudflare') and `php artisan dns:refresh-cloudflare-ips`
 * writes a newer copy to storage/app/cloudflare/ips.json, which wins while it looks sane.
 */
class CloudflareIps
{
    private static ?array $ranges = null;

    public static function path(): string
    {
        return storage_path('app/cloudflare/ips.json');
    }

    /** @return array{ipv4: string[], ipv6: string[]} */
    public static function ranges(): array
    {
        if (self::$ranges !== null) {
            return self::$ranges;
        }
        $bundled = ['ipv4' => array_values((array) config('platform.cloudflare.ipv4', [])), 'ipv6' => array_values((array) config('platform.cloudflare.ipv6', []))];
        $fresh = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;

        return self::$ranges = is_array($fresh) && self::valid($fresh) ? ['ipv4' => array_values($fresh['ipv4']), 'ipv6' => array_values($fresh['ipv6'])] : $bundled;
    }

    /** @return string[] every range, IPv4 then IPv6. */
    public static function all(): array
    {
        $r = self::ranges();

        return array_merge($r['ipv4'], $r['ipv6']);
    }

    public static function contains(string $ip): bool
    {
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false && IpUtils::checkIp($ip, self::all());
    }

    /** True when there is at least one address and every one of them is Cloudflare's. */
    public static function allProxied(array $ips): bool
    {
        $ips = array_values(array_filter(array_map('trim', $ips)));

        return $ips !== [] && collect($ips)->every(fn ($ip) => self::contains($ip));
    }

    /**
     * A list is accepted only when it is CIDR-shaped and not implausibly small: a broken download
     * must never shrink the set (that would turn proxied domains back into "pointing elsewhere").
     */
    public static function valid(array $list): bool
    {
        $v4 = $list['ipv4'] ?? null;
        $v6 = $list['ipv6'] ?? null;
        if (! is_array($v4) || ! is_array($v6) || count($v4) < 5 || count($v6) < 3) {
            return false;
        }
        foreach ($v4 as $c) {
            if (! is_string($c) || ! preg_match('#^\d{1,3}(\.\d{1,3}){3}/([89]|[12]\d|3[0-2])$#', $c) || filter_var(explode('/', $c)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return false;
            }
        }
        foreach ($v6 as $c) {
            if (! is_string($c) || ! preg_match('#^[0-9a-f:]+/(1[6-9]|[2-9]\d|1[01]\d|12[0-8])$#i', $c) || filter_var(explode('/', $c)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return false;
            }
        }

        return true;
    }

    public static function forget(): void
    {
        self::$ranges = null;
    }
}
