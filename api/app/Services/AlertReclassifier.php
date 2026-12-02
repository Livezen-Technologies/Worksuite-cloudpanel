<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Application;
use App\Models\Container;
use App\Models\Server;
use App\Support\ContainerExit;

/**
 * One-off clean-up for alerts raised before containers were classified (docs/attention-approvals/PLAN.md D12):
 * resolves open container alerts that the new rules would never raise, and lowers unhealthy-container alerts
 * that were raised or escalated as critical/emergency to warning. Reads first; changes only with apply().
 */
class AlertReclassifier
{
    /**
     * @return list<array{alert_id: string, organization_id: ?string, title: string, severity: string, action: string, to: ?string, reason: string, exit_code: ?int, restart_policy: ?string, server: ?string, agent_version: ?string}>
     */
    public function plan(?string $organizationId = null): array
    {
        $rows = [];
        $alerts = Alert::allTenants()->whereIn('status', ['open', 'acknowledged'])
            ->whereRaw('LOWER(resource_type) = ?', ['container'])
            ->when($organizationId, fn ($q, $v) => $q->where('organization_id', $v))
            ->orderBy('created_at')->get();
        $containers = Container::allTenants()->whereIn('id', $alerts->pluck('resource_id')->filter()->unique())->get()->keyBy('id');
        $apps = Application::allTenants()->whereIn('id', $containers->pluck('application_id')->filter()->unique())->get()->keyBy('id');
        $servers = Server::allTenants()->whereIn('id', $containers->pluck('server_id')->filter()->unique())->get(['id', 'name', 'agent_version'])->keyBy('id');

        foreach ($alerts as $a) {
            $c = $a->resource_id ? $containers->get($a->resource_id) : null;
            $row = ['alert_id' => $a->id, 'organization_id' => $a->organization_id, 'title' => (string) $a->title, 'severity' => (string) $a->severity, 'to' => null,
                'exit_code' => null, 'restart_policy' => null, 'server' => null, 'agent_version' => null];
            if ($c) {
                $srv = $servers->get($c->server_id);
                $facts = ContainerExit::facts($c);
                $row = array_merge($row, ['exit_code' => $facts['exit_code'], 'restart_policy' => $facts['restart_policy'],
                    'server' => $srv?->name, 'agent_version' => $srv?->agent_version]);
            }
            if (! $c) {
                $rows[] = $row + ['action' => 'resolve', 'reason' => 'The container no longer exists.'];

                continue;
            }
            $exit = ContainerExit::classify($c, $c->application_id ? $apps->get($c->application_id) : null);
            if ($exit['verdict'] === ContainerExit::EXPECTED) {
                $rows[] = $row + ['action' => 'resolve', 'reason' => 'Stopped as expected: '.$exit['label']];
            } elseif ($exit['verdict'] === ContainerExit::RUNNING && $c->health !== 'unhealthy') {
                $rows[] = $row + ['action' => 'resolve', 'reason' => "Now {$c->state}".($c->health ? " and {$c->health}" : '').'.'];
            } elseif ($exit['verdict'] === ContainerExit::RUNNING && ContainerExit::isOneShot($c)) {
                $rows[] = $row + ['action' => 'resolve', 'reason' => 'A one-shot container: its health check is not a finding.'];
            } elseif ($exit['verdict'] === ContainerExit::RUNNING && in_array($a->severity, ['critical', 'emergency'], true)) {
                $rows[] = array_merge($row, ['action' => 'downgrade', 'to' => 'warning', 'reason' => 'Running but unhealthy: High (warning), never critical or emergency.']);
            } else {
                $why = $exit['verdict'] === ContainerExit::UNEXPECTED ? 'Unexpected exit: '.$exit['label'] : 'Unhealthy, already a warning.';
                if ($exit['reason'] === 'exit_code_unknown') {
                    // Nothing to prove it either way: unchanged until the server's agent reports the exit detail.
                    $why = 'Exit code not reported by '.($row['server'] ?? 'its server').' (agent '.($row['agent_version'] ?: 'unknown')
                        .'); update the agent to '.ContainerExit::REPORTING_AGENT.' or newer and run this again.';
                }
                $rows[] = $row + ['action' => 'keep', 'reason' => $why];
            }
        }

        return $rows;
    }

    /** @return array{resolved: int, downgraded: int} */
    public function apply(array $rows): array
    {
        $done = ['resolved' => 0, 'downgraded' => 0];
        foreach ($rows as $r) {
            $a = Alert::allTenants()->whereKey($r['alert_id'])->whereIn('status', ['open', 'acknowledged'])->first();
            if (! $a) {
                continue;
            }
            if ($r['action'] === 'resolve') {
                $a->forceFill(['status' => 'resolved', 'resolved_at' => now(), 'message' => trim(($a->message ? $a->message.' ' : '').'Closed by attention:reclassify-alerts: '.$r['reason'])])->save();
                $done['resolved']++;
            } elseif ($r['action'] === 'downgrade') {
                $a->forceFill(['severity' => $r['to'], 'escalated_at' => null])->save();
                $done['downgraded']++;
            } else {
                continue;
            }
            app(AuditLogger::class)->log('alert.reclassified', 'alert', $a->id, ['action' => $r['action'], 'to' => $r['to'], 'reason' => $r['reason'], 'severity' => $r['severity']],
                $a->organization_id, null, 'system');
        }

        return $done;
    }
}
