<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\Server;

/** DEVOPS `node.heartbeat`: every enrolled server's agent reports, and Docker answers it. Read only. */
class NodeHeartbeat implements Check
{
    public function key(): string { return 'node.heartbeat'; }

    public function label(): string { return 'Server agent and Docker reporting'; }

    public function group(): string { return 'fast'; }

    public function run(): iterable
    {
        $limit = (int) config('devops.thresholds.heartbeat_offline_seconds', 180);
        foreach (Server::allTenants()->whereNotNull('last_heartbeat_at')->orderBy('name')->get() as $s) {
            $age = (int) $s->last_heartbeat_at->diffInSeconds(now(), true);
            $ev = ['last_heartbeat_at' => $s->last_heartbeat_at->toIso8601ZuluString(), 'age_seconds' => $age, 'agent_version' => $s->agent_version, 'ip' => $s->ip];
            if ($s->maintenance) {
                yield CheckResult::unknown('server', $s->id, $s->name, "{$s->name} is in maintenance.", $ev);
            } elseif ($age > $limit) {
                yield CheckResult::fail('server', $s->id, $s->name, "{$s->name} stopped reporting ".self::ago($age).' ago.', $ev,
                    'The agent has not sent a heartbeat. Check that the server is up and `dockermgr-agent` is running. Nothing is sent to an offline server.');
            } elseif ($s->docker_error) {
                yield CheckResult::fail('server', $s->id, $s->name, "Docker on {$s->name} does not answer the agent.", $ev + ['docker_error' => mb_substr((string) $s->docker_error, 0, 300)],
                    'The agent is up but cannot reach the Docker Engine. Check `systemctl status docker` on the server.');
            } else {
                yield CheckResult::ok('server', $s->id, $s->name, "{$s->name} reported ".self::ago($age).' ago.', $ev);
            }
        }
    }

    public static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => "{$seconds} s",
            $seconds < 7200 => intdiv($seconds, 60).' min',
            $seconds < 172800 => intdiv($seconds, 3600).' h',
            default => intdiv($seconds, 86400).' days',
        };
    }
}
