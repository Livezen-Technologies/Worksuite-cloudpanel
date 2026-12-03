<?php

namespace App\Devops\Checks;

use App\Contracts\DomainProbe;
use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Domain;

/**
 * DEVOPS `domain.redirects`: every verified domain's front page over http and https, following redirects one hop
 * at a time, so a loop is caught whatever causes it (Cloudflare Flexible, an app redirecting to itself, a
 * www/non-www pair pointing at each other). Read only: plain GETs of /.
 */
class DomainRedirects implements Check
{
    public function __construct(private DomainProbe $probe) {}

    public function key(): string { return 'domain.redirects'; }

    public function label(): string { return 'No redirect loops'; }

    public function group(): string { return 'slow'; }

    public function run(): iterable
    {
        $max = (int) config('devops.thresholds.redirect_max_hops', 10);
        foreach (Domain::allTenants()->where('dns_status', 'verified')->where('wildcard', false)->orderBy('name')->get() as $d) {
            $bad = null;
            $chains = [];
            foreach (['https', 'http'] as $scheme) {
                $t = $this->probe->redirects("{$scheme}://{$d->name}/", $max);
                $chains[$scheme] = ['outcome' => $t['outcome'], 'final_status' => $t['final_status'],
                    'hops' => array_map(fn ($h) => ($h['status'] ?? '?').' '.$h['url'].($h['location'] ? ' → '.$h['location'] : ''), array_slice($t['hops'], 0, $max + 1))]
                    + (isset($t['error']) ? ['error' => mb_substr($t['error'], 0, 200)] : []);
                if (in_array($t['outcome'], ['loop', 'too_many'], true)) {
                    $bad ??= [$scheme, $t['outcome']];
                }
            }
            if ($bad) {
                [$scheme, $outcome] = $bad;
                yield CheckResult::fail('domain', $d->id, $d->name,
                    "{$d->name}: {$scheme}:// ".($outcome === 'loop' ? 'redirects in a loop' : "redirects more than {$max} times").'.', ['chains' => $chains],
                    'Visitors get ERR_TOO_MANY_REDIRECTS. Behind Cloudflare the usual cause is SSL/TLS mode Flexible (set Full (strict)); otherwise compare the app\'s own HTTPS and www redirects with the platform\'s.');
            } elseif ($chains['https']['outcome'] === 'error' && $chains['http']['outcome'] === 'error') {
                yield CheckResult::unknown('domain', $d->id, $d->name, "{$d->name}: could not be reached to follow its redirects.", ['chains' => $chains]);
            } else {
                yield CheckResult::ok('domain', $d->id, $d->name, "{$d->name}: redirects end (https {$chains['https']['final_status']}, http {$chains['http']['final_status']}).", ['chains' => $chains]);
            }
        }
    }
}
