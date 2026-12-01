<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Certificate;
use App\Models\Domain;

/**
 * DEVOPS `tls.expiry`: each verified domain's active certificate — present, and not close to expiry. Renewal runs
 * daily (certificates:renew), so a certificate inside the window means renewal is failing.
 */
class TlsExpiry implements Check
{
    public function key(): string { return 'tls.expiry'; }

    public function label(): string { return 'Certificates valid and renewing'; }

    public function group(): string { return 'slow'; }

    public function run(): iterable
    {
        $warn = (int) config('devops.thresholds.tls_warn_days', 14);
        $fail = (int) config('devops.thresholds.tls_fail_days', 3);
        $active = Certificate::allTenants()->where('status', 'active')->whereNotNull('expires_at')->orderBy('expires_at')->get()->groupBy('domain_id')->map->last();
        $latestError = Certificate::allTenants()->whereNotNull('last_error')->orderBy('updated_at')->get()->groupBy('domain_id')->map->last();

        foreach (Domain::allTenants()->where('dns_status', 'verified')->orderBy('name')->get() as $d) {
            $c = $active->get($d->id);
            $err = $latestError->get($d->id)?->last_error;
            if (! $c) {
                yield CheckResult::warn('domain', $d->id, $d->name, "{$d->name} is verified but has no active certificate.", array_filter(['last_error' => $err ? mb_substr($err, 0, 300) : null]),
                    'Issuance has not succeeded. Read the certificate error on the domain; CAA records and a proxied record during HTTP-01 are the usual causes.');

                continue;
            }
            $days = (int) floor(now()->diffInDays($c->expires_at, false));
            $ev = array_filter(['expires_at' => $c->expires_at->toIso8601ZuluString(), 'days_left' => $days, 'issuer' => $c->issuer, 'last_error' => $err ? mb_substr($err, 0, 300) : null], fn ($v) => $v !== null);
            if ($days <= $fail) {
                yield CheckResult::fail('domain', $d->id, $d->name, "{$d->name}: the certificate ".($days < 0 ? 'has expired' : "expires in {$days} days").'.', $ev, 'Renewal is failing. Read the certificate error and renew by hand once it is fixed.');
            } elseif ($days <= $warn) {
                yield CheckResult::warn('domain', $d->id, $d->name, "{$d->name}: the certificate expires in {$days} days.", $ev, 'Renewal normally runs 30 days ahead; this one has not renewed. Read the certificate error.');
            } else {
                yield CheckResult::ok('domain', $d->id, $d->name, "{$d->name}: certificate valid for {$days} days.", $ev);
            }
        }
    }
}
