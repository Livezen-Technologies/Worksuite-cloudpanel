<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Application;
use App\Models\Deployment;

/**
 * DEVOPS `deployment.recent`: each app's latest deployment of the last week — failed, rolled back, or stuck in a
 * running state for longer than any deploy should take.
 */
class DeploymentRecent implements Check
{
    private const ACTIVE = ['queued', 'running', 'building', 'deploying', 'pending'];

    public function key(): string { return 'deployment.recent'; }

    public function label(): string { return 'Latest deployment of each app'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $stuck = (int) config('devops.thresholds.deployment_stuck_minutes', 60);
        $latest = Deployment::allTenants()->where('created_at', '>=', now()->subDays(7))->orderBy('created_at')->get()->groupBy('application_id')->map->last();
        $apps = Application::allTenants()->whereIn('id', $latest->keys()->filter()->all())->get(['id', 'name', 'status'])->keyBy('id');

        foreach ($latest as $appId => $d) {
            $app = $apps->get($appId);
            if (! $app || $app->status === 'deleted') {
                continue;
            }
            $since = $d->started_at ?? $d->created_at;
            $ev = array_filter(['deployment_id' => $d->id, 'status' => $d->status, 'source' => $d->source, 'strategy' => $d->strategy, 'image' => $d->image,
                'started_at' => $since?->toIso8601ZuluString(), 'finished_at' => $d->finished_at?->toIso8601ZuluString(),
                'log_tail' => $d->logs_tail ? mb_substr((string) $d->logs_tail, -1500) : null], fn ($v) => $v !== null);

            if (in_array($d->status, self::ACTIVE, true) && $since && $since->lt(now()->subMinutes($stuck))) {
                yield CheckResult::fail('application', $app->id, $app->name, "{$app->name}: a deployment has been {$d->status} since ".$since->diffForHumans().'.', $ev,
                    'A deploy should finish in minutes. Open the deployment job to see the stage it waits on (agent offline, build queue, health check).');
            } elseif ($d->status === 'failed') {
                yield CheckResult::warn('application', $app->id, $app->name, "{$app->name}: the latest deployment failed.", $ev,
                    'The previous release keeps serving. Read the deployment log for the failing stage.');
            } elseif ($d->status === 'rolled_back') {
                yield CheckResult::warn('application', $app->id, $app->name, "{$app->name}: the latest deployment was rolled back.", $ev,
                    'The new release failed its health check and the previous one was restored.');
            } else {
                yield CheckResult::ok('application', $app->id, $app->name, "{$app->name}: latest deployment {$d->status}.", $ev);
            }
        }
    }
}
