<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Application;
use App\Models\Container;
use App\Models\Organization;
use App\Models\Server;
use App\Services\UptimeService;
use App\Support\ContainerExit;
use Tests\TestCase;

/** Containers that stop on purpose are never incidents; real failures stay critical (docs/attention-approvals/PLAN.md §2). */
class ContainerExitAlertsTest extends TestCase
{
    private Organization $org;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->org] = $this->org('super_admin');
        $this->server = $this->server($this->org);
    }

    private function c(string $name, array $attrs = []): Container
    {
        return Container::allTenants()->create(array_merge([
            'organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => $name, 'image' => 'img:1',
            'docker_id' => 'd'.bin2hex(random_bytes(6)), 'state' => 'exited', 'exit_code' => 0, 'spec' => ['restart_policy' => 'unless-stopped'],
        ], $attrs));
    }

    private function verdict(Container $c): string
    {
        return ContainerExit::classify($c)['verdict'];
    }

    public function test_the_classification_rules(): void
    {
        // One-shots by name or compose service, exit 0: expected even with a restart policy.
        $this->assertSame('expected', $this->verdict($this->c('wsdomain-migrate-1')));
        $this->assertSame('expected', $this->verdict($this->c('x-1', ['labels' => ['com.docker.compose.service' => 'db-seed']])));
        $this->assertSame('expected', $this->verdict($this->c('app_init')));
        $this->assertSame('expected', $this->verdict($this->c('nightly-job-7')));
        // Restart policy "no" (docker run / compose default), exit 0: finished.
        $this->assertSame('expected', $this->verdict($this->c('goofy_lalande', ['spec' => ['restart_policy' => 'no']])));
        $this->assertSame('expected', $this->verdict($this->c('wsdomain-assets-1', ['spec' => ['restart_policy' => 'on-failure']])));
        // Labels.
        $this->assertSame('expected', $this->verdict($this->c('worker', ['labels' => [ContainerExit::EXPECTED_LABEL => 'true']])));
        $this->assertSame('expected', $this->verdict($this->c('worker2', ['labels' => [ContainerExit::JOB_LABEL => '1']])));
        $this->assertSame('expected', $this->verdict($this->c('run-1', ['labels' => ['com.docker.compose.oneoff' => 'True']])));
        // Stopped from the panel, whatever the code (docker stop gives 0, 137 or 143).
        $this->assertSame('expected', $this->verdict($this->c('web', ['exit_code' => 137, 'stopped_by_panel_at' => now()])));
        // The app is stopped or asleep.
        $app = Application::allTenants()->create(['organization_id' => $this->org->id, 'name' => 'shop', 'status' => 'sleeping', 'server_id' => $this->server->id, 'source_type' => 'image']);
        $this->assertSame('expected', $this->verdict($this->c('app-shop', ['exit_code' => 143, 'application_id' => $app->id])));

        // Failures.
        $this->assertSame('unexpected', $this->verdict($this->c('api', ['exit_code' => 1])));
        $this->assertSame('unexpected', $this->verdict($this->c('db-migrate', ['exit_code' => 2])), 'a migration that fails is still a failure');
        $this->assertSame('unexpected', $this->verdict($this->c('worker3', ['exit_code' => 1, 'labels' => [ContainerExit::EXPECTED_LABEL => 'true']])));
        $this->assertSame('unexpected', $this->verdict($this->c('web2', ['exit_code' => 0])), 'exit 0 of an unless-stopped service');
        $this->assertSame('unexpected', $this->verdict($this->c('web3', ['exit_code' => 0, 'spec' => ['restart_policy' => 'always']])));
        $this->assertSame('unexpected', $this->verdict($this->c('web4', ['exit_code' => 137, 'oom_killed' => true, 'stopped_by_panel_at' => null])));
        $this->assertSame('oom', ContainerExit::classify($this->c('web5', ['exit_code' => 137, 'oom_killed' => true]))['reason']);
        // Running containers are not judged here.
        $this->assertSame('running', $this->verdict($this->c('up', ['state' => 'running'])));
        // An older agent: no exit code. A named one-shot that Docker will not restart is a job; anything else is not assumed.
        $this->assertSame('expected', $this->verdict($this->c('cron-runner', ['exit_code' => null, 'spec' => ['restart_policy' => 'no']])));
        $this->assertSame('unexpected', $this->verdict($this->c('mystery', ['exit_code' => null, 'spec' => null])));
        // The name pattern matches words, not substrings.
        $this->assertFalse(ContainerExit::isOneShot($this->c('initech-web')));
        $this->assertFalse(ContainerExit::isOneShot($this->c('taskboard')));
    }

    public function test_uptime_raises_only_real_failures_and_never_critical_for_unhealthy(): void
    {
        $migrate = $this->c('wsdomain-migrate-1', ['health' => 'unhealthy']);
        $stopped = $this->c('web', ['exit_code' => 143, 'stopped_by_panel_at' => now()]);
        $crashed = $this->c('api', ['exit_code' => 1]);
        $unhealthy = $this->c('lic_manager_prod-admin-1', ['state' => 'running', 'health' => 'unhealthy', 'exit_code' => null]);
        $oneShotUnhealthy = $this->c('seed-1', ['state' => 'running', 'health' => 'unhealthy']);

        $r = app(UptimeService::class)->checkInfrastructure();
        $this->assertSame(2, $r['opened']);
        $alerts = Alert::allTenants()->where('resource_type', 'container')->get()->keyBy('resource_id');
        $this->assertFalse($alerts->has($migrate->id));
        $this->assertFalse($alerts->has($stopped->id));
        $this->assertFalse($alerts->has($oneShotUnhealthy->id));
        $this->assertSame('critical', $alerts[$crashed->id]->severity);
        $this->assertStringContainsString('exited unexpectedly', $alerts[$crashed->id]->title);
        $this->assertSame('warning', $alerts[$unhealthy->id]->severity);

        // Stays one incident per container on the next run.
        $this->assertSame(0, app(UptimeService::class)->checkInfrastructure()['opened']);
    }

    public function test_an_old_alert_for_a_container_that_stopped_as_expected_resolves_on_the_next_check(): void
    {
        $c = $this->c('wsdomain-migrate-1');
        $a = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'container', 'resource_id' => $c->id,
            'severity' => 'emergency', 'status' => 'open', 'title' => 'wsdomain-migrate-1 is exited', 'escalated_at' => now()]);
        $r = app(UptimeService::class)->checkInfrastructure();
        $this->assertSame(1, $r['closed']);
        $this->assertSame('resolved', $a->fresh()->status);
    }

    public function test_only_critical_incidents_escalate_to_emergency(): void
    {
        $warn = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'container', 'resource_id' => $this->c('x', ['state' => 'running'])->id,
            'severity' => 'warning', 'status' => 'open', 'title' => 'x is unhealthy']);
        $crit = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'server', 'resource_id' => $this->server->id,
            'severity' => 'critical', 'status' => 'open', 'title' => 'srv stopped reporting']);
        Alert::allTenants()->whereIn('id', [$warn->id, $crit->id])->update(['created_at' => now()->subHours(3)]);

        app(UptimeService::class)->followUpOpenIncidents();
        $this->assertSame('warning', $warn->fresh()->severity);
        $this->assertNull($warn->fresh()->escalated_at);
        $this->assertSame('emergency', $crit->fresh()->severity);
    }

    public function test_a_stop_from_the_panel_is_remembered_and_cleared_when_it_runs_again(): void
    {
        $c = $this->c('web', ['state' => 'running', 'exit_code' => null]);
        $cmd = app(\App\Services\CommandBus::class)->dispatch($this->server, 'container.stop', ['container_id' => $c->docker_id]);
        $cmd->update(['status' => 'succeeded']);
        $method = new \ReflectionMethod(\App\Services\CommandBus::class, 'applySideEffects');
        $method->invoke(app(\App\Services\CommandBus::class), $cmd->fresh());
        $this->assertNotNull($c->fresh()->stopped_by_panel_at);
        $this->assertSame('expected', ContainerExit::classify($c->fresh())['verdict']);

        $cmd2 = app(\App\Services\CommandBus::class)->dispatch($this->server, 'container.start', ['container_id' => $c->docker_id]);
        $cmd2->update(['status' => 'succeeded']);
        $method->invoke(app(\App\Services\CommandBus::class), $cmd2->fresh());
        $this->assertNull($c->fresh()->stopped_by_panel_at);
    }

    public function test_the_devops_check_treats_an_expected_exit_as_ok(): void
    {
        $app = Application::allTenants()->create(['organization_id' => $this->org->id, 'name' => 'dom', 'status' => 'running', 'server_id' => $this->server->id, 'source_type' => 'compose']);
        $this->c('wsdomain-migrate-1', ['application_id' => $app->id]);
        $this->c('wsdomain-web-1', ['application_id' => $app->id, 'exit_code' => 1]);
        $results = collect(iterator_to_array(app(\App\Devops\Checks\ContainerState::class)->run(), false))->keyBy(fn ($r) => explode(' on ', $r->targetName)[0]);
        $this->assertSame('ok', $results['wsdomain-migrate-1']->status);
        $this->assertSame('fail', $results['wsdomain-web-1']->status);
    }

    public function test_reclassify_command_is_a_dry_run_unless_applied(): void
    {
        $migrate = $this->c('wsdomain-migrate-1');
        $crashed = $this->c('api', ['exit_code' => 1]);
        $unhealthy = $this->c('admin', ['state' => 'running', 'health' => 'unhealthy']);
        $mk = fn (Container $c, string $sev) => Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'container',
            'resource_id' => $c->id, 'severity' => $sev, 'status' => 'open', 'title' => "{$c->name} is {$c->state}"]);
        $a1 = $mk($migrate, 'emergency');
        $a1dup = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'Container', 'resource_id' => $migrate->id,
            'severity' => 'warning', 'status' => 'open', 'title' => 'Container wsdomain-migrate-1 is unhealthy']);
        $a2 = $mk($crashed, 'emergency');
        $a3 = $mk($unhealthy, 'emergency');
        $gone = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'container', 'resource_id' => (string) \Illuminate\Support\Str::uuid(),
            'severity' => 'critical', 'status' => 'open', 'title' => 'old-1 is exited']);

        $this->artisan('attention:reclassify-alerts')
            ->expectsOutputToContain('Open container alerts: 5. Would resolve 3, downgrade 1, keep 1.')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
        foreach ([$a1, $a1dup, $a2, $a3, $gone] as $a) {
            $this->assertSame('open', $a->fresh()->status, 'dry run changes nothing');
        }
        $this->assertSame('emergency', $a3->fresh()->severity);

        $this->artisan('attention:reclassify-alerts', ['--apply' => true])->expectsOutputToContain('Resolved 3, downgraded 1.')->assertSuccessful();
        $this->assertSame('resolved', $a1->fresh()->status);
        $this->assertSame('resolved', $a1dup->fresh()->status);
        $this->assertSame('resolved', $gone->fresh()->status);
        $this->assertSame(['open', 'emergency'], [$a2->fresh()->status, $a2->fresh()->severity], 'a real crash is kept');
        $this->assertSame(['open', 'warning'], [$a3->fresh()->status, $a3->fresh()->severity]);
        $this->assertSame(4, \App\Models\AuditLog::where('action', 'alert.reclassified')->count());

        // Running it again finds nothing more to do.
        $this->artisan('attention:reclassify-alerts', ['--apply' => true])->expectsOutputToContain('Resolved 0, downgraded 0.')->assertSuccessful();
    }
}
