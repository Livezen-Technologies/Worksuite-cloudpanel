<?php

namespace App\Devops\Checks;

use App\Devops\Check;
use App\Devops\CheckResult;
use App\Models\BackupJob;
use App\Models\BackupPolicy;
use App\Services\BackupService;

/**
 * DEVOPS `backup.health`: each enabled backup policy — its schedule kept, its last run good, and a restore test
 * that passed recently (a backup never restored is a hope, as the 2026-12-01 License Manager drill showed).
 */
class BackupHealth implements Check
{
    public function key(): string { return 'backup.health'; }

    public function label(): string { return 'Backups running and restorable'; }

    public function group(): string { return 'slow'; }

    public function run(): iterable
    {
        $maxAge = (int) config('devops.thresholds.restore_test_max_age_days', 35);
        foreach (BackupPolicy::allTenants()->where('enabled', true)->orderBy('name')->get() as $p) {
            $tested = $p->last_restore_test_at ? \Illuminate\Support\Carbon::parse($p->last_restore_test_at) : null;
            $last = BackupJob::allTenants()->where('backup_policy_id', $p->id)->orderByDesc('created_at')->first();
            ['overdue' => $overdue, 'last_success_at' => $lastOk] = BackupService::overdue($p);
            $ev = array_filter(['last_status' => $last?->status, 'last_run_at' => $last?->created_at?->toIso8601ZuluString(), 'last_error' => $last?->error ? mb_substr($last->error, 0, 400) : null,
                'last_success_at' => $lastOk?->toIso8601ZuluString(), 'restore_test_status' => $p->last_restore_test_status, 'restore_tested_at' => $tested?->toIso8601ZuluString(),
                'schedule' => $p->schedule, 'destination' => $p->destination], fn ($v) => $v !== null);

            if ($overdue) {
                yield CheckResult::fail('backup_policy', $p->id, $p->name, "Backup {$p->name} has not completed for two scheduled runs.", $ev,
                    'The scheduler, the agent or the destination has stopped. Read the last job\'s error, check the destination has space and its credentials still work.');
            } elseif ($last?->status === 'failed') {
                yield CheckResult::warn('backup_policy', $p->id, $p->name, "Backup {$p->name}: the last run failed.", $ev, 'Read the job error. The next scheduled run retries.');
            } elseif ($p->last_restore_test_status === 'failed') {
                yield CheckResult::warn('backup_policy', $p->id, $p->name, "Backup {$p->name}: the last restore test failed.", $ev,
                    'A backup that does not restore is not a backup. Read the restore test log (permissions on the scratch path are a common cause).');
            } elseif ($p->restore_test_schedule && (! $tested || $tested->lt(now()->subDays($maxAge)))) {
                yield CheckResult::warn('backup_policy', $p->id, $p->name, "Backup {$p->name} has no passing restore test in {$maxAge} days.", $ev, 'Run a restore test from the backup policy.');
            } else {
                yield CheckResult::ok('backup_policy', $p->id, $p->name, "Backup {$p->name} is current.", $ev);
            }
        }
    }
}
