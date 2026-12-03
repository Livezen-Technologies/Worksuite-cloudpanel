<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Metric;
use App\Models\Server;

/**
 * DEVOPS `node.disk`: every reported mount's use, and the root disk's time to full from the last day of samples.
 *
 * The time-to-full is a least-squares line through the root disk's percentage (the `metrics` table keeps the root
 * figure; other mounts have no history yet). The Download Center's backups filled 149.56.27.130 on 2026-11-22
 * at a few per cent a day: a fixed 85% alert gives hours, a forecast gives days.
 */
class NodeDisk implements Check
{
    public function key(): string { return 'node.disk'; }

    public function label(): string { return 'Disk use and time to full'; }

    public function group(): string { return 'slow'; }

    public function run(): iterable
    {
        $t = (array) config('devops.thresholds');
        foreach (Server::allTenants()->whereNotNull('last_heartbeat_at')->orderBy('name')->get() as $s) {
            $mounts = $s->disks ?: [['mount' => '/', 'used_pct' => (float) $s->disk_pct, 'size_mb' => (int) $s->disk_gb * 1024, 'used_mb' => null]];
            $worst = null;
            foreach ($mounts as $m) {
                if ($worst === null || (float) $m['used_pct'] > (float) $worst['used_pct']) {
                    $worst = $m;
                }
            }
            $ttf = self::hoursToFull($s->id, (int) ($t['disk_ttf_window_hours'] ?? 24));
            $ev = ['mounts' => array_map(fn ($m) => ['mount' => $m['mount'], 'used_pct' => (float) $m['used_pct'], 'size_mb' => $m['size_mb'] ?? null], $mounts),
                'root_hours_to_full' => $ttf['hours'], 'root_growth_pct_per_day' => $ttf['per_day'], 'samples' => $ttf['samples']];
            $pct = (float) ($worst['used_pct'] ?? 0);
            $where = ($worst['mount'] ?? '/') === '/' ? '/' : $worst['mount'];
            $advice = 'Find what grows with `du -xh --max-depth=2 '.$where.' | sort -h | tail` (backups and Docker images are the usual cause), and check the retention of any backup job writing there.';

            if ($pct >= (float) $t['disk_fail_pct']) {
                yield CheckResult::fail('server', $s->id, $s->name, "{$s->name}: {$where} is {$pct}% full.", $ev, $advice);
            } elseif ($ttf['hours'] !== null && $ttf['hours'] <= (float) $t['disk_ttf_fail_hours']) {
                yield CheckResult::fail('server', $s->id, $s->name, "{$s->name}: / will be full in about ".self::hours($ttf['hours']).' at the current rate.', $ev, $advice);
            } elseif ($pct >= (float) $t['disk_warn_pct']) {
                yield CheckResult::warn('server', $s->id, $s->name, "{$s->name}: {$where} is {$pct}% full.", $ev, $advice);
            } elseif ($ttf['hours'] !== null && $ttf['hours'] <= (float) $t['disk_ttf_warn_hours']) {
                yield CheckResult::warn('server', $s->id, $s->name, "{$s->name}: / will be full in about ".self::hours($ttf['hours']).' at the current rate.', $ev, $advice);
            } else {
                yield CheckResult::ok('server', $s->id, $s->name, "{$s->name}: fullest mount {$where} at {$pct}%.", $ev);
            }
        }
    }

    /** @return array{hours: ?float, per_day: ?float, samples: int} */
    public static function hoursToFull(string $serverId, int $windowHours): array
    {
        $rows = Metric::query()->where('server_id', $serverId)->whereNull('container_id')
            ->where('recorded_at', '>=', now()->subHours(max(1, $windowHours)))->orderBy('recorded_at')
            ->get(['recorded_at', 'disk_pct']);
        $n = $rows->count();
        if ($n < 6) {
            return ['hours' => null, 'per_day' => null, 'samples' => $n];
        }
        $t0 = $rows->first()->recorded_at->getTimestamp();
        $span = $rows->last()->recorded_at->getTimestamp() - $t0;
        if ($span < 3 * 3600) {
            return ['hours' => null, 'per_day' => null, 'samples' => $n];   // too short a window to call a trend
        }
        $sx = $sy = $sxx = $sxy = 0.0;
        foreach ($rows as $r) {
            $x = ($r->recorded_at->getTimestamp() - $t0) / 3600;
            $y = (float) $r->disk_pct;
            $sx += $x; $sy += $y; $sxx += $x * $x; $sxy += $x * $y;
        }
        $den = $n * $sxx - $sx * $sx;
        if ($den == 0.0) {
            return ['hours' => null, 'per_day' => null, 'samples' => $n];
        }
        $slope = ($n * $sxy - $sx * $sy) / $den;                 // percentage points per hour
        $last = (float) $rows->last()->disk_pct;
        $perDay = round($slope * 24, 2);
        if ($slope <= 0.01) {                                  // flat or shrinking: no forecast
            return ['hours' => null, 'per_day' => $perDay, 'samples' => $n];
        }

        return ['hours' => round(max(0, 100 - $last) / $slope, 1), 'per_day' => $perDay, 'samples' => $n];
    }

    private static function hours(float $h): string
    {
        return $h < 48 ? ((int) round($h)).' h' : ((int) round($h / 24)).' days';
    }
}
