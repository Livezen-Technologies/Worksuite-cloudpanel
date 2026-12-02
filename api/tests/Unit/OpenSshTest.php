<?php

namespace Tests\Unit;

use App\Support\OpenSsh;
use App\Support\SshKeys;
use PHPUnit\Framework\TestCase;

/**
 * The SSH CA's certificates and KRLs (docs/ssh-access/PLAN.md §10) are checked by OpenSSH's own ssh-keygen when it is
 * installed: it parses the certificate (verifying the CA signature) and tests it against the KRL.
 */
class OpenSshTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/wsca-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    private function keygen(): ?string
    {
        foreach (['/usr/bin/ssh-keygen', '/usr/local/bin/ssh-keygen', '/opt/homebrew/bin/ssh-keygen'] as $p) {
            if (is_executable($p)) {
                return $p;
            }
        }

        return null;
    }

    private function cert(int $serial, array $critical = [], ?string $userKey = null): array
    {
        $ca = sodium_crypto_sign_keypair();
        $user = $userKey ?? SshKeys::generate('dana@example.test')['public'];
        $line = OpenSsh::signUserCertificate($user, sodium_crypto_sign_secretkey($ca), $serial, 'wsg:abc dana@example.test', ['ws-0a1b2c3d'],
            time() - 60, time() + 3600, $critical, ['permit-pty']);

        return [$line, $ca];
    }

    public function test_a_certificate_is_well_formed_and_carries_the_grant(): void
    {
        [$line, $ca] = $this->cert(42, ['source-address' => '10.0.0.0/8', 'force-command' => '/usr/local/sbin/ws-monitor']);
        $this->assertStringStartsWith('ssh-ed25519-cert-v01@openssh.com ', $line);
        $blob = base64_decode(explode(' ', $line)[1]);
        // The signature key is the CA's public key blob.
        $this->assertStringContainsString(OpenSsh::ed25519Blob(sodium_crypto_sign_publickey($ca)), $blob);

        if (! $kg = $this->keygen()) {
            $this->markTestSkipped('ssh-keygen is not installed');
        }
        file_put_contents($this->dir.'/id-cert.pub', $line."\n");
        exec(escapeshellarg($kg).' -L -f '.escapeshellarg($this->dir.'/id-cert.pub').' 2>&1', $out, $rc);
        $text = implode("\n", $out);
        $this->assertSame(0, $rc, $text);
        $this->assertStringContainsString('user certificate', $text);
        $this->assertStringContainsString('Serial: 42', $text);
        $this->assertStringContainsString('ws-0a1b2c3d', $text);
        $this->assertStringContainsString('source-address 10.0.0.0/8', $text);
        $this->assertStringContainsString('force-command /usr/local/sbin/ws-monitor', $text);
        $this->assertStringContainsString('permit-pty', $text);
        $this->assertStringNotContainsString('permit-port-forwarding', $text);
        $this->assertStringNotContainsString('permit-agent-forwarding', $text);
    }

    public function test_rsa_keys_are_certified_too(): void
    {
        if (! $kg = $this->keygen()) {
            $this->markTestSkipped('ssh-keygen is not installed');
        }
        exec(escapeshellarg($kg).' -q -t rsa -b 2048 -N "" -f '.escapeshellarg($this->dir.'/rsa').' 2>&1', $o, $rc);
        $this->assertSame(0, $rc);
        [$line] = $this->cert(7, [], trim(file_get_contents($this->dir.'/rsa.pub')));
        $this->assertStringStartsWith('ssh-rsa-cert-v01@openssh.com ', $line);
        file_put_contents($this->dir.'/rsa-cert.pub', $line."\n");
        exec(escapeshellarg($kg).' -L -f '.escapeshellarg($this->dir.'/rsa-cert.pub').' 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
    }

    public function test_the_krl_revokes_listed_serials_only(): void
    {
        [$revoked, $ca] = $this->cert(5);
        $caBlob = OpenSsh::ed25519Blob(sodium_crypto_sign_publickey($ca));
        $user = SshKeys::generate('x')['public'];
        $kept = OpenSsh::signUserCertificate($user, sodium_crypto_sign_secretkey($ca), 6, 'k', ['ws-1'], time() - 60, time() + 60, [], ['permit-pty']);
        $krl = OpenSsh::krl([$caBlob => [9, 5, 5]], 3, time());
        $this->assertStringStartsWith("SSHKRL\n\0", $krl);

        if (! $kg = $this->keygen()) {
            $this->markTestSkipped('ssh-keygen is not installed');
        }
        file_put_contents($this->dir.'/krl', $krl);
        file_put_contents($this->dir.'/revoked-cert.pub', $revoked."\n");
        file_put_contents($this->dir.'/kept-cert.pub', $kept."\n");
        exec(escapeshellarg($kg).' -Q -f '.escapeshellarg($this->dir.'/krl').' '.escapeshellarg($this->dir.'/revoked-cert.pub').' 2>&1', $out1, $rc1);
        exec(escapeshellarg($kg).' -Q -f '.escapeshellarg($this->dir.'/krl').' '.escapeshellarg($this->dir.'/kept-cert.pub').' 2>&1', $out2, $rc2);
        $this->assertNotSame(0, $rc1, implode("\n", $out1));
        $this->assertStringContainsString('REVOKED', implode("\n", $out1));
        $this->assertSame(0, $rc2, implode("\n", $out2));
        // An empty KRL still parses and revokes nothing.
        file_put_contents($this->dir.'/empty', OpenSsh::krl([$caBlob => []], 1, time()));
        exec(escapeshellarg($kg).' -Q -f '.escapeshellarg($this->dir.'/empty').' '.escapeshellarg($this->dir.'/revoked-cert.pub').' 2>&1', $out3, $rc3);
        $this->assertSame(0, $rc3, implode("\n", $out3));
    }
}
