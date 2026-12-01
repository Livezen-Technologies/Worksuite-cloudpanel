<?php

namespace App\Devops;

use App\Models\Alert;
use App\Models\DevopsCheckResult;
use App\Models\NotificationChannel;
use App\Services\Auth\WscStaffSso;
use App\Services\NotificationService;
use Illuminate\Support\Str;

/**
 * DEVOPS phase 1a: runs the checks, keeps the latest result per target, and turns a failing result into an
 * incident (an `alerts` row with source = devops) in the staff organisation.
 *
 * - warn/fail: opens the incident, or updates the open one (evidence, occurrences, last seen; warn → fail raises
 *   its severity, it never lowers it while open).
 * - ok: resolves the open incident.
 * - unknown: stored, never an incident (an older release that does not report it, no data yet).
 * - a target that is gone (server removed, domain deleted): its result is dropped and its incident resolved.
 *
 * Incidents belong to the staff organisation, whoever owns the resource, so customers never see infrastructure
 * findings. Read only towards the fleet: nothing here dispatches a command or calls a model.
 */
class CheckRunner
{
    public const SEVERITY = [CheckResult::WARN => 'warning', CheckResult::FAIL => 'critical'];

    public function __construct(private NotificationService $notifications) {}

    /** @return array<string, class-string<Check>> */
    public static function registry(): array
    {
        $out = [];
        foreach ((array) config('devops.checks', []) as $class) {
            $out[app($class)->key()] = $class;
        }

        return $out;
    }

    public function organizationId(): ?string
    {
        if ($id = config('devops.organization_id')) {
            return (string) $id;
        }
        try {
            return app(WscStaffSso::class)->staffOrganizationId();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  string|null  $group  fast|slow|null (all)
     * @param  string|null  $only  one check key
     * @return array{checks:int, ok:int, warn:int, fail:int, unknown:int, opened:int, resolved:int, errors:list<string>}
     */
    public function run(?string $group = null, ?string $only = null): array
    {
        $stats = ['checks' => 0, 'ok' => 0, 'warn' => 0, 'fail' => 0, 'unknown' => 0, 'opened' => 0, 'resolved' => 0, 'errors' => []];
        $org = $this->organizationId();
        if (! $org) {
            $stats['errors'][] = 'CloudPanel has no staff organisation yet (set WSC_STAFF_ORGANIZATION_ID or DEVOPS_ORGANIZATION_ID).';

            return $stats;
        }

        foreach (self::registry() as $key => $class) {
            if ($only !== null && $key !== $only) {
                continue;
            }
            $check = app($class);
            if ($only === null && $group !== null && $check->group() !== $group) {
                continue;
            }
            $stats['checks']++;
            $this->runOne($check, $org, $stats);
        }

        return $stats;
    }

    private function runOne(Check $check, string $org, array &$stats): void
    {
        $seen = [];
        try {
            $results = [];
            foreach ($check->run() as $r) {
                $results[] = $r;
            }
        } catch (\Throwable $e) {
            report($e);
            $stats['errors'][] = "{$check->key()}: {$e->getMessage()}";
            $results = [CheckResult::unknown('check', $check->key(), $check->label(), 'The check could not run: '.Str::limit($e->getMessage(), 300))];
        }

        foreach ($results as $r) {
            $seen[$r->targetType.'|'.$r->targetId] = true;
            $stats[$r->status] = ($stats[$r->status] ?? 0) + 1;
            $this->record($check, $org, $r, $stats);
        }

        // Targets that no longer exist: drop their result and close their incident.
        foreach (DevopsCheckResult::allTenants()->where('check_key', $check->key())->get() as $row) {
            if (! isset($seen[$row->target_type.'|'.$row->target_id])) {
                $stats['resolved'] += $this->resolve($this->fingerprint($check->key(), $row->target_type, $row->target_id), 'The target no longer exists.');
                $row->delete();
            }
        }
    }

    private function record(Check $check, string $org, CheckResult $r, array &$stats): void
    {
        $now = now();
        $row = DevopsCheckResult::allTenants()->firstOrNew(['check_key' => $check->key(), 'target_type' => $r->targetType, 'target_id' => $r->targetId]);
        $row->fill([
            'organization_id' => $org,
            'target_name' => $r->targetName ? Str::limit($r->targetName, 250, '') : null,
            'status' => $r->status,
            'summary' => Str::limit($r->summary, 495),
            'advice' => $r->advice,
            'evidence' => $r->evidence ?: null,
            'checked_at' => $now,
        ]);
        if ($r->status === CheckResult::OK) {
            $row->last_ok_at = $now;
        }

        $fp = $this->fingerprint($check->key(), $r->targetType, $r->targetId);
        if ($r->failing()) {
            [$alert, $opened] = $this->open($check, $org, $fp, $r);
            $row->alert_id = $alert->id;
            $stats['opened'] += (int) $opened;
        } elseif ($r->status === CheckResult::OK) {
            $stats['resolved'] += $this->resolve($fp);
            $row->alert_id = null;
        }
        $row->save();
    }

    /** @return array{0: Alert, 1: bool} */
    private function open(Check $check, string $org, string $fp, CheckResult $r): array
    {
        $severity = self::SEVERITY[$r->status];
        $existing = Alert::allTenants()->where('source', 'devops')->where('fingerprint', $fp)->whereIn('status', ['open', 'acknowledged'])->first();
        if ($existing) {
            $raise = $severity === 'critical' && $existing->severity === 'warning';
            $existing->forceFill([
                'title' => Str::limit($r->summary, 250),
                'message' => $r->advice,
                'evidence' => $r->evidence ?: null,
                'occurrences' => (int) $existing->occurrences + 1,
                'last_seen_at' => now(),
            ] + ($raise ? ['severity' => 'critical'] : []))->save();
            if ($raise) {
                $this->notify($org, $existing, 'Worse: ');
            }

            return [$existing, false];
        }

        $alert = Alert::allTenants()->create([
            'organization_id' => $org,
            'source' => 'devops',
            'check_key' => $check->key(),
            'fingerprint' => $fp,
            'resource_type' => $r->targetType,
            'resource_id' => Str::isUuid($r->targetId) ? $r->targetId : null,
            'severity' => $severity,
            'title' => Str::limit($r->summary, 250),
            'message' => $r->advice,
            'evidence' => $r->evidence ?: null,
            'status' => 'open',
            'occurrences' => 1,
            'last_seen_at' => now(),
        ]);
        $this->notify($org, $alert, '');
        // Phase 1b: optional analysis of a new critical incident (DEVOPS_AUTO_ANALYZE, off by default; budgeted).
        if ($severity === 'critical' && config('devops.auto_analyze')) {
            rescue(fn () => app(\App\Devops\Ai\DevopsAnalyst::class)->analyze($alert), report: false);
        }

        return [$alert, true];
    }

    private function resolve(string $fp, ?string $why = null): int
    {
        $n = 0;
        foreach (Alert::allTenants()->where('source', 'devops')->where('fingerprint', $fp)->whereIn('status', ['open', 'acknowledged'])->get() as $a) {
            $a->forceFill(['status' => 'resolved', 'resolved_at' => now()] + ($why ? ['message' => trim(($a->message ? $a->message.' ' : '').$why)] : []))->save();
            $n++;
        }

        return $n;
    }

    private function notify(string $org, Alert $alert, string $prefix): void
    {
        if (! config('devops.notify')) {
            return;
        }
        foreach (NotificationChannel::allTenants()->where('organization_id', $org)->where('enabled', true)->get() as $channel) {
            try {
                $this->notifications->send($channel, $prefix.'['.strtoupper($alert->severity).'] '.$alert->title, (string) ($alert->message ?? ''), ['alert_id' => $alert->id, 'source' => 'devops']);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function fingerprint(string $check, string $type, string $id): string
    {
        return Str::limit("devops:{$check}:{$type}:{$id}", 190, '');
    }
}
