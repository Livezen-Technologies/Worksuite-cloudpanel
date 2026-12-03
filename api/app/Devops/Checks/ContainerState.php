<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Application;
use App\Models\Container;
use App\Models\Server;

/**
 * DEVOPS `container.state`: containers of running apps that are restarting, stopped or unhealthy, from the
 * heartbeat inventory. Restart counts, exit codes and OOM kills arrive with agent 1.3.0 (phase 1c); until then a
 * restart loop is seen as state `restarting`. Containers on an offline server are left to node.heartbeat.
 */
class ContainerState implements Check
{
    public function key(): string { return 'container.state'; }

    public function label(): string { return 'Containers running and healthy'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $limit = (int) config('devops.thresholds.heartbeat_offline_seconds', 180);
        $servers = Server::allTenants()->get()->keyBy('id');
        $apps = Application::allTenants()->whereNotIn('status', ['deleted'])->get(['id', 'name', 'status'])->keyBy('id');

        foreach (Container::allTenants()->orderBy('name')->get() as $c) {
            $server = $servers->get($c->server_id);
            if (! $server || ! $server->last_heartbeat_at || $server->last_heartbeat_at->lt(now()->subSeconds($limit)) || $server->maintenance) {
                continue;
            }
            $app = $c->application_id ? $apps->get($c->application_id) : null;
            $ev = array_filter(['server' => $server->name, 'app' => $app?->name, 'image' => $c->image, 'state' => $c->state, 'health' => $c->health,
                'started_at' => $c->started_at?->toIso8601ZuluString(), 'restart_count' => $c->restart_count ?? null, 'exit_code' => $c->exit_code ?? null,
                'oom_killed' => $c->oom_killed ?? null, 'restart_policy' => \App\Support\ContainerExit::restartPolicy($c),
                'finished_at' => $c->state !== 'running' ? $c->finished_at?->toIso8601ZuluString() : null, 'auto_restart_attempts' => $c->auto_restart_attempts ?: null], fn ($v) => $v !== null);
            $name = $c->name.' on '.$server->name;
            $exit = \App\Support\ContainerExit::classify($c, $app);

            if (($c->oom_killed ?? false) === true) {
                yield CheckResult::fail('container', $c->id, $name, "{$c->name} was killed for running out of memory.", $ev,
                    'The container hit its memory limit. Compare its usage with the limit before raising it, and check the node has room.');
            } elseif ($c->state === 'restarting' || (int) ($c->restart_count ?? 0) >= 5 && $c->state !== 'running') {
                yield CheckResult::fail('container', $c->id, $name, "{$c->name} keeps restarting.", $ev,
                    'Read the container log for the error before it exits, then its configuration (environment, mounts, database reachability).');
            } elseif ($exit['verdict'] === \App\Support\ContainerExit::EXPECTED) {
                // Stopped from the panel, or a one-shot (migrate, init, seed, a job) that finished: never an incident.
                yield CheckResult::ok('container', $c->id, $name, "{$c->name} stopped as expected. ".$exit['label'], $ev);
            } elseif ($app && $app->status === 'running' && in_array($c->state, ['exited', 'dead', 'created'], true)) {
                yield CheckResult::fail('container', $c->id, $name, "{$c->name} is {$c->state} but its app should be running.", $ev,
                    'Read the last log lines for why it stopped. Docker restarts it only when its restart policy allows.');
            } elseif ($c->health === 'unhealthy' && ! \App\Support\ContainerExit::isOneShot($c)) {
                yield CheckResult::warn('container', $c->id, $name, "{$c->name} fails its health check.", $ev,
                    'The process is up but its health check fails: read the health log and the app log.');
            } elseif ($c->state === 'running' || $app) {
                yield CheckResult::ok('container', $c->id, $name, "{$c->name} is {$c->state}".($c->health && $c->health !== 'none' ? " and {$c->health}" : '').'.', $ev);
            }
        }
    }
}
