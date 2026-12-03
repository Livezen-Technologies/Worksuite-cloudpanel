<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AttentionCase;
use App\Models\Container;
use App\Models\Organization;
use App\Models\Server;
use App\Services\AttentionService;
use App\Services\UptimeService;
use App\Support\ContainerExit;
use App\Support\Tenant;
use Tests\TestCase;

/**
 * The agent's exit detail (exit code, restart policy, OOM kill, restart count, finish time) decides whether a stopped
 * container is an incident; without it nothing changes. 2026-12-02: reclassify kept 21 alerts it could not prove.
 */
class ContainerExitCodesTest extends TestCase
{
    private Organization $org;

    private string $token;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->org, $this->token] = $this->org('super_admin');
        $this->server = $this->server($this->org, ['name' => 'livezen-node-02', 'agent_version' => '1.49.1']);
    }

    private function row(string $name, array $extra = []): array
    {
        return array_merge(['docker_id' => 'd-'.$name, 'name' => $name, 'image' => 'img:1', 'state' => 'exited', 'health' => '', 'ports' => []], $extra);
    }

    private function alertFor(Container $c, string $severity = 'critical'): Alert
    {
        return Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'container', 'resource_id' => $c->id,
            'severity' => $severity, 'status' => 'open', 'title' => "{$c->name} exited unexpectedly"]);
    }

    public function test_the_heartbeat_stores_the_exit_detail_and_reads_an_empty_policy_from_a_new_agent_as_no(): void
    {
        [$secret] = $this->enrollAgent($this->server, $this->token);
        $this->heartbeat($secret, ['agent_version' => '1.66.0', 'containers' => [
            // Agent 1.59–1.65: Docker's empty policy was dropped (omitempty), but restart_count says it inspected.
            $this->row('goofy_lalande', ['restart_count' => 0, 'exit_code' => 0, 'oom_killed' => false, 'finished_at' => '2026-12-01T10:00:05Z']),
            // Agent 1.66: sends "no" itself.
            $this->row('thirsty_galileo', ['restart_policy' => 'no', 'restart_count' => 0, 'exit_code' => 0, 'oom_killed' => false]),
            $this->row('onlyoffice', ['restart_policy' => 'unless-stopped', 'restart_count' => 2, 'exit_code' => 143, 'oom_killed' => false]),
            // An agent older than 1.59: no exit detail and no policy.
            $this->row('sharp_cartwright'),
        ]]);

        $c = fn (string $n) => Container::allTenants()->where('name', $n)->firstOrFail();
        $this->assertSame('no', ContainerExit::restartPolicy($c('goofy_lalande')));
        $this->assertSame(0, $c('goofy_lalande')->exit_code);
        $this->assertSame('2026-12-01T10:00:05Z', $c('goofy_lalande')->finished_at->toIso8601ZuluString());
        $this->assertSame('expected', ContainerExit::classify($c('goofy_lalande'))['verdict']);
        $this->assertSame('expected', ContainerExit::classify($c('thirsty_galileo'))['verdict']);

        $office = ContainerExit::classify($c('onlyoffice'));
        $this->assertSame(['unexpected', 'non_zero_exit'], [$office['verdict'], $office['reason']]);
        $this->assertStringContainsString('code 143', $office['label']);

        $old = $c('sharp_cartwright');
        $this->assertNull(ContainerExit::restartPolicy($old), 'an old agent\'s silence is not "no"');
        $this->assertNull($old->exit_code);
        $this->assertSame(['unexpected', 'exit_code_unknown'], [ContainerExit::classify($old)['verdict'], ContainerExit::classify($old)['reason']]);
        $this->assertFalse(ContainerExit::facts($old)['reported']);
        $this->assertTrue(ContainerExit::facts($c('onlyoffice'))['reported']);
    }

    public function test_the_rules_with_exit_detail(): void
    {
        $mk = fn (string $name, array $a) => Container::allTenants()->create(array_merge(['organization_id' => $this->org->id, 'server_id' => $this->server->id,
            'name' => $name, 'image' => 'i', 'docker_id' => 'd'.$name, 'state' => 'exited', 'restart_count' => 0, 'oom_killed' => false], $a));

        // Exit 0 and Docker will not restart it: a one-shot that finished.
        $this->assertSame('completed', ContainerExit::classify($mk('a', ['exit_code' => 0, 'spec' => ['restart_policy' => 'no']]))['reason']);
        $this->assertSame('completed', ContainerExit::classify($mk('b', ['exit_code' => 0, 'spec' => ['restart_policy' => 'on-failure']]))['reason']);
        // Non-zero, OOM, or a service Docker should keep up: unexpected, and the label carries the code.
        $nz = ContainerExit::classify($mk('c', ['exit_code' => 2, 'spec' => ['restart_policy' => 'no']]));
        $this->assertSame(['unexpected', 'Exited with code 2 (restart policy "no").'], [$nz['verdict'], $nz['label']]);
        $oom = ContainerExit::classify($mk('d', ['exit_code' => 137, 'oom_killed' => true, 'spec' => ['restart_policy' => 'no']]));
        $this->assertSame(['unexpected', 'oom'], [$oom['verdict'], $oom['reason']]);
        $this->assertStringContainsString('exit code 137', $oom['label']);
        $svc = ContainerExit::classify($mk('e', ['exit_code' => 0, 'spec' => ['restart_policy' => 'always']]));
        $this->assertSame(['unexpected', 'service_exited'], [$svc['verdict'], $svc['reason']]);
        $this->assertStringContainsString('with code 0 although its restart policy is "always"', $svc['label']);
        // Unknown exit code with a policy that would keep it up: still the service rule, not "unknown".
        $this->assertSame('service_exited', ContainerExit::classify($mk('f', ['exit_code' => null, 'restart_count' => null, 'spec' => ['restart_policy' => 'unless-stopped']]))['reason']);
        $unknown = ContainerExit::classify($mk('g', ['exit_code' => null, 'restart_count' => null, 'spec' => null]));
        $this->assertSame(['unexpected', 'exit_code_unknown'], [$unknown['verdict'], $unknown['reason']]);
        $this->assertStringContainsString(ContainerExit::REPORTING_AGENT, $unknown['label']);
    }

    public function test_reclassify_resolves_finished_one_shots_keeps_failures_and_names_blind_agents(): void
    {
        [$secret] = $this->enrollAgent($this->server, $this->token);
        $this->heartbeat($secret, ['agent_version' => '1.66.0', 'containers' => [
            $this->row('goofy_lalande', ['restart_count' => 0, 'exit_code' => 0, 'oom_killed' => false]),
            $this->row('wsdomain-assets-1', ['restart_policy' => 'on-failure', 'restart_count' => 0, 'exit_code' => 0, 'oom_killed' => false]),
            $this->row('ws-demo-api', ['restart_policy' => 'unless-stopped', 'restart_count' => 0, 'exit_code' => 137, 'oom_killed' => true]),
            $this->row('lzc-saloncms', ['restart_policy' => 'always', 'restart_count' => 0, 'exit_code' => 0, 'oom_killed' => false]),
        ]]);
        $blind = $this->server($this->org, ['name' => 'frontdoor-01', 'agent_version' => '1.49.1']);
        $old = Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $blind->id, 'name' => 'sharp_cartwright',
            'image' => 'i', 'docker_id' => 'dold', 'state' => 'exited']);

        $byName = fn (string $n) => Container::allTenants()->where('name', $n)->firstOrFail();
        $alerts = [];
        foreach (['goofy_lalande', 'wsdomain-assets-1', 'ws-demo-api', 'lzc-saloncms'] as $n) {
            $alerts[$n] = $this->alertFor($byName($n), 'emergency');
        }
        $alerts['sharp_cartwright'] = $this->alertFor($old, 'emergency');

        $this->artisan('attention:reclassify-alerts')
            ->expectsOutputToContain('Open container alerts: 5. Would resolve 2, downgrade 0, keep 3.')
            ->expectsOutputToContain('frontdoor-01 (1 alert(s), agent 1.49.1)')
            ->assertSuccessful();

        $plan = collect(app(\App\Services\AlertReclassifier::class)->plan())->keyBy(fn ($r) => Alert::allTenants()->find($r['alert_id'])->title);
        $keep = $plan['sharp_cartwright exited unexpectedly'];
        $this->assertSame('keep', $keep['action']);
        $this->assertStringContainsString('frontdoor-01 (agent 1.49.1)', $keep['reason']);
        $this->assertSame([137, 'unless-stopped'], [$plan['ws-demo-api exited unexpectedly']['exit_code'], $plan['ws-demo-api exited unexpectedly']['restart_policy']]);

        $this->artisan('attention:reclassify-alerts', ['--apply' => true])->expectsOutputToContain('Resolved 2, downgraded 0.')->assertSuccessful();
        $this->assertSame('resolved', $alerts['goofy_lalande']->fresh()->status);
        $this->assertSame('resolved', $alerts['wsdomain-assets-1']->fresh()->status);
        $this->assertStringContainsString('exit code 0', $alerts['goofy_lalande']->fresh()->message);
        foreach (['ws-demo-api', 'lzc-saloncms', 'sharp_cartwright'] as $n) {
            $this->assertSame('open', $alerts[$n]->fresh()->status, "{$n} is kept");
        }
    }

    public function test_the_uptime_check_raises_with_the_exit_code_and_skips_a_finished_one_shot(): void
    {
        $mk = fn (string $name, array $a) => Container::allTenants()->create(array_merge(['organization_id' => $this->org->id, 'server_id' => $this->server->id,
            'name' => $name, 'image' => 'i', 'docker_id' => 'd'.$name, 'state' => 'exited', 'restart_count' => 0, 'oom_killed' => false], $a));
        $done = $mk('thirsty_galileo', ['exit_code' => 0, 'spec' => ['restart_policy' => 'no']]);
        $crash = $mk('wsmail-mail-hr-events-1', ['exit_code' => 1, 'spec' => ['restart_policy' => 'unless-stopped']]);

        app(UptimeService::class)->checkInfrastructure();
        $this->assertSame(0, Alert::allTenants()->where('resource_id', $done->id)->count());
        $a = Alert::allTenants()->where('resource_id', $crash->id)->sole();
        $this->assertSame('critical', $a->severity);
        $this->assertStringContainsString('Exited with code 1 (restart policy "unless-stopped")', $a->message);
    }

    public function test_the_case_and_the_container_show_the_exit_detail(): void
    {
        $c = Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => 'ws-demo-web', 'image' => 'i',
            'docker_id' => 'dweb', 'state' => 'exited', 'exit_code' => 137, 'oom_killed' => true, 'restart_count' => 4, 'finished_at' => '2026-12-02T08:00:00Z',
            'spec' => ['restart_policy' => 'unless-stopped']]);
        $this->alertFor($c);
        app(Tenant::class)->as($this->org->id, fn () => app(AttentionService::class)->sync());
        $case = AttentionCase::allTenants()->sole();

        $facts = $this->api($this->token)->getJson("/api/v1/attention/cases/{$case->id}")->assertOk()->json('data.container_facts');
        $this->assertSame(['exited', 137, 'unless-stopped', true, 4, '2026-12-02T08:00:00Z', true],
            [$facts['state'], $facts['exit_code'], $facts['restart_policy'], $facts['oom_killed'], $facts['restart_count'], $facts['finished_at'], $facts['reported']]);
        $this->assertStringContainsString('out of memory', $facts['verdict']);

        $exit = $this->api($this->token)->getJson("/api/v1/containers/{$c->id}")->assertOk()->json('data.exit');
        $this->assertSame([137, 'unexpected'], [$exit['exit_code'], $exit['verdict']]);
        $row = collect($this->api($this->token)->getJson('/api/v1/containers?per_page=50')->assertOk()->json('data'))->firstWhere('name', 'ws-demo-web');
        $this->assertSame([137, 'unless-stopped'], [$row['exit_code'], $row['restart_policy']]);

        // A case about something else carries no container facts.
        $other = Alert::allTenants()->create(['organization_id' => $this->org->id, 'resource_type' => 'server', 'resource_id' => $this->server->id,
            'severity' => 'critical', 'status' => 'open', 'title' => 'livezen-node-02 stopped reporting']);
        app(Tenant::class)->as($this->org->id, fn () => app(AttentionService::class)->sync());
        $otherCase = AttentionCase::allTenants()->where('subject_type', 'server')->sole();
        $this->assertNull($this->api($this->token)->getJson("/api/v1/attention/cases/{$otherCase->id}")->assertOk()->json('data.container_facts'));
        $this->assertNotNull($other->id);
    }
}
