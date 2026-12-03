<?php

namespace Tests\Feature;

use App\Models\AgentCommand;
use App\Models\Alert;
use App\Models\Organization;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\SshAccessPolicy;
use App\Models\SshServerManager;
use App\Models\UserSshKey;
use App\Services\CommandBus;
use App\Services\SshAccessService;
use App\Support\SshKeys;
use App\Support\Tenant;
use App\Support\Totp;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SSH access, spec v2 (docs/ssh-access/PLAN.md §11): Server Managers scoped to their servers, approval limits set
 * by the Super Admin, no self-approval, no privilege increase on approve, statuses driven by the agent, connection
 * details only for a provisioned access, emergency root, and agent events in the timeline.
 */
class SshAccessV2Test extends TestCase
{
    private Organization $org;

    private array $u = [];   // key => [User, token]

    private Server $a;

    private Server $b;

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $org, $superToken] = $this->org('super_admin');
        $this->org = $org;
        $this->u['super'] = [$super, $superToken];
        foreach (['mgr' => 'server_manager', 'mgr2' => 'server_manager', 'staff' => 'support', 'infra' => 'infra_admin'] as $k => $role) {
            $this->u[$k] = $this->member($org, $role);
        }
        $this->a = $this->server($org, ['environment' => 'production', 'name' => 'node-a']);
        $this->b = $this->server($org, ['environment' => 'production', 'name' => 'node-b']);
        $this->as('super')->postJson("/api/v1/servers/{$this->a->id}/ssh/managers", ['user_id' => $this->id('mgr')])->assertCreated();
    }

    private function as(string $who): static
    {
        return $this->api($this->u[$who][1]);
    }

    private function id(string $who): string
    {
        return $this->u[$who][0]->id;
    }

    private function body(array $over = []): array
    {
        return array_merge(['access_level' => 'standard', 'connection_methods' => ['web'], 'duration_minutes' => 60,
            'purpose' => 'Investigate disk pressure on the node (TCK-42)'], $over);
    }

    private function request(string $who, Server $server, array $over = []): string
    {
        $res = $this->as($who)->postJson("/api/v1/servers/{$server->id}/ssh/access", $this->body($over))->assertCreated();

        return $res->json('data.id');
    }

    private function serverPolicy(Server $server, array $over): void
    {
        app(Tenant::class)->as($this->org->id, fn () => SshAccessPolicy::create(array_merge(SshAccessService::defaults(), [
            'name' => 'Server '.$server->name, 'scope' => 'server', 'scope_value' => $server->id, 'is_default' => false, 'enabled' => true], $over)));
    }

    private function enableEnforcement(): void
    {
        config(['security.ssh_access.enforce' => true, 'security.ssh_access.ca_kek' => 'base64:'.base64_encode(random_bytes(32))]);
    }

    private function ready(Server $server): void
    {
        $this->as('super')->postJson("/api/v1/servers/{$server->id}/ssh/enforcement")->assertStatus(202);
        $this->agentResult($this->commands('ssh.configure')->last(), true);
        $this->assertSame('ready', $server->fresh()->ssh_enforcement);
    }

    private function commands(string $type)
    {
        return AgentCommand::allTenants()->where('type', $type)->orderBy('created_at')->get();
    }

    private function agentResult(AgentCommand $c, bool $ok, ?string $message = null): void
    {
        app(Tenant::class)->set(null);
        app(CommandBus::class)->applyResult($c, $ok ? 'succeeded' : 'failed', null, $message, null);
    }

    private function key(string $who): UserSshKey
    {
        $k = SshKeys::generate('laptop');

        return UserSshKey::create(['user_id' => $this->id($who), 'name' => 'laptop', 'public_key' => $k['public'], 'fingerprint' => $k['fingerprint']]);
    }

    private function mfa(string $who): string
    {
        $secret = Totp::generateSecret();
        $this->u[$who][0]->forceFill(['mfa_secret' => $secret, 'mfa_enabled' => true])->save();

        return $secret;
    }

    private function deniedCount(): int
    {
        return SshAccessEvent::allTenants()->where('event', 'denied')->count();
    }

    // ------------------------------------------------------------ Server Manager scope

    public function test_server_manager_role_reuses_iam_and_holds_ssh_rights_on_assigned_servers_only(): void
    {
        $rbac = app(\App\Support\Rbac::class);
        foreach (['ssh.view', 'ssh.view_all', 'ssh.request', 'ssh.approve', 'ssh.extend', 'ssh.revoke'] as $p) {
            $this->assertSame('assigned', $rbac->grant('server_manager', $p)['constraint'] ?? null, $p);
        }
        foreach (['ssh.policies', 'ssh.emergency', 'ssh.assign', 'servers.view'] as $p) {
            $this->assertNull($rbac->grant('server_manager', $p), "server_manager must not hold {$p}");
        }

        // Only someone whose role approves on assigned servers can be assigned; only a Super Admin assigns.
        $this->as('super')->postJson("/api/v1/servers/{$this->a->id}/ssh/managers", ['user_id' => $this->id('staff')])->assertStatus(422);
        $this->as('mgr')->postJson("/api/v1/servers/{$this->b->id}/ssh/managers", ['user_id' => $this->id('mgr')])->assertForbidden();
        $this->as('infra')->postJson("/api/v1/servers/{$this->b->id}/ssh/managers", ['user_id' => $this->id('mgr2')])->assertCreated(); // infra holds ssh.policies on all servers
        $this->assertSame(2, SshServerManager::allTenants()->count());
        $this->as('super')->getJson("/api/v1/servers/{$this->a->id}/ssh/managers")->assertOk()->assertJsonPath('data.0.user.id', $this->id('mgr'));
        $this->as('super')->deleteJson("/api/v1/servers/{$this->b->id}/ssh/managers/{$this->id('mgr2')}")->assertOk();
        $this->assertSame(1, SshServerManager::allTenants()->count());
    }

    public function test_server_manager_is_denied_on_other_servers_and_the_denial_is_recorded(): void
    {
        $onA = $this->request('staff', $this->a);
        $onB = $this->request('staff', $this->b);
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($onA)->status);

        $this->as('mgr')->getJson('/api/v1/ssh/servers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->a->id);
        $list = $this->as('mgr')->getJson("/api/v1/servers/{$this->a->id}/ssh/access")->assertOk();
        $this->assertSame('server_manager', $list->json('scope.kind'));
        $this->assertSame('standard', $list->json('scope.max_profile'));
        $this->assertFalse($list->json('scope.policies'));

        $before = $this->deniedCount();
        $this->as('mgr')->getJson("/api/v1/servers/{$this->b->id}/ssh/access")->assertForbidden();
        $this->as('mgr')->getJson("/api/v1/servers/{$this->b->id}/ssh/activity")->assertForbidden();
        $this->assertContains($this->as('mgr')->postJson("/api/v1/ssh/access/{$onB}/approve")->status(), [403, 404]);
        $this->assertContains($this->as('mgr')->postJson("/api/v1/ssh/access/{$onB}/revoke", ['reason' => 'not mine'])->status(), [403, 404]);
        $this->assertGreaterThanOrEqual($before + 2, $this->deniedCount());
        $this->assertTrue(\App\Models\AuditLog::where('action', 'ssh.denied')->exists());
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($onB)->status);

        // The central list shows a manager the requests on their servers only.
        $ids = collect($this->as('mgr')->getJson('/api/v1/ssh/access?per_page=100')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($onA, $ids);
        $this->assertNotContains($onB, $ids);

        // On their own server, within the limit: allowed.
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$onA}/approve", ['access_level' => 'standard'])->assertOk()->assertJsonPath('data.status', 'active');
    }

    // ------------------------------------------------------------ approval rules

    public function test_approval_above_the_limit_a_changed_profile_and_self_approval_are_denied(): void
    {
        $sudo = $this->request('staff', $this->a, ['access_level' => 'admin']);
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$sudo}/approve")->assertForbidden();
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($sudo)->status);

        // An approver cannot silently change the profile, in either direction.
        $std = $this->request('staff', $this->a);
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$std}/approve", ['access_level' => 'admin'])->assertForbidden();
        $this->as('super')->postJson("/api/v1/ssh/access/{$sudo}/approve", ['access_level' => 'standard'])->assertForbidden();
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($std)->status);

        // A Server Manager's own request is never auto-approved and never self-approved.
        $own = $this->request('mgr', $this->a);
        $this->assertSame('pending', SshAccessGrant::allTenants()->find($own)->status);
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$own}/approve")->assertForbidden();

        // A Super Admin decides above the limit.
        $this->as('super')->postJson("/api/v1/ssh/access/{$sudo}/approve", ['access_level' => 'admin'])->assertOk()->assertJsonPath('data.status', 'active');

        // Raising the limit to sudo lets the manager approve sudo; "none" stops everything.
        $this->serverPolicy($this->a, ['manager_max_profile' => 'sudo']);
        $sudo2 = $this->request('staff', $this->a, ['access_level' => 'admin']);
        $this->as('mgr')->getJson("/api/v1/servers/{$this->a->id}/ssh/access")->assertJsonPath('scope.max_profile', 'sudo');
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$sudo2}/approve")->assertOk();

        SshAccessPolicy::allTenants()->where('scope', 'server')->update(['manager_max_profile' => 'none', 'manager_may_revoke' => false]);
        $std2 = $this->request('staff', $this->a);
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$std2}/approve")->assertForbidden();
        $this->as('mgr')->postJson("/api/v1/ssh/access/{$sudo2}/revoke", ['reason' => 'task done'])->assertForbidden();
        $this->as('super')->postJson("/api/v1/ssh/access/{$sudo2}/revoke", ['reason' => 'task done'])->assertOk();
    }

    public function test_sudo_limit_is_capped_when_the_policy_forbids_sudo(): void
    {
        $this->serverPolicy($this->a, ['manager_max_profile' => 'sudo', 'allow_sudo' => false, 'access_levels' => ['monitoring', 'standard']]);
        $this->as('mgr')->getJson("/api/v1/servers/{$this->a->id}/ssh/access")->assertOk()->assertJsonPath('scope.max_profile', 'standard');
    }

    public function test_policy_writes_need_full_reach(): void
    {
        $body = array_merge(SshAccessService::defaults(), ['name' => 'Mine', 'scope' => 'server', 'scope_value' => $this->a->id, 'manager_max_profile' => 'sudo']);
        $this->as('mgr')->postJson('/api/v1/ssh/policies', $body)->assertForbidden();
        $this->as('super')->postJson('/api/v1/ssh/policies', $body)->assertCreated()->assertJsonPath('data.manager_max_profile', 'sudo');
        $this->as('super')->postJson('/api/v1/ssh/policies', array_merge($body, ['scope_value' => $this->b->id, 'manager_max_profile' => 'root']))->assertStatus(422);
    }

    // ------------------------------------------------------------ truthful status and connection

    public function test_without_enforcement_an_open_access_shows_approved_and_offers_no_connection(): void
    {
        $id = $this->request('staff', $this->a);
        $this->as('super')->postJson("/api/v1/ssh/access/{$id}/approve")->assertOk();
        $g = $this->as('staff')->getJson("/api/v1/ssh/access/{$id}")->assertOk()->json('data');
        $this->assertSame(['active', 'approved', false], [$g['status'], $g['display_status'], $g['provisioned']]);
        $this->assertSame('standard', $g['profile']);
        $this->assertFalse($g['connect']['external']['available']);
        $this->assertFalse($g['connect']['terminal']['available']);
        $this->assertFalse($g['can']['certificate'] ?? false);

        $stats = $this->as('super')->getJson("/api/v1/servers/{$this->a->id}/ssh/access")->json('stats');
        $this->assertSame([1, 0, null], [$stats['active'], $stats['provisioned'], $stats['live_sessions']]);
        $cov = $this->as('super')->getJson("/api/v1/servers/{$this->a->id}/ssh/access")->json('coverage');
        $this->assertSame('unsupported', $cov['terminal_recording']['state']);
        $this->assertSame('off', $cov['server_log']['state']);
    }

    public function test_status_follows_the_agent_and_connection_details_need_a_provisioned_access(): void
    {
        $this->enableEnforcement();
        $dev = $this->server($this->org, ['environment' => 'development']);
        $this->ready($dev);
        $key = $this->key('staff');
        $id = $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/access", $this->body(['user_id' => $this->id('staff'), 'connection_methods' => ['ssh'], 'user_ssh_key_id' => $key->id]))
            ->assertCreated()->json('data.id');

        $g = $this->as('staff')->getJson("/api/v1/ssh/access/{$id}")->json('data');
        $this->assertSame('provisioning', $g['display_status']);
        $this->assertFalse($g['connect']['external']['available']);

        $this->agentResult($this->commands('ssh.grant')->last(), true);
        $g = $this->as('staff')->getJson("/api/v1/ssh/access/{$id}")->json('data');
        $this->assertSame(['active', true], [$g['display_status'], $g['provisioned']]);
        $ext = $g['connect']['external'];
        $this->assertTrue($ext['available']);
        $this->assertMatchesRegularExpression('/^ws-[0-9a-f]{8}$/', $ext['account']);
        $this->assertSame($key->fingerprint, $ext['key_fingerprint']);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($g));
        $this->assertStringNotContainsString($key->public_key, json_encode($g));
        // Someone else viewing the same access sees no connection details.
        $this->assertFalse($this->as('super')->getJson("/api/v1/ssh/access/{$id}")->json('data.connect.external.available'));

        // Payload carries the audit fields and no secret.
        $payload = $this->commands('ssh.grant')->last()->payload;
        $this->assertSame($this->id('staff'), $payload['audit']['target_user_id']);
        $this->assertFalse($payload['emergency']);

        // A failed provisioning shows Failed and never Active.
        $id2 = $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/access", $this->body(['user_id' => $this->id('staff'), 'connection_methods' => ['ssh'], 'user_ssh_key_id' => $key->id]))
            ->assertCreated()->json('data.id');
        $this->agentResult($this->commands('ssh.grant')->last(), false, 'useradd failed');
        $g2 = $this->as('staff')->getJson("/api/v1/ssh/access/{$id2}")->json('data');
        $this->assertSame('failed', $g2['display_status']);
        $this->assertFalse($g2['connect']['external']['available']);
    }

    public function test_pending_expired_and_revoked_accesses_cannot_connect(): void
    {
        $svc = app(SshAccessService::class);
        $pending = $this->request('staff', $this->a);
        app(Tenant::class)->set($this->org->id);
        $this->assertFalse($svc->authorizeConnection(SshAccessGrant::find($pending), $this->u['staff'][0], 'web'));
        $this->assertFalse($this->as('staff')->getJson("/api/v1/ssh/access/{$pending}")->json('data.connect.external.available'));

        $this->as('super')->postJson("/api/v1/ssh/access/{$pending}/approve")->assertOk();
        app(Tenant::class)->set($this->org->id);
        $this->assertTrue($svc->authorizeConnection(SshAccessGrant::find($pending), $this->u['staff'][0], 'web'));

        $this->as('super')->postJson("/api/v1/ssh/access/{$pending}/revoke", ['reason' => 'task done'])->assertOk();
        app(Tenant::class)->set($this->org->id);
        $this->assertFalse($svc->authorizeConnection(SshAccessGrant::find($pending), $this->u['staff'][0], 'web'));
        $this->assertSame('revoked', $this->as('staff')->getJson("/api/v1/ssh/access/{$pending}")->json('data.display_status'));

        $exp = $this->request('staff', $this->a);
        $this->as('super')->postJson("/api/v1/ssh/access/{$exp}/approve")->assertOk();
        $this->travel(2)->hours();
        $this->artisan('ssh:expire')->assertSuccessful();
        app(Tenant::class)->set($this->org->id);
        $this->assertFalse($svc->authorizeConnection(SshAccessGrant::find($exp), $this->u['staff'][0], 'web'));
        $this->assertSame('expired', $this->as('staff')->getJson("/api/v1/ssh/access/{$exp}")->json('data.display_status'));
    }

    // ------------------------------------------------------------ emergency root

    public function test_emergency_root_is_super_admin_only_with_a_step_up_and_at_most_an_hour(): void
    {
        $this->enableEnforcement();
        $dev = $this->server($this->org, ['environment' => 'development']);
        $this->ready($dev);
        $key = $this->key('super');
        $body = ['duration_minutes' => 30, 'purpose' => 'Disk full, the node is down (INC-9)', 'user_ssh_key_id' => $key->id];

        $infraKey = $this->key('infra');
        $this->as('infra')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", ['user_ssh_key_id' => $infraKey->id] + $body)->assertForbidden();
        $this->as('mgr')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", $body)->assertForbidden();
        $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", $body)->assertForbidden()->assertJsonPath('error.code', 'mfa_required');

        $secret = $this->mfa('super');
        $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", $body + ['otp' => '000000'])->assertStatus(422);
        $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", array_merge($body, ['duration_minutes' => 120, 'otp' => Totp::code($secret)]))->assertStatus(422);
        $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", array_merge($body, ['user_ssh_key_id' => $infraKey->id, 'otp' => Totp::code($secret)]))->assertStatus(422);

        $g = $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", $body + ['otp' => Totp::code($secret)])->assertCreated()->json('data');
        $this->assertSame(['active', true, 'emergency_root', ['ssh']], [$g['status'], $g['emergency'], $g['profile'], $g['connection_methods']]);
        $this->assertTrue(Alert::allTenants()->where('severity', 'critical')->where('resource_id', $dev->id)->exists());
        $this->assertTrue(SshAccessEvent::allTenants()->where('event', 'emergency_opened')->exists());
        $payload = $this->commands('ssh.grant')->last()->payload;
        $this->assertTrue($payload['emergency']);
        $this->assertNotSame('root', $payload['account'] ?? null);

        // No extension; a Server Manager never approves or receives it.
        $this->as('super')->postJson("/api/v1/ssh/access/{$g['id']}/extend", ['minutes' => 60])->assertStatus(409);

        // Switched off by policy: refused. (Past the 6-per-minute throttle first.)
        $this->travel(2)->minutes();
        $this->serverPolicy($dev, ['allow_emergency' => false]);
        $this->as('super')->postJson("/api/v1/servers/{$dev->id}/ssh/emergency", $body + ['otp' => Totp::code($secret)])->assertStatus(409);
    }

    // ------------------------------------------------------------ agent events

    public function test_agent_events_arrive_with_the_heartbeat_once_and_unknown_events_are_dropped(): void
    {
        $grant = $this->request('staff', $this->a);
        [$secret] = $this->enrollAgent($this->a, $this->u['super'][1]);
        $events = [
            ['id' => '1733200000000000000-a1b2c3d4e5f6', 'ts' => now()->toIso8601ZuluString(), 'event' => 'ssh_login_accepted', 'grant_id' => $grant,
                'account' => 'ws-0a1b2c3d', 'source_ip' => '203.0.113.9', 'key_fingerprint' => 'SHA256:abc', 'private_key' => 'must not be stored'],
            ['id' => '1733200000000000001-a1b2c3d4e5f6', 'event' => 'rm_rf_everything', 'grant_id' => $grant],
            ['id' => 'bad id with spaces', 'event' => 'node_account_locked'],
            ['id' => '1733200000000000002-a1b2c3d4e5f6', 'event' => 'node_account_locked', 'grant_id' => (string) Str::uuid(), 'account' => 'ws-0a1b2c3d', 'home_kept' => true],
        ];
        $this->heartbeat($secret, ['ssh_events' => $events]);
        $this->heartbeat($secret, ['ssh_events' => $events]); // shipped twice: stored once

        $rows = SshAccessEvent::allTenants()->where('source', 'agent')->orderBy('id')->get();
        $this->assertSame(['ssh_login_accepted', 'node_account_locked'], $rows->pluck('event')->all());
        $this->assertSame($grant, $rows[0]->ssh_access_grant_id);
        $this->assertNull($rows[1]->ssh_access_grant_id, 'a grant id from another server or unknown is not linked');
        $this->assertSame('203.0.113.9', $rows[0]->ip);
        $this->assertArrayNotHasKey('private_key', $rows[0]->meta);
        $this->assertTrue(\App\Models\AuditLog::where('action', 'ssh.ssh_login_accepted')->exists());

        $act = $this->as('super')->getJson("/api/v1/servers/{$this->a->id}/ssh/activity?source=agent")->assertOk()->json('data');
        $this->assertCount(2, $act);
        $this->assertSame('agent', $act[0]['source']);
    }
}
