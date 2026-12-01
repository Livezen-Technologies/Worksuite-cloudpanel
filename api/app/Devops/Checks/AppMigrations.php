<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Devops\MonitorClient;
use App\Models\EnterpriseDeployment;

/**
 * DEVOPS `app.migrations`: WorkSuite servers whose code ships migrations their database has not run.
 *
 * The 2026-12-01 incident: `spark migrate --all` exits 0 when a migration throws. PMM and Computer Age stopped at
 * 1,073 of 1,102 migrations (SalonRateCards, 2026-11-28-120000), app.worksuite.lk and the demo too, and every
 * deploy and update reported success for three days.
 *
 * - Enterprise servers: the `migrations` block of `enterprise:status --json`, which the panel already runs in the
 *   container on its usual cadence (app_status). Needs worksuite Setup 1.7.0; an older image reports `unknown`.
 * - Other servers (config devops.monitor_targets): the signed `GET /api/health?detail=migrations`
 *   (WS-MONITOR-HMAC). An older release or a missing secret reports `unknown` with the reason, never a failure.
 */
class AppMigrations implements Check
{
    public function __construct(private MonitorClient $client) {}

    public function key(): string { return 'app.migrations'; }

    public function label(): string { return 'WorkSuite migrations all applied'; }

    public function group(): string { return 'slow'; }

    public function run(): iterable
    {
        foreach (EnterpriseDeployment::query()->where('status', 'active')->orderBy('slug')->get() as $dep) {
            $name = $dep->slug ?: $dep->hostname;
            $status = (array) ($dep->app_status ?? []);
            $ev = ['source' => 'enterprise:status', 'version' => $status['version'] ?? null, 'commit' => $status['commit'] ?? null,
                'checked_at' => $dep->status_checked_at?->toIso8601ZuluString()];
            if (! is_array($status['migrations'] ?? null)) {
                yield CheckResult::unknown('enterprise_deployment', $dep->id, $name,
                    $status === [] ? "{$name}: no status reported yet." : "{$name}: this release does not report migrations yet (needs WorkSuite Setup 1.7.0).", $ev);

                continue;
            }
            yield $this->judge('enterprise_deployment', $dep->id, $name, $status['migrations'], $ev);
        }

        $secret = (string) config('devops.monitor_secret');
        foreach (MonitorClient::targets() as $name => $url) {
            $ev = ['source' => 'signed /api/health', 'url' => $url];
            if (strlen($secret) < 32) {
                yield CheckResult::unknown('monitor_target', $name, $name, "{$name}: DEVOPS_MONITOR_SECRET is not set (at least 32 characters).", $ev);

                continue;
            }
            $r = $this->client->migrations($url, $secret);
            $ev += array_filter(['version' => $r['version'] ?? null, 'http_status' => $r['http_status'] ?? null, 'message' => $r['message'] ?? null]);
            yield match ($r['state']) {
                'ok' => $this->judge('monitor_target', $name, $name, $r['migrations'], $ev),
                'unsupported' => CheckResult::unknown('monitor_target', $name, $name, "{$name}: this release does not report migrations yet (needs WorkSuite Core 1.97.0).", $ev),
                'refused' => CheckResult::unknown('monitor_target', $name, $name, "{$name}: the server refused the signed request; its monitor.secret is missing or differs.", $ev),
                default => CheckResult::unknown('monitor_target', $name, $name, "{$name}: could not be asked (".($r['message'] ?? 'error').').', $ev),
            };
        }
    }

    private function judge(string $type, string $id, string $name, array $m, array $ev): CheckResult
    {
        $ev += ['applied' => (int) ($m['applied'] ?? 0), 'pending' => (int) ($m['pending'] ?? 0), 'total' => (int) ($m['total'] ?? 0),
            'latest' => $m['latest'] ?? null, 'pending_list' => array_slice((array) ($m['pending_list'] ?? []), 0, 20)];
        if (($m['status'] ?? null) === 'error') {
            return CheckResult::unknown($type, $id, $name, "{$name}: the server could not read its migration state.", $ev + ['message' => $m['message'] ?? null]);
        }
        $pending = (int) ($m['pending'] ?? 0);
        if ($pending > 0) {
            $first = (string) (($m['pending_list'] ?? [])[0] ?? '');

            return CheckResult::fail($type, $id, $name, "{$name}: {$pending} migration(s) have not run".($first !== '' ? ", from {$first}" : '').'.', $ev,
                'The code is newer than the schema. Take a dump, rehearse on a copy, then run `spark migrate --all` and confirm `spark migrate:pending` exits 0. The first pending migration is usually the one that failed.');
        }

        return CheckResult::ok($type, $id, $name, "{$name}: all {$ev['applied']} migrations applied.", $ev);
    }
}
