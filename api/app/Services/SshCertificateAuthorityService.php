<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\SshAccessGrant;
use App\Models\SshCertificate;
use App\Models\SshCertificateAuthority;
use App\Models\User;
use App\Models\UserSshKey;
use App\Support\OpenSsh;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * The panel's OpenSSH user CA (docs/ssh-access/PLAN.md §5, §10). One CA per install, ed25519. Its private key is
 * encrypted with its own key-encryption key (security.ssh_access.ca_kek = SSH_CA_KEK), never with APP_KEY, and is only
 * decrypted in memory to sign. No KEK, an undecryptable key or a missing CA refuses: no certificate is issued.
 *
 * Certificates: principal = the grant's Unix account only, valid from 60 s ago until the grant's expiry, extensions
 * permit-pty only (no port, agent or X11 forwarding, no user rc), source-address from the policy's CIDRs, and the
 * monitoring wrapper as force-command for restricted monitoring. Serials are monotonic per CA.
 */
class SshCertificateAuthorityService
{
    private function kek(): Encrypter
    {
        $raw = (string) config('security.ssh_access.ca_kek');
        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new ApiException('ssh_ca_unavailable', 'The SSH certificate authority is not configured (SSH_CA_KEK), so no certificate can be issued.', 409);
        }

        return new Encrypter($key, 'aes-256-gcm');
    }

    public function configured(): bool
    {
        try {
            $this->kek();

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    /** The current CA, created on first use. */
    public function current(): SshCertificateAuthority
    {
        $kek = $this->kek();

        return SshCertificateAuthority::where('status', 'current')->orderBy('created_at')->first()
            ?? DB::transaction(function () use ($kek) {
                $kp = sodium_crypto_sign_keypair();
                $public = sodium_crypto_sign_publickey($kp);
                $secret = sodium_crypto_sign_secretkey($kp);
                $blob = OpenSsh::ed25519Blob($public);
                $ca = SshCertificateAuthority::create([
                    'status' => 'current', 'public_key' => 'ssh-ed25519 '.base64_encode($blob).' worksuite-cloudpanel-user-ca',
                    'private_key_encrypted' => $kek->encryptString(base64_encode($secret)), 'fingerprint' => OpenSsh::fingerprint($blob), 'next_serial' => 1,
                ]);
                sodium_memzero($secret);
                sodium_memzero($kp);
                app(AuditLogger::class)->log('ssh.ca_created', 'ssh_ca', $ca->id, ['fingerprint' => $ca->fingerprint]);

                return $ca;
            });
    }

    /** Public keys nodes must trust: the current CA and, during a rotation, the next one. */
    public function trusted(): array
    {
        $this->current();

        return SshCertificateAuthority::whereIn('status', ['current', 'next'])->orderBy('created_at')->pluck('public_key')->all();
    }

    /**
     * Issues a certificate for the grant's Unix account and the grant's registered key. Earlier certificates of the
     * same grant are revoked first, so one grant has one live certificate.
     */
    public function issue(SshAccessGrant $grant, UserSshKey $key, User $by): SshCertificate
    {
        $kek = $this->kek();
        if (! $grant->unix_account || ! $grant->expires_at || $grant->expires_at->lte(now())) {
            throw ApiException::conflict('This access has no account or no time left, so no certificate can be issued.');
        }
        $snap = $grant->policy_snapshot ?? [];
        $critical = [];
        if ($cidrs = array_values(array_filter($snap['allowed_cidrs'] ?? []))) {
            $critical['source-address'] = implode(',', $cidrs);
        }
        if ($grant->access_level === 'monitoring') {
            $critical['force-command'] = (string) config('security.ssh_access.monitoring_command');
        }

        return DB::transaction(function () use ($grant, $key, $by, $kek, $critical) {
            $this->revokeForGrant($grant, 'superseded');
            $ca = SshCertificateAuthority::whereKey($this->current()->id)->lockForUpdate()->first();
            $serial = (int) $ca->next_serial;
            $ca->update(['next_serial' => $serial + 1]);
            $secret = base64_decode($kek->decryptString($ca->private_key_encrypted), true);
            if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new ApiException('ssh_ca_unavailable', 'The SSH certificate authority key could not be read, so no certificate was issued.', 409);
            }
            $after = now()->subSeconds(60);
            $keyId = 'wsg:'.$grant->id.' '.$grant->user?->email;
            try {
                $line = OpenSsh::signUserCertificate($key->public_key, $secret, $serial, $keyId, [$grant->unix_account],
                    $after->getTimestamp(), $grant->expires_at->getTimestamp(), $critical, ['permit-pty']);
            } finally {
                sodium_memzero($secret);
            }

            return SshCertificate::create([
                'organization_id' => $grant->organization_id, 'ssh_access_grant_id' => $grant->id, 'ca_id' => $ca->id, 'serial' => $serial,
                'key_id' => $keyId, 'principal' => $grant->unix_account, 'user_ssh_key_id' => $key->id, 'key_fingerprint' => $key->fingerprint,
                'valid_after' => $after, 'valid_before' => $grant->expires_at, 'certificate' => $line, 'issued_by' => $by->id,
            ]);
        });
    }

    /** Revokes every live certificate of the grant; returns the serials now revoked. */
    public function revokeForGrant(SshAccessGrant $grant, string $reason): array
    {
        $live = SshCertificate::allTenants()->where('ssh_access_grant_id', $grant->id)->whereNull('revoked_at')->get(['id', 'serial']);
        if ($live->isNotEmpty()) {
            SshCertificate::allTenants()->whereIn('id', $live->pluck('id'))->update(['revoked_at' => now(), 'revoke_reason' => $reason]);
        }

        return $live->pluck('serial')->map(fn ($s) => (int) $s)->all();
    }

    /**
     * The key revocation list every node installs as RevokedKeys: every revoked certificate still inside its validity
     * (an expired one is refused by sshd anyway), per CA. Never empty of CAs, so the file always parses.
     */
    public function krl(): string
    {
        $out = [];
        foreach (SshCertificateAuthority::where('status', '!=', 'retired')->orderBy('created_at')->get() as $ca) {
            $blob = base64_decode(explode(' ', $ca->public_key)[1]);
            $out[$blob] = SshCertificate::allTenants()->where('ca_id', $ca->id)->whereNotNull('revoked_at')
                ->where('valid_before', '>', now())->pluck('serial')->map(fn ($s) => (int) $s)->all();
        }

        return OpenSsh::krl($out, now()->getTimestamp(), now()->getTimestamp());
    }
}
