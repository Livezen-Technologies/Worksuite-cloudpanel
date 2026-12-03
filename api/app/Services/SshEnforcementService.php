<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AgentCommand;
use App\Models\Alert;
use App\Models\Server;
use App\Models\SshAccessGrant;
use App\Models\User;
use App\Support\Tenant;

/**
 * SSH Access Management phase 2, slice 1 (docs/ssh-access/PLAN.md §4, §10): what a grant does on the node.
 *
 * Off unless security.ssh_access.enforce (SSH_ACCESS_ENFORCE) is on; then, for grants with external SSH or SFTP:
 *   - a node must have confirmed `ssh.configure` (trusted CA keys, KRL, principals, the ws-access sshd drop-in) before
 *     such a grant can be created or approved on it (fail closed: "SSH access not enforceable");
 *   - activation sends `ssh.grant` (one Unix account per grant, `ws-<8 hex>`, with the expiry the agent arms as a
 *     local dead-man timer); an extension re-sends it with the new expiry;
 *   - expiry or revocation revokes the grant's certificates (KRL) and sends `ssh.revoke` (kill the account's processes,
 *     lock and remove it). Unconfirmed after security.ssh_access.revoke_confirm_seconds → "revocation unconfirmed",
 *     a critical alert and an event, until the agent confirms.
 * Super-administrator (open-ended) access stays a record in this slice: no certificate is issued for it (D16).
 */
class SshEnforcementService
{
    /** Methods that need an account on the node in this phase; the host web terminal is phase 3. */
    public const NODE_METHODS = ['ssh', 'sftp'];

    public function __construct(private CommandBus $bus, private SshCertificateAuthorityService $ca, private AuditLogger $audit, private Tenant $tenant) {}

    public static function enabled(): bool
    {
        return (bool) config('security.ssh_access.enforce');
    }

    public static function needsNode(SshAccessGrant $g): bool
    {
        return ! $g->open_ended && array_intersect((array) $g->connection_methods, self::NODE_METHODS) !== [];
    }

    /** The grant's own Unix account: one account per grant, so "kill the grant's sessions" is "kill this account". */
    public static function account(SshAccessGrant $g): string
    {
        return 'ws-'.substr(str_replace('-', '', (string) $g->id), 0, 8);
    }

    /** Fail closed: a grant that needs a node account can't be created or approved on a node that isn't ready. */
    public function assertEnforceable(Server $server, array $methods): void
    {
        if (! self::enabled() || array_intersect($methods, self::NODE_METHODS) === []) {
            return;
        }
        if (! $this->ca->configured()) {
            throw new ApiException('ssh_ca_unavailable', 'The SSH certificate authority is not configured (SSH_CA_KEK), so external SSH and SFTP access are refused.', 409);
        }
        if ($server->ssh_enforcement !== 'ready') {
            throw new ApiException('ssh_not_enforceable', "SSH access is not enforceable on {$server->name}: the agent has not confirmed the SSH configuration"
                .($server->ssh_enforcement ? " ({$server->ssh_enforcement})" : '').'. Enable it on the server\'s SSH tab first.', 409);
        }
    }

    /** Pushes the CA trust, the KRL and the sshd drop-in to a node (POST /servers/{id}/ssh/enforcement). */
    public function configure(Server $server, User $actor): Server
    {
        if (! self::enabled()) {
            throw ApiException::conflict('SSH enforcement is switched off on this panel (SSH_ACCESS_ENFORCE).');
        }
        $payload = [
            'ca_public_keys' => $this->ca->trusted(),
            'krl' => base64_encode($this->ca->krl()),
            'group' => 'ws-access',
            'monitoring_command' => (string) config('security.ssh_access.monitoring_command'),
            'confirm_within_seconds' => 120,
        ];
        $command = $this->bus->dispatch($server, 'ssh.configure', $payload);
        $server->forceFill(['ssh_enforcement' => 'pending', 'ssh_enforcement_at' => now(), 'ssh_enforcement_message' => null])->save();
        $this->audit->log('ssh.node_configure', 'servers', $server->id, ['command_id' => $command->id, 'ca_keys' => count($payload['ca_public_keys'])], $server->organization_id, $actor->id, $actor->email);

        return $server->fresh();
    }

    /** Called by SshAccessService::record() inside the transition's transaction. */
    public function onEvent(SshAccessGrant $g, string $event): void
    {
        if (! self::enabled() || ! self::needsNode($g)) {
            return;
        }
        match ($event) {
            'activated', 'extended' => $this->sendGrant($g, $event === 'extended'),
            'expired', 'revoked' => $g->activated_at ? $this->sendRevoke($g, $event) : null,
            default => null,
        };
    }

    private function sendGrant(SshAccessGrant $g, bool $extended): void
    {
        $server = Server::allTenants()->find($g->server_id);
        if (! $server || ! $g->expires_at) {
            return;
        }
        if ($extended) {
            $this->ca->revokeForGrant($g, 'extended'); // the old window's certificate goes on the KRL; download a new one
        }
        $account = $g->unix_account ?: self::account($g);
        $snap = $g->policy_snapshot ?? [];
        $this->bus->dispatch($server, 'ssh.grant', [
            'grant_id' => $g->id, 'account' => $account, 'principal' => $account, 'group' => 'ws-access',
            'access_level' => $g->access_level,
            'sudo' => match ($g->access_level) { 'admin' => 'all', 'custom' => 'policy', default => 'none' },
            'sftp_only' => ! in_array('ssh', (array) $g->connection_methods, true),
            'force_command' => $g->access_level === 'monitoring' ? (string) config('security.ssh_access.monitoring_command') : null,
            'expires_at' => $g->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'source_cidrs' => array_values($snap['allowed_cidrs'] ?? []),
            'krl' => base64_encode($this->ca->krl()),
            // Spec v2: emergency root is a per-grant account with full sudo, never a root login. A custom policy needs
            // an explicit command list, which policies do not carry yet: the agent refuses an empty one (fail closed).
            'emergency' => (bool) $g->emergency, 'sudo_commands' => [],
            'audit' => $this->auditFields($g),
        ]);
        $g->forceFill(['unix_account' => $account, 'enforcement' => 'pending', 'enforcement_at' => now(), 'enforcement_message' => null])->save();
    }

    private function sendRevoke(SshAccessGrant $g, string $why): void
    {
        $serials = $this->ca->revokeForGrant($g, $why);
        $server = Server::allTenants()->find($g->server_id);
        if (! $server || ! $g->unix_account) {
            return; // never reached the node: nothing to remove
        }
        $this->bus->dispatch($server, 'ssh.revoke', [
            'grant_id' => $g->id, 'account' => $g->unix_account, 'serials' => $serials, 'reason' => $why,
            'krl' => base64_encode($this->ca->krl()),
            'audit' => $this->auditFields($g),
        ]);
        $g->forceFill(['enforcement' => 'kill_pending', 'enforcement_at' => now(), 'enforcement_message' => null])->save();
    }

    /**
     * Who and what, for the node's date-named log (spec v2 §Audit logs). Identifiers, the profile and the ticket
     * reference only: never the purpose text, a key or a certificate.
     */
    private function auditFields(SshAccessGrant $g): array
    {
        $profile = SshAccessService::profileOf($g->access_level, (bool) $g->emergency);

        return array_filter([
            'target_user_id' => $g->user_id, 'actor_id' => $g->requested_by, 'approver_id' => $g->decided_by, 'revoked_by' => $g->revoked_by,
            'requested_profile' => $profile, 'approved_profile' => $profile, 'ticket_ref' => $g->ticket_ref ? mb_substr((string) $g->ticket_ref, 0, 120) : null,
            'key_fingerprint' => $g->key?->fingerprint, 'starts_at' => $g->activated_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** CommandBus side effect for ssh.* results (success or failure). */
    public function result(AgentCommand $c): void
    {
        $ok = $c->status === 'succeeded';
        $p = (array) $c->payload;
        if ($c->type === 'ssh.configure') {
            $server = Server::allTenants()->find($c->server_id);
            $server?->forceFill(['ssh_enforcement' => $ok ? 'ready' : 'failed', 'ssh_enforcement_at' => now(), 'ssh_enforcement_message' => $ok ? null : ($c->message ?: 'The agent did not confirm the SSH configuration.')])->save();
            $this->audit->log($ok ? 'ssh.node_ready' : 'ssh.node_failed', 'servers', $c->server_id, ['command_id' => $c->id, 'message' => $ok ? null : $c->message], $c->organization_id);

            return;
        }
        $g = SshAccessGrant::allTenants()->find($p['grant_id'] ?? null);
        if (! $g) {
            return;
        }
        $this->tenant->as($g->organization_id, function () use ($c, $g, $ok) {
            $ssh = app(SshAccessService::class);
            if ($c->type === 'ssh.grant') {
                if ($g->enforcement !== 'pending') {
                    return; // revoked meanwhile: the revoke decides
                }
                $g->forceFill(['enforcement' => $ok ? 'enforced' : 'failed', 'enforcement_at' => now(), 'enforcement_message' => $ok ? null : $c->message])->save();
                $ssh->record($g, $ok ? 'node_account_created' : 'node_account_failed', $g->status, $g->status, $ok ? null : $c->message, ['account' => $g->unix_account], null);
            } elseif ($c->type === 'ssh.revoke') {
                $g->forceFill(['enforcement' => $ok ? 'revoked' : 'unconfirmed', 'enforcement_at' => now(), 'enforcement_message' => $ok ? null : $c->message])->save();
                $out = is_array($c->output) ? $c->output : [];
                $ssh->record($g, $ok ? 'node_access_removed' : 'revocation_unconfirmed', $g->status, $g->status, $ok ? null : $c->message,
                    ['account' => $g->unix_account, 'processes_killed' => $out['processes_killed'] ?? null], null);
                if (! $ok) {
                    $this->alert($g, $c->message ?: 'The agent reported a failure.');
                }
            }
        });
    }

    /** Every minute (from ssh:expire): revocations the agent has not confirmed in time. */
    public function checkUnconfirmed(): int
    {
        $limit = now()->subSeconds(max(30, (int) config('security.ssh_access.revoke_confirm_seconds', 120)));
        $n = 0;
        foreach (SshAccessGrant::allTenants()->where('enforcement', 'kill_pending')->where('enforcement_at', '<=', $limit)->get() as $g) {
            $this->tenant->as($g->organization_id, function () use ($g, &$n) {
                $g->forceFill(['enforcement' => 'unconfirmed', 'enforcement_message' => 'The agent has not confirmed the revocation.'])->save();
                app(SshAccessService::class)->record($g, 'revocation_unconfirmed', $g->status, $g->status, 'The agent has not confirmed the revocation in time.', ['account' => $g->unix_account], null);
                $this->alert($g, 'The agent has not confirmed the revocation in time.');
                $n++;
            });
        }

        return $n;
    }

    private function alert(SshAccessGrant $g, string $why): void
    {
        $server = Server::allTenants()->find($g->server_id);
        Alert::create([
            'organization_id' => $g->organization_id, 'resource_type' => 'server', 'resource_id' => $g->server_id, 'severity' => 'critical', 'status' => 'open',
            'title' => 'SSH revocation unconfirmed on '.($server?->name ?? 'a server'),
            'message' => "Account {$g->unix_account} (SSH access {$g->id}) may still be able to sign in: {$why} The certificate is on the revocation list; check the node and its agent.",
        ]);
    }
}
