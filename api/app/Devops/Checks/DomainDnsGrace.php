<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Domain;
use App\Services\DomainService;

/**
 * DEVOPS `domain.dns`: verified domains whose DNS check is failing. Since panel 1.56.0 (#261) a live domain keeps
 * its router through a grace (24 h and 3 failed checks); this check says so while the grace runs, and turns
 * critical when the router is about to go — the case that took onesource.pmm.lk offline on 2026-12-01 before the
 * grace existed. Proxied domains whose Cloudflare probe names a fault (Flexible SSL, origin down) are listed too.
 */
class DomainDnsGrace implements Check
{
    public function key(): string { return 'domain.dns'; }

    public function label(): string { return 'Live domains keep passing DNS'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $svc = app(DomainService::class);
        foreach (Domain::allTenants()->where(fn ($q) => $q->where('dns_status', 'verified')->orWhereNotNull('dns_failing_since'))->orderBy('name')->get() as $d) {
            $grace = $svc->graceInfo($d);
            $proxy = (array) ($d->proxy_check ?? []);
            $ev = array_filter(['dns_status' => $d->dns_status, 'dns_mode' => $d->dns_mode, 'dns_checked_at' => $d->dns_checked_at?->toIso8601ZuluString(),
                'grace' => $grace, 'proxy_check' => $proxy ? array_intersect_key($proxy, array_flip(['status', 'http_status', 'via_cloudflare', 'checked_at'])) : null]);

            if ($grace) {
                $until = \Illuminate\Support\Carbon::parse($grace['until']);
                $soon = $until->lt(now()->addHours(2));
                $msg = "{$d->name} fails its DNS check since ".\Illuminate\Support\Carbon::parse($grace['failing_since'])->diffForHumans()." ({$grace['failures']} checks); it keeps its router until ".$until->toDayDateTimeString().' UTC.';
                $advice = 'Validate DNS on the domain to see which record no longer points at the platform. If the customer changed their DNS, ask them to put it back (DNS only when it is a manual domain).';
                yield $soon ? CheckResult::fail('domain', $d->id, $d->name, $msg, $ev, $advice) : CheckResult::warn('domain', $d->id, $d->name, $msg, $ev, $advice);
            } elseif ($d->dns_status === 'verified' && in_array($proxy['status'] ?? null, ['flexible', 'origin_down', 'origin_tls', 'not_routed'], true)) {
                yield CheckResult::fail('domain', $d->id, $d->name, "{$d->name}: Cloudflare in front of it reports {$proxy['status']}.", $ev, (string) ($proxy['message'] ?? null) ?: null);
            } elseif ($d->dns_status === 'verified') {
                yield CheckResult::ok('domain', $d->id, $d->name, "{$d->name} passes its DNS check".($d->dns_mode === 'proxied' ? ' (behind the customer\'s Cloudflare)' : '').'.', $ev);
            }
        }
    }
}
