<?php

namespace App\Services;

use App\Contracts\DomainProbe;
use App\Models\Domain;
use Illuminate\Support\Str;

/**
 * CF-PROXY: proves a request for a proxied domain really comes back through Cloudflare to us, and
 * names what is wrong when it does not, the Flexible SSL redirect loop above all.
 *
 * The panel fetches https://<domain>/.well-known/livezen-check/<nonce>. The edges route that path
 * (a router above the domain's own, TraefikConfigService) to the panel's
 * /api/v1/hooks/livezen-check/<nonce>, which answers an HMAC of the nonce under the app key. Only
 * a request that went through the customer's Cloudflare to one of our ingresses can return it.
 * The result is stored on the domain (proxy_check) for the Domain & DNS tab and Validate DNS. It
 * never changes dns_status: verification rests on DNS (the ownership TXT), this only reports.
 */
class CloudflareProxyCheck
{
    public const PATH = '/.well-known/livezen-check/';

    public function __construct(private DomainProbe $probe) {}

    /** The panel's answer for a nonce (the hook route and the check share it). */
    public static function answer(string $nonce): string
    {
        return hash_hmac('sha256', 'livezen-check:'.$nonce, (string) config('app.key'));
    }

    public function runIfDue(Domain $domain, bool $force = false): ?array
    {
        if (! config('platform.domains.proxy_probe', true) || $domain->dns_mode !== 'proxied' || $domain->dns_status !== 'verified') {
            return null;
        }
        $last = $domain->proxy_check['checked_at'] ?? null;
        $due = $force || ! $last || \Illuminate\Support\Carbon::parse($last)->lt(now()->subMinutes(max(1, (int) config('platform.domains.proxy_probe_minutes', 30))));

        return $due ? $this->run($domain) : $domain->proxy_check;
    }

    public function run(Domain $domain): array
    {
        $host = ltrim($domain->name, '*.');
        $nonce = Str::random(40);
        $url = 'https://'.$host.self::PATH.$nonce;
        $r = $this->probe->fetch($url);
        $code = (int) ($r['status'] ?? 0);
        $location = rtrim((string) ($r['location'] ?? ''), '/');
        $viaCloudflare = ! empty($r['cf_ray']) || strtolower((string) ($r['server'] ?? '')) === 'cloudflare';
        $status = match (true) {
            ! ($r['ok'] ?? false) => 'unreachable',
            $code === 200 && hash_equals(self::answer($nonce), trim((string) ($r['body'] ?? ''))) => 'ok',
            // Flexible: Cloudflare asks our port 80, the edge redirects to https, Cloudflare hands
            // the redirect back for the very URL the visitor asked for, and the browser loops.
            in_array($code, [301, 302, 307, 308], true) && $location === $url => 'flexible',
            in_array($code, [525, 526], true) => 'origin_tls',
            in_array($code, [520, 521, 522, 523, 524], true) => 'origin_down',
            $code === 404 => 'not_routed',
            $code === 200 => 'elsewhere',
            default => 'unexpected',
        };
        $result = ['status' => $status, 'http_status' => $code ?: null, 'via_cloudflare' => $viaCloudflare,
            'message' => $this->message($status, $code, $domain, $r['error'] ?? null), 'checked_at' => now()->toIso8601ZuluString()];
        $previous = $domain->proxy_check['status'] ?? null;
        $domain->update(['proxy_check' => $result]);
        if ($status === 'flexible' && $previous !== 'flexible') {
            app(AuditLogger::class)->log('domain.cloudflare_flexible', 'domains', $domain->id, ['domain' => $domain->name], $domain->organization_id, null, 'system');
        }

        return $result;
    }

    /** What the customer should do, per outcome. */
    public function message(string $status, int $code, Domain $domain, ?string $error = null): string
    {
        $ips = implode(', ', app(DomainService::class)->routingIps($domain));

        return match ($status) {
            'ok' => 'Cloudflare is forwarding visitors to the platform. Keep SSL/TLS encryption on Full (strict).',
            'flexible' => 'Cloudflare\'s SSL/TLS mode is Flexible. It sends visitors to us over plain HTTP, we redirect them to HTTPS, and browsers loop (ERR_TOO_MANY_REDIRECTS). In Cloudflare open SSL/TLS → Overview and choose Full (strict).',
            'origin_tls' => "Cloudflare could not complete HTTPS to the platform (HTTP {$code}). If HTTPS is not active here yet, wait for the certificate; otherwise check SSL/TLS is Full (strict) and the record points at {$ips}.",
            'origin_down' => "Cloudflare could not reach the platform (HTTP {$code}). The proxied record must point at {$ips}.",
            'not_routed' => 'The platform answered 404: the route for this domain is not loaded yet (the edges update within 10 minutes of verification). If this stays, the proxied record may point at another server.',
            'elsewhere' => "The request went through Cloudflare but did not reach the platform. The proxied record must point at {$ips}.",
            'unreachable' => 'The check could not connect'.($error ? ': '.Str::limit($error, 160) : '.'),
            default => "Unexpected answer through Cloudflare (HTTP {$code}). Check that SSL/TLS is Full (strict) and the record points at {$ips}.",
        };
    }
}
