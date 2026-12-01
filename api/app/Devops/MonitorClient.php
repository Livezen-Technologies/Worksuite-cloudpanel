<?php

namespace App\Devops;

use Illuminate\Support\Facades\Http;

/**
 * DEVOPS: the panel's half of WS-MONITOR-HMAC (worksuite Core 1.97.0, Modules\Core\Libraries\MonitorSignature).
 * Asks a WorkSuite server for `GET /api/health?detail=migrations` with a request signed by the shared monitor
 * secret. Read only.
 *
 *   sig = base64url(HMAC-SHA256(secret, "WSM1\n" . METHOD . "\n" . /path . "\n" . sorted query . "\n" . ts . "\n" . nonce))
 */
class MonitorClient
{
    public const SCHEME = 'WS-MONITOR-HMAC';

    public static function sign(string $secret, string $method, string $path, array $query, ?int $ts = null, ?string $nonce = null): string
    {
        $ts ??= time();
        $nonce ??= bin2hex(random_bytes(16));
        ksort($query);
        $s2s = "WSM1\n".strtoupper($method)."\n".'/'.ltrim($path, '/')."\n".http_build_query($query, '', '&', PHP_QUERY_RFC3986)."\n".$ts."\n".$nonce;
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $s2s, $secret, true)), '+/', '-_'), '=');

        return self::SCHEME." ts={$ts}, nonce={$nonce}, sig={$sig}";
    }

    /**
     * @return array{state: string, migrations?: array, version?: ?string, http_status?: int, message?: string}
     *         state: ok (block present) | unsupported (older release, no block) | refused (401: secret missing or wrong) | error
     */
    public function migrations(string $baseUrl, string $secret): array
    {
        $base = rtrim($baseUrl, '/');
        $path = (string) (parse_url($base, PHP_URL_PATH) ?: '').'/api/health';
        $query = ['detail' => 'migrations'];
        try {
            $res = Http::timeout(8)->acceptJson()->withHeaders(['Authorization' => self::sign($secret, 'GET', $path, $query)])
                ->withUserAgent('WorkSuite-CloudPanel-DevOps/1')->get($base.'/api/health', $query);
        } catch (\Throwable $e) {
            return ['state' => 'error', 'message' => $e->getMessage()];
        }
        if ($res->status() === 401) {
            return ['state' => 'refused', 'http_status' => 401, 'message' => (string) ($res->json('message') ?? 'Refused.')];
        }
        if (! $res->ok()) {
            return ['state' => 'error', 'http_status' => $res->status(), 'message' => "HTTP {$res->status()}"];
        }
        $m = $res->json('data.migrations');

        return is_array($m)
            ? ['state' => 'ok', 'migrations' => $m, 'version' => $res->json('data.version'), 'http_status' => 200]
            : ['state' => 'unsupported', 'version' => $res->json('data.version'), 'http_status' => 200];
    }

    /** @return array<string, string> name => base URL, from config devops.monitor_targets ("name=https://host,…"). */
    public static function targets(): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string) config('devops.monitor_targets', '')))) as $pair) {
            [$name, $url] = array_pad(array_map('trim', explode('=', $pair, 2)), 2, '');
            if ($name !== '' && preg_match('#^https?://#', $url)) {
                $out[$name] = $url;
            }
        }

        return $out;
    }
}
