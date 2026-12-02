<?php

namespace App\Support;

use App\Models\Application;
use App\Models\Container;

/**
 * Tells an intended container stop from a failure (docs/attention-approvals/PLAN.md §2).
 *
 * Docker does not say who stopped a container, so the classification uses what the heartbeat reports and what the
 * panel did:
 *  1. stopped from the panel (a completed container.stop) or the app is stopped/asleep → expected;
 *  2. killed for memory → unexpected (oom);
 *  3. exit 0 of a one-shot (name or compose service like migrate/init/setup/seed/job, restart policy "no",
 *     `docker compose run`, or the labels below) → expected;
 *  4. anything else that exited (non-zero, or a restart=always/unless-stopped service) → unexpected.
 *
 * Labels an operator can put on a container:
 *  - worksuite.panel.expected-exit=true   exits are part of its job (exit 0 only; a non-zero code still alerts)
 *  - worksuite.panel.scheduled-job=true   a job container that runs and finishes
 */
final class ContainerExit
{
    public const EXPECTED_LABEL = 'worksuite.panel.expected-exit';

    public const JOB_LABEL = 'worksuite.panel.scheduled-job';

    /** Name or compose-service words that mark a container meant to run once. */
    public const ONE_SHOT_PATTERN = '/(^|[-_.\/])(migrate|migrations?|init|setup|seed|seeder|one-?shot|job|cron|task)([-_.\/0-9]|$)/i';

    public const RUNNING = 'running';

    public const EXPECTED = 'expected';

    public const UNEXPECTED = 'unexpected';

    /** States that mean the process ended. `created` never started, `removing` is on its way out. */
    private const ENDED = ['exited', 'dead'];

    /**
     * @return array{verdict: string, reason: string, label: string}
     *   verdict running|expected|unexpected; reason a machine key; label a sentence for people.
     */
    public static function classify(Container $c, ?Application $app = null): array
    {
        if (! in_array($c->state, self::ENDED, true)) {
            return ['verdict' => self::RUNNING, 'reason' => 'not_exited', 'label' => "The container is {$c->state}."];
        }
        if ($c->stopped_by_panel_at) {
            return ['verdict' => self::EXPECTED, 'reason' => 'stopped_by_panel', 'label' => 'Stopped from the panel on '.$c->stopped_by_panel_at->toDayDateTimeString().' UTC.'];
        }
        $app ??= $c->application_id ? Application::allTenants()->find($c->application_id) : null;
        if ($app && in_array($app->status, ['stopped', 'sleeping', 'paused', 'suspended'], true)) {
            return ['verdict' => self::EXPECTED, 'reason' => 'app_stopped', 'label' => "Its app {$app->name} is {$app->status}."];
        }
        if ($c->oom_killed) {
            return ['verdict' => self::UNEXPECTED, 'reason' => 'oom', 'label' => 'Killed for running out of memory.'];
        }
        $code = $c->exit_code;
        $policy = self::restartPolicy($c);
        if ($code === 0 && self::isOneShot($c)) {
            return ['verdict' => self::EXPECTED, 'reason' => 'one_shot_completed', 'label' => 'A one-shot container that finished successfully (exit code 0).'];
        }
        if ($code === 0 && in_array($policy, ['no', 'on-failure'], true)) {
            // on-failure: Docker restarts it only after a failure, so exit 0 means it finished.
            return ['verdict' => self::EXPECTED, 'reason' => 'completed', 'label' => "Finished successfully (exit code 0, restart policy \"{$policy}\")."];
        }
        if ($code === null && self::isOneShot($c) && $policy === 'no') {
            // An agent older than 1.3.0 reports no exit code; a named one-shot that Docker will not restart is a job.
            return ['verdict' => self::EXPECTED, 'reason' => 'one_shot_completed', 'label' => 'A one-shot container that ended (the agent did not report an exit code).'];
        }

        $why = match (true) {
            $code !== null && $code !== 0 => "Exited with code {$code}".($policy ? " (restart policy \"{$policy}\")" : '').'.',
            in_array($policy, ['always', 'unless-stopped'], true) => "Exited although its restart policy is \"{$policy}\", and it was not stopped from the panel.",
            default => 'Exited'.($code === null ? ' (exit code not reported)' : '').' and it is not marked as a one-shot container.',
        };

        return ['verdict' => self::UNEXPECTED, 'reason' => $code !== null && $code !== 0 ? 'non_zero_exit' : 'service_exited', 'label' => $why];
    }

    /** A container meant to run once: by name, compose service, `docker compose run`, or label. */
    public static function isOneShot(Container $c): bool
    {
        $labels = is_array($c->labels) ? $c->labels : [];
        if (self::truthy($labels[self::EXPECTED_LABEL] ?? null) || self::truthy($labels[self::JOB_LABEL] ?? null)
            || self::truthy($labels['com.docker.compose.oneoff'] ?? null)) {
            return true;
        }
        foreach ([$labels['com.docker.compose.service'] ?? null, $c->name] as $name) {
            if (is_string($name) && $name !== '' && preg_match(self::ONE_SHOT_PATTERN, $name)) {
                return true;
            }
        }

        return false;
    }

    /** The restart policy name, "no" when Docker reports it empty (the default of `docker run` and compose). */
    public static function restartPolicy(Container $c): ?string
    {
        $spec = is_array($c->spec) ? $c->spec : [];
        if (! array_key_exists('restart_policy', $spec)) {
            return null; // an agent that does not report it
        }
        $p = strtolower(trim((string) $spec['restart_policy']));

        return $p === '' ? 'no' : $p;
    }

    private static function truthy(mixed $v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['true', '1', 'yes'], true);
    }
}
