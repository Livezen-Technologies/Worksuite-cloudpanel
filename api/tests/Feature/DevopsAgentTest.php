<?php

namespace Tests\Feature;

use App\Devops\CheckRunner;
use App\Models\AgentCommand;
use App\Models\Container;
use App\Models\DevopsCheckResult;
use App\Models\Organization;
use App\Support\AgentRelease;
use Tests\TestCase;

/**
 * DEVOPS phase 1c: what agent 1.3.0 adds (restart count, exit code, OOM kills; host.disk_usage; the fixed probe
 * catalogue) and signed agent releases (agent:publish checks release.json before copying anything).
 */
class DevopsAgentTest extends TestCase
{
    private Organization $staff;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->staff, $this->token] = $this->org('super_admin', 'Livezen Technologies');
    }

    private function rpc(string $tool, array $args)
    {
        return $this->api($this->token)->postJson('/api/v1/admin/devops/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])
            ->assertOk()->json('result.structuredContent.result');
    }

    /** db-ent-pmm-db, 2026-11-29: the kernel killed MariaDB at its cgroup limit. Agent 1.3.0 reports it. */
    public function test_the_heartbeat_stores_restarts_exit_code_and_oom_and_the_check_names_it(): void
    {
        $server = $this->server($this->staff, ['name' => 'livezen-node-05']);
        [$secret] = $this->enrollAgent($server, $this->token);
        $this->heartbeat($secret, ['agent_version' => '1.3.0', 'containers' => [
            ['docker_id' => 'db1', 'name' => 'db-ent-pmm-db', 'image' => 'mariadb:11', 'state' => 'restarting', 'health' => '', 'ports' => [],
                'restart_count' => 7, 'exit_code' => 137, 'oom_killed' => true, 'started_at' => '2026-11-29T18:59:01Z', 'finished_at' => '2026-11-29T19:00:12Z'],
            ['docker_id' => 'w1', 'name' => 'web', 'image' => 'nginx', 'state' => 'running', 'health' => 'healthy', 'ports' => []],
        ]]);

        $db = Container::allTenants()->where('name', 'db-ent-pmm-db')->firstOrFail();
        $this->assertSame(7, (int) $db->restart_count);
        $this->assertSame(137, (int) $db->exit_code);
        $this->assertTrue($db->oom_killed);
        $this->assertSame('2026-11-29T19:00:12+00:00', $db->finished_at->toIso8601String());
        $this->assertNull(Container::allTenants()->where('name', 'web')->value('restart_count'), 'an older agent\'s silence is not zero');

        app(CheckRunner::class)->run(null, 'container.state');
        $r = DevopsCheckResult::allTenants()->where('check_key', 'container.state')->where('target_id', $db->id)->firstOrFail();
        $this->assertSame('fail', $r->status);
        $this->assertStringContainsString('out of memory', $r->summary);
        $this->assertSame(137, $r->evidence['exit_code']);
    }

    public function test_disk_usage_and_the_migration_probe_are_queued_once_then_answered(): void
    {
        $server = $this->server($this->staff, ['name' => 'livezen-node-06']);
        [$secret] = $this->enrollAgent($server, $this->token);
        $this->heartbeat($secret, ['agent_version' => '1.3.0', 'containers' => [['docker_id' => 'a1', 'name' => 'app-ent-pmm', 'image' => 'worksuite-server:3.1.0', 'state' => 'running', 'ports' => []]]]);

        $first = $this->rpc('server.disk_usage', ['server' => 'livezen-node-06']);
        $this->assertSame('queued', $first['state']);
        $this->assertSame('queued', $this->rpc('server.disk_usage', ['server' => 'livezen-node-06'])['state']);
        $this->assertSame(1, AgentCommand::allTenants()->where('type', 'host.disk_usage')->count(), 'never a second command while one is in flight');

        $cmd = collect($this->heartbeat($secret)['commands'])->firstWhere('type', 'host.disk_usage');
        $this->assertSame([], (array) $cmd['payload'], 'the panel names no roots: the agent\'s fixed list applies');
        $this->commandResult($secret, $cmd['id'], 'succeeded', ['output' => ['roots' => [['root' => '/var/backups', 'total_mb' => 380000, 'largest' => [['path' => '/var/backups/update-center', 'size_mb' => 375000]]]]]])->assertOk();
        $done = $this->rpc('server.disk_usage', ['server' => 'livezen-node-06']);
        $this->assertSame('done', $done['state']);
        $this->assertTrue($done['result']['untrusted']);
        $this->assertSame('/var/backups/update-center', $done['result']['content']['roots'][0]['largest'][0]['path']);

        $this->assertSame('queued', $this->rpc('app.migrations', ['container' => 'app-ent-pmm'])['state']);
        $probe = collect($this->heartbeat($secret)['commands'])->firstWhere('type', 'app.probe');
        $this->assertSame(['container' => 'app-ent-pmm', 'probe' => 'worksuite.migrate_pending'], (array) $probe['payload']);
        $this->commandResult($secret, $probe['id'], 'succeeded', ['output' => ['probe' => 'worksuite.migrate_pending', 'exit_code' => 1, 'output' => '{"status":"pending","pending":29}']])->assertOk();
        $this->assertStringContainsString('"pending":29', $this->rpc('app.migrations', ['container' => 'app-ent-pmm'])['result']['content']['output']);
    }

    public function test_nothing_is_sent_to_an_offline_server(): void
    {
        $this->server($this->staff, ['name' => 'down', 'last_heartbeat_at' => now()->subHour()]);

        $this->assertSame('offline', $this->rpc('server.disk_usage', ['server' => 'down'])['state']);
        $this->assertSame(0, AgentCommand::allTenants()->count());
    }

    // ── signed releases ────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string, 2: string} [dir, base64 public key, base64 secret key] */
    private function signedRelease(string $version = '1.3.0'): array
    {
        $dir = sys_get_temp_dir().'/wscp-rel-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $kp = sodium_crypto_sign_keypair();
        $bin = "\x7fELF agent {$version}";
        file_put_contents("{$dir}/dockermgr-agent-linux-amd64", $bin);
        file_put_contents("{$dir}/release.json", json_encode(['version' => $version, 'key_id' => 'abc123',
            'url' => ['amd64' => 'https://panel.test/agent/v1/download/dockermgr-agent-linux-amd64'],
            'sha256' => ['amd64' => hash('sha256', $bin)],
            'signature' => ['amd64' => base64_encode(sodium_crypto_sign_detached($bin, sodium_crypto_sign_secretkey($kp)))]]));

        return [$dir, base64_encode(sodium_crypto_sign_publickey($kp)), base64_encode(sodium_crypto_sign_secretkey($kp))];
    }

    public function test_a_release_is_checked_before_it_is_published(): void
    {
        [$dir, $pub] = $this->signedRelease();
        $target = sys_get_temp_dir().'/wscp-pub-'.bin2hex(random_bytes(4));
        config(['platform.agent_binary_dir' => $target, 'platform.agent_install_script' => '/nonexistent']);

        $this->assertSame([], AgentRelease::problems(json_decode(file_get_contents("{$dir}/release.json"), true), ["{$dir}/dockermgr-agent-linux-amd64"], $pub));
        $other = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        config(['platform.agent_update_public_key' => $other]);
        $this->artisan('agent:publish', ['--from' => $dir])->assertExitCode(1);
        $this->assertFileDoesNotExist("{$target}/release.json", 'nothing is copied when the signature does not verify');

        config(['platform.agent_update_public_key' => $pub]);
        $this->artisan('agent:publish', ['--from' => $dir])->assertExitCode(0);
        $this->assertFileExists("{$target}/release.json");
        $this->assertFileExists("{$target}/dockermgr-agent-linux-amd64");

        // The panel's update command now carries the signature the agent verifies.
        $server = $this->server($this->staff, ['name' => 'n1', 'agent_version' => '1.2.7']);
        $payload = (fn () => $this->updatePayload())->call(app(\App\Services\ServerService::class));
        $this->assertSame('1.3.0', $payload['version']);
        $this->assertNotEmpty($payload['signature']);
        $this->assertSame($server->id, $server->fresh()->id);

        // A binary rebuilt after signing is refused.
        file_put_contents("{$dir}/dockermgr-agent-linux-amd64", 'tampered');
        $this->artisan('agent:publish', ['--from' => $dir])->assertExitCode(1);
    }

    public function test_unsigned_binaries_need_an_explicit_flag(): void
    {
        [$dir] = $this->signedRelease();
        unlink("{$dir}/release.json");
        config(['platform.agent_binary_dir' => sys_get_temp_dir().'/wscp-pub-'.bin2hex(random_bytes(4)), 'platform.agent_install_script' => '/nonexistent']);

        $this->artisan('agent:publish', ['--from' => $dir])->assertExitCode(1);
        $this->artisan('agent:publish', ['--from' => $dir, '--allow-unsigned' => true])->assertExitCode(0);
    }
}
