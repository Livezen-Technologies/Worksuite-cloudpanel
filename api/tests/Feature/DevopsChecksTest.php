<?php

namespace Tests\Feature;

use App\Contracts\DomainProbe;
use App\Devops\CheckRunner;
use App\Models\AgentCommand;
use App\Models\Alert;
use App\Models\Application;
use App\Models\BackupJob;
use App\Models\BackupPolicy;
use App\Models\Certificate;
use App\Models\Container;
use App\Models\DevopsCheckResult;
use App\Models\Domain;
use App\Models\EnterpriseDeployment;
use App\Models\EnterpriseUpdate;
use App\Models\Metric;
use App\Models\NotificationChannel;
use App\Models\Organization;
use App\Models\Server;
use App\Services\NotificationService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * DEVOPS phase 1a (docs/devops-agent/PLAN.md): read-only checks that open incidents in the staff organisation.
 * The acceptance cases are the real incidents of 2026-11-22 … 2026-12-01.
 */
class DevopsChecksTest extends TestCase
{
    private Organization $staff;

    private string $staffToken;

    private Organization $customer;

    private string $customerToken;

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->staff, $this->staffToken] = $this->org('super_admin', 'Livezen Technologies');
        [, $this->customer, $this->customerToken] = $this->org('owner', 'PMM');
        config(['devops.notify' => false, 'devops.monitor_targets' => '', 'devops.monitor_secret' => null]);
    }

    private function runCheck(string $key): array
    {
        return app(CheckRunner::class)->run(null, $key);
    }

    private function res(string $key, string $id): ?DevopsCheckResult
    {
        return DevopsCheckResult::allTenants()->where('check_key', $key)->where('target_id', $id)->first();
    }

    private function incident(string $key, string $id): ?Alert
    {
        return Alert::allTenants()->where('source', 'devops')->where('fingerprint', app(CheckRunner::class)->fingerprint($key, DevopsCheckResult::allTenants()->where('check_key', $key)->where('target_id', $id)->value('target_type') ?? 'x', $id))->latest('created_at')->first();
    }

    private function enterprise(array $status, array $attrs = []): EnterpriseDeployment
    {
        $server = $this->server($this->staff, ['name' => 'livezen-node-05']);

        return EnterpriseDeployment::query()->create(array_merge([
            'organization_id' => $this->staff->id, 'server_id' => $server->id, 'external_id' => (string) Str::uuid(), 'customer_name' => 'PMM',
            'slug' => 'pmm', 'version' => '3.1.0-5528', 'size' => 'small', 'status' => 'active', 'hostname' => 'pmm.worksuite.lk',
            'app_status' => $status, 'status_checked_at' => now(), 'callback_url' => 'https://account.test/cb', 'callback_secret' => str_repeat('s', 40),
        ], $attrs));
    }

    // ── migrations ─────────────────────────────────────────────────────────────────────────────────────────────

    /** 2026-12-01: PMM stopped at 1,073 of 1,102 migrations (SalonRateCards), and the update said "succeeded". */
    public function test_stuck_migrations_after_a_successful_update_open_a_critical_incident_and_resolve_when_repaired(): void
    {
        $dep = $this->enterprise(['ok' => true, 'version' => '3.1.0', 'migrations' => [
            'status' => 'pending', 'applied' => 1073, 'pending' => 29, 'total' => 1102, 'latest' => '2026-11-28-104500',
            'pending_list' => ['2026-11-28-120000 Modules\Salon\2026-11-28-120000_SalonRateCards'],
        ]]);
        EnterpriseUpdate::query()->create(['organization_id' => $this->staff->id, 'enterprise_deployment_id' => $dep->id, 'from_version' => '3.1.0-5437',
            'to_version' => '3.1.0-5528', 'trigger' => 'manual', 'dedupe_key' => 'k1', 'status' => 'succeeded', 'started_at' => now()->subHours(3), 'finished_at' => now()->subHours(3)]);

        $s = $this->runCheck('app.migrations');

        $this->assertSame(1, $s['fail']);
        $a = $this->incident('app.migrations', $dep->id);
        $this->assertNotNull($a);
        $this->assertSame('critical', $a->severity);
        $this->assertSame($this->staff->id, $a->organization_id, 'incidents live in the staff organisation');
        $this->assertStringContainsString('29 migration(s) have not run, from 2026-11-28-120000', $a->title);
        $this->assertSame(1073, $a->evidence['applied']);

        // The update check alone saw nothing wrong: exactly the incident.
        $this->runCheck('enterprise.update');
        $this->assertSame('ok', $this->res('enterprise.update', $dep->id)->status);

        $dep->update(['app_status' => ['ok' => true, 'version' => '3.1.0', 'migrations' => ['status' => 'ok', 'applied' => 1102, 'pending' => 0, 'total' => 1102, 'latest' => '2026-11-30-090000', 'pending_list' => []]]]);
        $this->runCheck('app.migrations');
        $this->assertSame('resolved', $a->fresh()->status);
        $this->assertSame('ok', $this->res('app.migrations', $dep->id)->status);
    }

    public function test_an_image_that_does_not_report_migrations_is_unknown_not_an_incident(): void
    {
        $dep = $this->enterprise(['ok' => true, 'version' => '3.1.0', 'health' => []]);

        $this->runCheck('app.migrations');

        $this->assertSame('unknown', $this->res('app.migrations', $dep->id)->status);
        $this->assertSame(0, Alert::allTenants()->where('source', 'devops')->count());
    }

    /** app.worksuite.lk and the demo: the signed /api/health?detail=migrations (WS-MONITOR-HMAC). */
    public function test_a_monitor_target_is_asked_with_a_signed_request_and_degrades_gracefully(): void
    {
        $secret = str_repeat('ab', 24);
        config(['devops.monitor_targets' => 'app.worksuite.lk=https://app.test,demo=https://demo.test,old=https://old.test', 'devops.monitor_secret' => $secret]);
        Http::fake([
            'https://app.test/*' => Http::response(['status' => 'success', 'data' => ['version' => '3.1.0', 'migrations' => ['status' => 'pending', 'applied' => 1098, 'pending' => 29, 'total' => 1127, 'latest' => '2026-11-28-104500', 'pending_list' => ['2026-11-28-120000 Modules\Salon\x']]]]),
            'https://demo.test/*' => Http::response(['status' => 'error', 'code' => 'MONITOR_UNSIGNED', 'message' => 'Bad signature.'], 401),
            'https://old.test/*' => Http::response(['status' => 'success', 'data' => ['version' => '3.1.0']]),
        ]);

        $this->runCheck('app.migrations');

        $this->assertSame('fail', $this->res('app.migrations', 'app.worksuite.lk')->status);
        $this->assertSame('unknown', $this->res('app.migrations', 'demo')->status);
        $this->assertStringContainsString('monitor.secret is missing or differs', $this->res('app.migrations', 'demo')->summary);
        $this->assertSame('unknown', $this->res('app.migrations', 'old')->status);
        $this->assertStringContainsString('Core 1.97.0', $this->res('app.migrations', 'old')->summary);

        // The signature is the one worksuite's MonitorSignature verifies: WSM1, method, path, sorted query, ts, nonce.
        Http::assertSent(function (HttpRequest $r) use ($secret) {
            if (! str_starts_with($r->url(), 'https://app.test/')) {
                return false;
            }
            preg_match('/^WS-MONITOR-HMAC ts=(\d+), nonce=([a-f0-9]+), sig=([A-Za-z0-9_-]+)$/', $r->header('Authorization')[0] ?? '', $m);
            $want = rtrim(strtr(base64_encode(hash_hmac('sha256', "WSM1\nGET\n/api/health\ndetail=migrations\n{$m[1]}\n{$m[2]}", $secret, true)), '+/', '-_'), '=');

            return $m && hash_equals($want, $m[3]) && str_contains($r->url(), 'detail=migrations');
        });
    }

    public function test_without_a_secret_monitor_targets_are_unknown_and_not_asked(): void
    {
        config(['devops.monitor_targets' => 'app.worksuite.lk=https://app.test']);
        Http::fake();

        $this->runCheck('app.migrations');

        $this->assertSame('unknown', $this->res('app.migrations', 'app.worksuite.lk')->status);
        Http::assertNothingSent();
    }

    // ── domains ────────────────────────────────────────────────────────────────────────────────────────────────

    private function domain(string $name, array $attrs = []): Domain
    {
        return Domain::allTenants()->create(array_merge(['organization_id' => $this->customer->id, 'name' => $name, 'dns_status' => 'verified', 'https_status' => 'active'], $attrs));
    }

    /** onesource.pmm.lk, 2026-12-01: Cloudflare Flexible sent :80, the edge redirected to https, Cloudflare asked :80 again. */
    public function test_a_redirect_loop_is_a_critical_incident_and_a_normal_chain_is_ok(): void
    {
        $loop = $this->domain('onesource.pmm.test');
        $fine = $this->domain('salonashi.test');
        $probe = app(DomainProbe::class);
        $probe->fetches['onesource.pmm.test'] = fn (string $url) => str_starts_with($url, 'https://')
            ? ['ok' => true, 'status' => 301, 'location' => 'http://onesource.pmm.test/']
            : ['ok' => true, 'status' => 308, 'location' => 'https://onesource.pmm.test/'];
        $probe->fetches['salonashi.test'] = fn (string $url) => str_starts_with($url, 'https://salonashi.test/')
            ? ['ok' => true, 'status' => 200]
            : ['ok' => true, 'status' => 301, 'location' => 'https://salonashi.test/'];

        $this->runCheck('domain.redirects');

        $r = $this->res('domain.redirects', $loop->id);
        $this->assertSame('fail', $r->status);
        $this->assertStringContainsString('redirects in a loop', $r->summary);
        $this->assertStringContainsString('Flexible', (string) $r->advice);
        $this->assertSame('ok', $this->res('domain.redirects', $fine->id)->status);
        $this->assertSame(0, AgentCommand::allTenants()->count(), 'a check never dispatches a command');
    }

    public function test_the_probe_reports_too_many_hops_and_relative_locations(): void
    {
        $probe = app(DomainProbe::class);
        $n = 0;
        $probe->fetches['chain.test'] = function (string $url) use (&$n) {
            $n++;

            return ['ok' => true, 'status' => 302, 'location' => '/step'.$n];
        };
        $t = $probe->redirects('https://chain.test/', 3);
        $this->assertSame('too_many', $t['outcome']);
        $this->assertSame('https://chain.test/step1', $t['hops'][1]['url']);
    }

    /** DNS-GRACE (1.56.0): a failing live domain keeps its router for a while; staff hear about it before it goes. */
    public function test_a_domain_in_dns_grace_warns_and_turns_critical_just_before_the_router_goes(): void
    {
        config(['platform.domains.dns_grace_hours' => 24]);
        $early = $this->domain('early.test', ['dns_failing_since' => now()->subHour(), 'dns_failures' => 2]);
        $late = $this->domain('late.test', ['dns_failing_since' => now()->subHours(23), 'dns_failures' => 40]);
        $flex = $this->domain('flex.test', ['dns_mode' => 'proxied', 'proxy_check' => ['status' => 'flexible', 'message' => 'Cloudflare\'s SSL/TLS mode is Flexible.', 'checked_at' => now()->toIso8601ZuluString()]]);
        $ok = $this->domain('ok.test');

        $this->runCheck('domain.dns');

        $this->assertSame('warn', $this->res('domain.dns', $early->id)->status);
        $this->assertStringContainsString('keeps its router until', $this->res('domain.dns', $early->id)->summary);
        $this->assertSame('fail', $this->res('domain.dns', $late->id)->status);
        $this->assertSame('fail', $this->res('domain.dns', $flex->id)->status);
        $this->assertSame('ok', $this->res('domain.dns', $ok->id)->status);
    }

    public function test_tls_expiry_and_a_missing_certificate(): void
    {
        $soon = $this->domain('soon.test');
        $none = $this->domain('none.test');
        $good = $this->domain('good.test');
        Certificate::allTenants()->create(['organization_id' => $this->customer->id, 'domain_id' => $soon->id, 'status' => 'active', 'expires_at' => now()->addDays(2), 'issuer' => 'R11']);
        Certificate::allTenants()->create(['organization_id' => $this->customer->id, 'domain_id' => $good->id, 'status' => 'active', 'expires_at' => now()->addDays(80), 'issuer' => 'R11']);

        $this->runCheck('tls.expiry');

        $this->assertSame('fail', $this->res('tls.expiry', $soon->id)->status);
        $this->assertSame('warn', $this->res('tls.expiry', $none->id)->status);
        $this->assertSame('ok', $this->res('tls.expiry', $good->id)->status);
    }

    // ── nodes, containers, backups, deployments ────────────────────────────────────────────────────────────────

    /** 149.56.27.130, 2026-11-22: 14 nights of ~125 GB backups filled the root disk. */
    public function test_a_disk_filling_at_a_steady_rate_warns_days_ahead(): void
    {
        $srv = $this->server($this->staff, ['name' => 'livezen-node-06', 'disk_pct' => 78, 'disks' => [['mount' => '/', 'used_pct' => 78.0, 'size_mb' => 1800000, 'used_mb' => 1404000]]]);
        for ($h = 24; $h >= 0; $h--) {
            Metric::query()->create(['organization_id' => $this->staff->id, 'server_id' => $srv->id, 'cpu_pct' => 5, 'ram_pct' => 30, 'disk_pct' => 78 - $h * 0.5, 'net_rx' => 0, 'net_tx' => 0, 'recorded_at' => now()->subHours($h)]);
        }
        $flat = $this->server($this->staff, ['name' => 'flat', 'disk_pct' => 40]);

        $this->runCheck('node.disk');

        $r = $this->res('node.disk', $srv->id);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('will be full in about', $r->summary);
        $this->assertEqualsWithDelta(12.0, $r->evidence['root_growth_pct_per_day'], 0.1);
        $this->assertEqualsWithDelta(44.0, $r->evidence['root_hours_to_full'], 1.0);
        $this->assertSame('ok', $this->res('node.disk', $flat->id)->status);

        $srv->update(['disks' => [['mount' => '/', 'used_pct' => 100.0, 'size_mb' => 1800000, 'used_mb' => 1800000]]]);
        $this->runCheck('node.disk');
        $this->assertSame('critical', $this->incident('node.disk', $srv->id)->severity, 'warn → fail raises the open incident');
    }

    /** An offline node is reported, and nothing is ever sent to it. */
    public function test_an_offline_node_is_critical_and_no_command_is_dispatched(): void
    {
        $srv = $this->server($this->staff, ['name' => 'livezen-node-03', 'last_heartbeat_at' => now()->subMinutes(5)]);
        $docker = $this->server($this->staff, ['name' => 'docker-down', 'docker_error' => 'Cannot connect to the Docker daemon']);

        $this->runCheck('node.heartbeat');

        $this->assertSame('fail', $this->res('node.heartbeat', $srv->id)->status);
        $this->assertSame('fail', $this->res('node.heartbeat', $docker->id)->status);
        $this->assertSame(0, AgentCommand::allTenants()->count());
    }

    /** db-ent-pmm-db, 2026-11-29: MariaDB OOM-killed at its 1 GiB cgroup limit during the pre-update backup. */
    public function test_a_database_near_its_memory_limit_and_container_states(): void
    {
        $srv = $this->server($this->staff);
        $app = Application::allTenants()->create(['organization_id' => $this->staff->id, 'name' => 'ent-pmm', 'kind' => 'customer', 'source_type' => 'image', 'image' => 'worksuite-server:3.1.0', 'server_id' => $srv->id, 'port' => 8080, 'status' => 'running']);
        $c = fn (array $a) => Container::allTenants()->create(array_merge(['organization_id' => $this->staff->id, 'server_id' => $srv->id, 'docker_id' => Str::random(12), 'state' => 'running'], $a));
        $db = $c(['name' => 'db-ent-pmm-db', 'image' => 'mariadb:11.4', 'mem_mb' => 1000, 'spec' => ['memory_mb' => 1024]]);
        $okDb = $c(['name' => 'db-ok', 'image' => 'postgres:16', 'mem_mb' => 200, 'spec' => ['memory_mb' => 1024]]);
        $looping = $c(['name' => 'app-loop', 'image' => 'x', 'state' => 'restarting', 'application_id' => $app->id]);
        $stopped = $c(['name' => 'app-ent-pmm', 'image' => 'worksuite-server:3.1.0', 'state' => 'exited', 'application_id' => $app->id]);
        $sick = $c(['name' => 'app-sick', 'image' => 'x', 'health' => 'unhealthy']);

        $this->runCheck('container.db_memory');
        $this->runCheck('container.state');

        $this->assertSame('fail', $this->res('container.db_memory', $db->id)->status);
        $this->assertSame('ok', $this->res('container.db_memory', $okDb->id)->status);
        $this->assertSame('fail', $this->res('container.state', $looping->id)->status);
        $this->assertSame('fail', $this->res('container.state', $stopped->id)->status);
        $this->assertSame('warn', $this->res('container.state', $sick->id)->status);
    }

    /** License Manager drill, 2026-12-01: the restore failed on tmpfs ownership. A failed restore test is a finding. */
    public function test_backup_overdue_failed_and_failed_restore_test(): void
    {
        $p = fn (array $a) => BackupPolicy::allTenants()->create(array_merge(['organization_id' => $this->staff->id, 'name' => 'p'.Str::random(4), 'target_type' => 'server', 'target_id' => (string) Str::uuid(),
            'method' => 'restic', 'schedule' => '0 2 * * *', 'destination' => 'local', 'retention_days' => 7, 'enabled' => true], $a));
        $drill = $p(['name' => 'lic-manager', 'last_restore_test_status' => 'failed', 'last_restore_test_at' => now()->subDay()]);
        BackupJob::allTenants()->create(['organization_id' => $this->staff->id, 'backup_policy_id' => $drill->id, 'target_type' => 'server', 'target_id' => (string) Str::uuid(), 'trigger' => 'schedule', 'status' => 'succeeded', 'created_at' => now()->subHours(3)]);
        $failed = $p(['name' => 'dc']);
        BackupJob::allTenants()->create(['organization_id' => $this->staff->id, 'backup_policy_id' => $failed->id, 'target_type' => 'server', 'target_id' => (string) Str::uuid(), 'trigger' => 'schedule', 'status' => 'failed', 'error' => 'no space left on device', 'created_at' => now()->subHours(3)]);

        $this->runCheck('backup.health');

        $this->assertSame('warn', $this->res('backup.health', $drill->id)->status);
        $this->assertStringContainsString('restore test failed', $this->res('backup.health', $drill->id)->summary);
        $this->assertContains($this->res('backup.health', $failed->id)->status, ['warn', 'fail']);
    }

    public function test_stuck_and_failed_enterprise_updates(): void
    {
        $dep = $this->enterprise([]);
        EnterpriseUpdate::query()->create(['organization_id' => $this->staff->id, 'enterprise_deployment_id' => $dep->id, 'from_version' => 'a', 'to_version' => 'b',
            'trigger' => 'manual', 'dedupe_key' => 'k2', 'status' => 'deploying', 'started_at' => now()->subHours(5)]);

        $this->runCheck('enterprise.update');

        $this->assertSame('fail', $this->res('enterprise.update', $dep->id)->status);
        $this->assertStringContainsString('has been deploying since', $this->res('enterprise.update', $dep->id)->summary);
    }

    // ── runner, visibility, notifications, API ─────────────────────────────────────────────────────────────────

    public function test_a_target_that_disappears_resolves_its_incident_and_repeat_runs_count_occurrences(): void
    {
        $srv = $this->server($this->staff, ['name' => 'gone', 'last_heartbeat_at' => now()->subHour()]);
        $this->runCheck('node.heartbeat');
        $this->runCheck('node.heartbeat');
        $a = $this->incident('node.heartbeat', $srv->id);
        $this->assertSame(2, $a->occurrences);
        $this->assertSame(1, Alert::allTenants()->where('source', 'devops')->count(), 'one incident per target, not one per run');

        $srv->delete();
        $this->runCheck('node.heartbeat');

        $this->assertSame('resolved', $a->fresh()->status);
        $this->assertNull(DevopsCheckResult::allTenants()->where('target_id', $srv->id)->first());
    }

    public function test_customers_never_see_devops_incidents_and_followups_leave_them_alone(): void
    {
        $this->server($this->staff, ['name' => 'down', 'last_heartbeat_at' => now()->subHour()]);
        $this->runCheck('node.heartbeat');
        Alert::allTenants()->where('source', 'devops')->update(['organization_id' => $this->customer->id]);   // worst case: in their org

        $rows = $this->api($this->customerToken)->getJson('/api/v1/app/incidents')->assertOk()->json('data');
        $this->assertSame([], $rows);

        $f = app(\App\Services\UptimeService::class)->followUpOpenIncidents();
        $this->assertSame(0, $f['escalated'] + $f['renotified']);
    }

    public function test_notifications_are_off_by_default_and_go_to_the_staff_channels_when_on(): void
    {
        NotificationChannel::allTenants()->create(['organization_id' => $this->staff->id, 'name' => 'ops', 'type' => 'log', 'config' => [], 'enabled' => true]);
        $sent = [];
        $this->mock(NotificationService::class, function ($m) use (&$sent) {
            $m->shouldReceive('send')->andReturnUsing(function ($channel, $title) use (&$sent) {
                $sent[] = $title;

                return true;
            });
        });
        $this->server($this->staff, ['name' => 'down', 'last_heartbeat_at' => now()->subHour()]);
        $this->runCheck('node.heartbeat');
        $this->assertSame([], $sent);

        config(['devops.notify' => true]);
        $this->server($this->staff, ['name' => 'down2', 'last_heartbeat_at' => now()->subHour()]);
        $this->runCheck('node.heartbeat');
        $this->assertCount(1, $sent, 'only the new incident notifies');
        $this->assertStringContainsString('[CRITICAL] down2 stopped reporting', $sent[0]);
    }

    public function test_the_api_is_for_platform_staff_and_runs_one_check_on_demand(): void
    {
        $this->server($this->staff, ['name' => 'down', 'last_heartbeat_at' => now()->subHour()]);

        $run = $this->api($this->staffToken)->postJson('/api/v1/devops/checks/run', ['check' => 'node.heartbeat'])->assertOk()->json('data');
        $this->assertSame(1, $run['fail']);
        $over = $this->api($this->staffToken)->getJson('/api/v1/devops/overview')->assertOk()->json('data');
        $this->assertSame(1, $over['incidents']['open']);
        $this->assertSame('recommend', $over['mode']);
        $inc = $this->api($this->staffToken)->getJson('/api/v1/devops/incidents')->assertOk()->json('data');
        $this->assertCount(1, $inc);
        $one = $this->api($this->staffToken)->getJson('/api/v1/devops/incidents/'.$inc[0]['id'])->assertOk()->json('data');
        $this->assertSame('node.heartbeat', $one['result']['check_key']);
        $this->assertNotEmpty($this->api($this->staffToken)->getJson('/api/v1/devops/checks?status=fail')->assertOk()->json('data'));
        $this->api($this->staffToken)->postJson('/api/v1/devops/checks/run', ['check' => 'nope'])->assertStatus(422);

        $this->api($this->customerToken)->getJson('/api/v1/devops/overview')->assertForbidden();
        $this->api($this->customerToken)->postJson('/api/v1/devops/checks/run', ['check' => 'node.heartbeat'])->assertForbidden();
    }

    public function test_the_artisan_command_and_the_schedule(): void
    {
        $this->artisan('devops:check', ['group' => 'fast'])->assertExitCode(0);
        $this->artisan('devops:check', ['group' => 'bogus'])->assertExitCode(1);
        $this->artisan('devops:check', ['--check' => 'nope'])->assertExitCode(1);

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => (string) $e->command);
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'devops:check fast')));
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'devops:check slow')));
    }

    public function test_every_check_is_registered_and_none_writes_outside_its_results(): void
    {
        $keys = array_keys(CheckRunner::registry());
        foreach (['node.heartbeat', 'node.disk', 'container.state', 'container.db_memory', 'deployment.recent', 'enterprise.update', 'app.migrations', 'domain.dns', 'domain.redirects', 'tls.expiry', 'backup.health'] as $k) {
            $this->assertContains($k, $keys);
        }
        Http::fake();
        app(CheckRunner::class)->run();
        $this->assertSame(0, AgentCommand::allTenants()->count());
        $this->assertSame(0, Server::allTenants()->where('maintenance', true)->count());
    }
}
