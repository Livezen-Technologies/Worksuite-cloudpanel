<?php

namespace Tests\Feature;

use App\Models\AgentCommand;
use App\Models\Alert;
use App\Models\Organization;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\SshCertificate;
use App\Models\SshCertificateAuthority;
use App\Models\UserSshKey;
use App\Services\CommandBus;
use App\Services\SshAccessService;
use App\Support\SshKeys;
use App\Support\Tenant;
use App\Support\Totp;
use Tests\TestCase;

/**
 * SSH Access Management phase 2, slice 1 (docs/ssh-access/PLAN.md §10): the user CA, certificates after an MFA
 * step-up, node enforcement through ssh.configure / ssh.grant / ssh.revoke, and failing closed everywhere.
 */
class SshEnforcementTest extends TestCase
{
    private Organization $org;

    private array $u = [];

    private Server $dev;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.ssh_access.enforce' => true, 'security.ssh_access.ca_kek' => 'base64:'.base64_encode(random_bytes(32))]);
        [$super, $org, $superToken] = $this->org('super_admin');
        $this->org = $org;
        $this->u['super'] = [$super, $superToken];
        $this->u['staff'] = $this->member($org, 'support');
        $this->dev = $this->server($org, ['environment' => 'development']);
    }

    private function as(string $who): static
    {
        return $this->api($this->u[$who][1]);
    }

    private function key(string $who): UserSshKey
    {
        $k = SshKeys::generate('laptop');

        return UserSshKey::create(['user_id' => $this->u[$who][0]->id, 'name' => 'laptop', 'public_key' => $k['public'], 'fingerprint' => $k['fingerprint']]);
    }

    private function grantBody(string $keyId, array $over = []): array
    {
        return array_merge(['user_id' => $this->u['staff'][0]->id, 'access_level' => 'standard', 'connection_methods' => ['ssh'], 'duration_minutes' => 60,
            'purpose' => 'Rotate the nginx logs on the node (TCK-77)', 'user_ssh_key_id' => $keyId], $over);
    }

    private function commands(string $type)
    {
        return AgentCommand::allTenants()->where('type', $type)->orderBy('created_at')->get();
    }

    private function agentResult(AgentCommand $c, bool $ok, ?string $message = null, ?array $output = null): void
    {
        app(Tenant::class)->set(null);
        app(CommandBus::class)->applyResult($c, $ok ? 'succeeded' : 'failed', null, $message, $output);
    }

    private function ready(Server $server): void
    {
        $this->as('super')->postJson("/api/v1/servers/{$server->id}/ssh/enforcement")->assertStatus(202)->assertJsonPath('data.state', 'pending');
        $this->agentResult($this->commands('ssh.configure')->last(), true);
        $this->assertSame('ready', $server->fresh()->ssh_enforcement);
    }

    /** An active, node-confirmed SSH access for staff on the dev server. */
    private function activeGrant(): SshAccessGrant
    {
        $this->ready($this->dev);
        $key = $this->key('staff');
        $id = $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))->assertCreated()->json('data.id');
        $grant = SshAccessGrant::allTenants()->find($id);
        $this->assertSame('active', $grant->status);
        $this->agentResult($this->commands('ssh.grant')->last(), true);

        return $grant->fresh();
    }

    private function enableMfa(string $who): string
    {
        $secret = Totp::generateSecret();
        $this->u[$who][0]->forceFill(['mfa_secret' => $secret, 'mfa_enabled' => true])->save();

        return $secret;
    }

    public function test_external_ssh_is_refused_until_the_node_confirms_the_configuration(): void
    {
        $key = $this->key('staff');
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))
            ->assertStatus(409)->assertJsonPath('error.code', 'ssh_not_enforceable');
        // The web terminal needs no node account in this phase, so it is still possible.
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id, ['connection_methods' => ['web']]))->assertCreated();

        // A failed configuration (an old agent) keeps it refused, with the reason on the server.
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/enforcement")->assertStatus(202);
        $cmd = $this->commands('ssh.configure')->last();
        $this->assertCount(1, $cmd->payload['ca_public_keys']);
        $this->assertStringStartsWith('ssh-ed25519 ', $cmd->payload['ca_public_keys'][0]);
        $this->assertStringStartsWith("SSHKRL\n", base64_decode($cmd->payload['krl']));
        $this->agentResult($cmd, false, 'rejected: unknown command type "ssh.configure"');
        $this->assertSame('failed', $this->dev->fresh()->ssh_enforcement);
        $this->assertStringContainsString('too old', $this->dev->fresh()->ssh_enforcement_message);
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))->assertStatus(409);

        // Only ssh.policies may configure a node.
        $this->as('staff')->postJson("/api/v1/servers/{$this->dev->id}/ssh/enforcement")->assertForbidden();
    }

    public function test_without_a_key_encryption_key_there_is_no_ca_and_no_ssh(): void
    {
        config(['security.ssh_access.ca_kek' => null]);
        $key = $this->key('staff');
        $this->dev->forceFill(['ssh_enforcement' => 'ready'])->save();
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))
            ->assertStatus(409)->assertJsonPath('error.code', 'ssh_ca_unavailable');
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/enforcement")->assertStatus(409);
    }

    public function test_activation_creates_one_account_per_grant_and_the_certificate_needs_a_step_up(): void
    {
        $this->ready($this->dev);
        $key = $this->key('staff');
        $id = $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))->assertCreated()->json('data.id');
        $grant = SshAccessGrant::allTenants()->find($id);
        $cmd = $this->commands('ssh.grant')->last();
        $this->assertSame('ws-'.substr(str_replace('-', '', $id), 0, 8), $cmd->payload['account']);
        $this->assertSame($cmd->payload['account'], $grant->unix_account);
        $this->assertSame('none', $cmd->payload['sudo']);
        $this->assertSame($grant->expires_at->utc()->format('Y-m-d\TH:i:s\Z'), $cmd->payload['expires_at']);
        $this->assertSame('pending', $grant->enforcement);

        // Not confirmed by the node yet: no certificate.
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate")->assertStatus(409)->assertJsonPath('error.code', 'ssh_not_enforced');
        $this->agentResult($cmd, true);
        $this->assertSame('enforced', $grant->fresh()->enforcement);
        $this->assertTrue(SshAccessEvent::where('ssh_access_grant_id', $id)->where('event', 'node_account_created')->exists());

        // The default policy asks for MFA: no second factor, no certificate; a wrong code neither.
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate")->assertStatus(403)->assertJsonPath('error.code', 'mfa_required');
        $secret = $this->enableMfa('staff');
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate", ['otp' => '000000'])->assertStatus(422);
        // Only the holder downloads it, not even a super admin.
        $this->as('super')->postJson("/api/v1/ssh/access/{$id}/certificate", ['otp' => Totp::code($secret)])->assertForbidden();

        $res = $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate", ['otp' => Totp::code($secret)])->assertCreated()->json('data');
        $this->assertStringStartsWith('ssh-ed25519-cert-v01@openssh.com ', $res['certificate']);
        $this->assertSame($grant->unix_account, $res['principal']);
        $this->assertSame($grant->fresh()->expires_at->toIso8601ZuluString(), $res['valid_before']);
        $this->assertStringContainsString("User {$grant->unix_account}", $res['ssh_config']);
        $this->assertStringContainsString("HostName {$this->dev->ip}", $res['ssh_config']);
        $this->assertSame(SshCertificateAuthority::where('status', 'current')->value('fingerprint'), $res['ca_fingerprint']);

        // A second download supersedes the first: one live certificate per grant.
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate", ['otp' => Totp::code($secret)])->assertCreated();
        $certs = SshCertificate::allTenants()->where('ssh_access_grant_id', $id)->orderBy('serial')->get();
        $this->assertCount(2, $certs);
        $this->assertNotNull($certs[0]->revoked_at);
        $this->assertNull($certs[1]->revoked_at);
        $this->assertSame($certs[0]->serial + 1, $certs[1]->serial);

        // The private CA key is stored encrypted, never in clear, and never in an event or the audit log.
        $ca = SshCertificateAuthority::first();
        $this->assertStringNotContainsString('PRIVATE', $ca->private_key_encrypted);
        $this->assertFalse(\DB::table('audit_logs')->where('meta', 'like', '%cert-v01%')->exists());
        $this->assertFalse(SshAccessEvent::where('meta', 'like', '%cert-v01%')->exists());
    }

    public function test_revocation_kills_the_account_and_unconfirmed_revocations_alert(): void
    {
        $grant = $this->activeGrant();
        $secret = $this->enableMfa('staff');
        $serial = $this->as('staff')->postJson("/api/v1/ssh/access/{$grant->id}/certificate", ['otp' => Totp::code($secret)])->assertCreated()->json('data.serial');

        $this->as('super')->postJson("/api/v1/ssh/access/{$grant->id}/revoke", ['reason' => 'Task done'])->assertOk();
        $cmd = $this->commands('ssh.revoke')->last();
        $this->assertSame($grant->unix_account, $cmd->payload['account']);
        $this->assertSame([$serial], $cmd->payload['serials']);
        $this->assertNotNull(SshCertificate::allTenants()->where('serial', $serial)->value('revoked_at'));
        $this->assertSame('kill_pending', $grant->fresh()->enforcement);

        // The agent stays silent: after the confirmation window the grant is flagged and an alert fires.
        $this->travel(3)->minutes();
        app(SshAccessService::class)->tick();
        $this->assertSame('unconfirmed', $grant->fresh()->enforcement);
        $this->assertTrue(Alert::where('resource_id', $this->dev->id)->where('severity', 'critical')->where('title', 'like', 'SSH revocation unconfirmed%')->exists());
        $this->assertTrue(SshAccessEvent::where('ssh_access_grant_id', $grant->id)->where('event', 'revocation_unconfirmed')->exists());

        // The agent confirms later: the grant shows removed, with what it killed.
        $this->agentResult($cmd, true, null, ['processes_killed' => 3]);
        $this->assertSame('revoked', $grant->fresh()->enforcement);
        $this->assertSame(3, SshAccessEvent::where('ssh_access_grant_id', $grant->id)->where('event', 'node_access_removed')->first()->meta['processes_killed']);
        // No certificate after the end.
        $this->as('staff')->postJson("/api/v1/ssh/access/{$grant->id}/certificate", ['otp' => Totp::code($secret)])->assertStatus(409);
    }

    public function test_expiry_revokes_on_the_node_and_an_extension_re_arms_it(): void
    {
        $grant = $this->activeGrant();
        $secret = $this->enableMfa('staff');
        $this->as('staff')->postJson("/api/v1/ssh/access/{$grant->id}/certificate", ['otp' => Totp::code($secret)])->assertCreated();

        $this->as('super')->postJson("/api/v1/ssh/access/{$grant->id}/extend", ['minutes' => 30])->assertOk();
        $grants = $this->commands('ssh.grant');
        $this->assertCount(2, $grants);
        $this->assertSame($grant->fresh()->expires_at->utc()->format('Y-m-d\TH:i:s\Z'), $grants->last()->payload['expires_at']);
        // The old window's certificate is on the revocation list now.
        $this->assertSame(0, SshCertificate::allTenants()->where('ssh_access_grant_id', $grant->id)->whereNull('revoked_at')->count());

        $this->travel(2)->hours();
        app(SshAccessService::class)->tick();
        $this->assertSame('expired', $grant->fresh()->status);
        $this->assertCount(1, $this->commands('ssh.revoke'));
        $this->assertSame('kill_pending', $grant->fresh()->enforcement);
    }

    public function test_switched_off_nothing_reaches_a_node(): void
    {
        config(['security.ssh_access.enforce' => false]);
        $key = $this->key('staff');
        $id = $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/access", $this->grantBody($key->id))->assertCreated()->json('data.id');
        $this->as('super')->postJson("/api/v1/ssh/access/{$id}/revoke", ['reason' => 'Task done'])->assertOk();
        $this->assertSame(0, AgentCommand::allTenants()->where('type', 'like', 'ssh.%')->count());
        $this->as('staff')->postJson("/api/v1/ssh/access/{$id}/certificate")->assertStatus(409);
        $this->as('super')->postJson("/api/v1/servers/{$this->dev->id}/ssh/enforcement")->assertStatus(409);
        $this->assertSame('not_enforced', $this->as('super')->getJson("/api/v1/ssh/access/{$id}")->json('data.enforcement'));
    }
}
