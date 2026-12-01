<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Container;

/**
 * DEVOPS `container.db_memory`: database containers close to their memory limit. On 2026-11-29 the PMM
 * pre-update backup pushed db-ent-pmm-db over its 1 GiB cgroup limit and the kernel killed MariaDB; computerage's
 * database sat at ~993 MiB of 1 GiB. Usage is the heartbeat's mem_mb; the limit is the panel's spec.memory_mb.
 */
class ContainerDbMemory implements Check
{
    private const DB_IMAGES = '/(^|\/)(mariadb|mysql|postgres|postgis|mongo|redis|valkey|keydb)(:|@|$)/i';

    public function key(): string { return 'container.db_memory'; }

    public function label(): string { return 'Databases below their memory limit'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $warn = (float) config('devops.thresholds.db_memory_warn_pct', 90);
        $fail = (float) config('devops.thresholds.db_memory_fail_pct', 97);
        foreach (Container::allTenants()->where('state', 'running')->orderBy('name')->get() as $c) {
            $limit = (int) (($c->spec ?? [])['memory_mb'] ?? 0);
            if ($limit <= 0 || ! preg_match(self::DB_IMAGES, (string) $c->image)) {
                continue;
            }
            $used = (float) $c->mem_mb;
            $pct = round($used / $limit * 100, 1);
            $ev = ['image' => $c->image, 'used_mb' => $used, 'limit_mb' => $limit, 'used_pct' => $pct];
            $advice = 'Close to the cgroup limit the kernel kills the database (a backup or a large query is enough). Raise the limit after checking the node has free memory, or tune the buffer pool below the limit.';
            if ($pct >= $fail) {
                yield CheckResult::fail('container', $c->id, $c->name, "{$c->name} uses {$pct}% of its {$limit} MB memory limit.", $ev, $advice);
            } elseif ($pct >= $warn) {
                yield CheckResult::warn('container', $c->id, $c->name, "{$c->name} uses {$pct}% of its {$limit} MB memory limit.", $ev, $advice);
            } else {
                yield CheckResult::ok('container', $c->id, $c->name, "{$c->name} uses {$pct}% of {$limit} MB.", $ev);
            }
        }
    }
}
