<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\EnterpriseDeployment;
use App\Models\EnterpriseUpdate;

/** DEVOPS `enterprise.update`: each enterprise server's latest update of the last week — failed, rolled back or stuck. */
class EnterpriseUpdates implements Check
{
    private const ACTIVE = ['backing_up', 'deploying', 'rolling_back', 'restoring_data'];

    public function key(): string { return 'enterprise.update'; }

    public function label(): string { return 'Enterprise updates'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $stuck = (int) config('devops.thresholds.enterprise_update_stuck_minutes', 120);
        $deps = EnterpriseDeployment::query()->whereIn('status', ['active', 'configuring', 'awaiting_setup'])->get()->keyBy('id');
        $latest = EnterpriseUpdate::query()->whereIn('enterprise_deployment_id', $deps->keys()->all())->where('created_at', '>=', now()->subDays(7))
            ->orderBy('created_at')->get()->groupBy('enterprise_deployment_id')->map->last();

        foreach ($latest as $depId => $u) {
            $dep = $deps->get($depId);
            $name = $dep->slug ?? $dep->hostname ?? $depId;
            $since = $u->started_at ?? $u->created_at;
            $ev = array_filter(['update_id' => $u->id, 'from' => $u->from_version, 'to' => $u->to_version, 'status' => $u->status, 'trigger' => $u->trigger,
                'error' => $u->error, 'started_at' => $since?->toIso8601ZuluString(), 'finished_at' => $u->finished_at?->toIso8601ZuluString()], fn ($v) => $v !== null);

            if (in_array($u->status, self::ACTIVE, true) && $since && $since->lt(now()->subMinutes($stuck))) {
                yield CheckResult::fail('enterprise_deployment', $dep->id, $name, "{$name}: an update to {$u->to_version} has been {$u->status} since ".$since->diffForHumans().'.', $ev,
                    'Open the update in the deployment\'s Updates tab to see the step it waits on.');
            } elseif ($u->status === 'failed') {
                yield CheckResult::fail('enterprise_deployment', $dep->id, $name, "{$name}: the update to {$u->to_version} failed.", $ev,
                    'Read the update log. When the rollback failed too, restore the pre-update backup.');
            } elseif ($u->status === 'rolled_back') {
                yield CheckResult::warn('enterprise_deployment', $dep->id, $name, "{$name}: the update to {$u->to_version} was rolled back to {$u->from_version}.", $ev);
            } else {
                yield CheckResult::ok('enterprise_deployment', $dep->id, $name, "{$name}: latest update {$u->status}.", $ev);
            }
        }
    }
}
