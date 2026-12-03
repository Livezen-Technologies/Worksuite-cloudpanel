<?php

namespace App\Support;

/**
 * OpenSSH wire formats the SSH CA needs, built with libsodium and no shelling out (docs/ssh-access/PLAN.md §5, §10):
 * user certificates (PROTOCOL.certkeys) signed by an ed25519 CA, and key revocation lists (PROTOCOL.krl) that revoke
 * certificates by serial.
 */
final class OpenSsh
{
    /** Public key type => certificate type. */
    public const CERT_TYPES = [
        'ssh-ed25519' => 'ssh-ed25519-cert-v01@openssh.com',
        'ssh-rsa' => 'ssh-rsa-cert-v01@openssh.com',
        'ecdsa-sha2-nistp256' => 'ecdsa-sha2-nistp256-cert-v01@openssh.com',
        'ecdsa-sha2-nistp384' => 'ecdsa-sha2-nistp384-cert-v01@openssh.com',
        'ecdsa-sha2-nistp521' => 'ecdsa-sha2-nistp521-cert-v01@openssh.com',
        'sk-ssh-ed25519@openssh.com' => 'sk-ssh-ed25519-cert-v01@openssh.com',
        'sk-ecdsa-sha2-nistp256@openssh.com' => 'sk-ecdsa-sha2-nistp256-cert-v01@openssh.com',
    ];

    public static function str(string $s): string
    {
        return pack('N', strlen($s)).$s;
    }

    public static function u32(int $n): string
    {
        return pack('N', $n);
    }

    public static function u64(int $n): string
    {
        return pack('J', $n);
    }

    /** "ssh-ed25519 AAAA… comment" → [type, blob]; null when it is not a well-formed key of a known type. */
    public static function parsePublicKey(string $line): ?array
    {
        $parts = preg_split('/\s+/', trim($line), 3);
        if (count($parts) < 2 || ! isset(self::CERT_TYPES[$parts[0]])) {
            return null;
        }
        $blob = base64_decode($parts[1], true);
        if ($blob === false || strlen($blob) < 8) {
            return null;
        }
        $len = unpack('N', substr($blob, 0, 4))[1];
        if (substr($blob, 4, $len) !== $parts[0]) {
            return null;
        }

        return [$parts[0], $blob];
    }

    /** The public key blob of an ed25519 key: string "ssh-ed25519", string pk. */
    public static function ed25519Blob(string $publicKey): string
    {
        return self::str('ssh-ed25519').self::str($publicKey);
    }

    public static function fingerprint(string $blob): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /** name => value pairs as an options/extensions string: sorted by name, each value wrapped (empty for flags). */
    private static function options(array $pairs): string
    {
        ksort($pairs, SORT_STRING);
        $out = '';
        foreach ($pairs as $name => $value) {
            $out .= self::str($name).self::str($value === '' ? '' : self::str($value));
        }

        return $out;
    }

    /**
     * Signs a user certificate.
     *
     * @param  string  $userKey  the user's OpenSSH public key line
     * @param  string  $caSecret  the CA's 64-byte ed25519 secret key (seed || public)
     * @param  array<int, string>  $principals
     * @param  array<string, string>  $critical  e.g. ['source-address' => '10.0.0.0/8', 'force-command' => '/usr/local/sbin/ws-monitor']
     * @param  array<int, string>  $extensions  e.g. ['permit-pty']
     * @return string the certificate line ("<type>-cert-v01@openssh.com AAAA… <keyId>")
     */
    public static function signUserCertificate(string $userKey, string $caSecret, int $serial, string $keyId, array $principals,
        int $validAfter, int $validBefore, array $critical = [], array $extensions = []): string
    {
        $parsed = self::parsePublicKey($userKey) ?? throw new \InvalidArgumentException('Not an OpenSSH public key of a supported type.');
        [$type, $blob] = $parsed;
        $certType = self::CERT_TYPES[$type];
        $keyFields = substr($blob, 4 + strlen($type)); // the key's own fields, after its type string
        $caPublic = sodium_crypto_sign_publickey_from_secretkey($caSecret);

        $body = self::str($certType).self::str(random_bytes(32)).$keyFields
            .self::u64($serial).self::u32(1) // SSH_CERT_TYPE_USER
            .self::str($keyId)
            .self::str(implode('', array_map([self::class, 'str'], $principals)))
            .self::u64($validAfter).self::u64($validBefore)
            .self::str(self::options($critical))
            .self::str(self::options(array_fill_keys($extensions, '')))
            .self::str('') // reserved
            .self::str(self::ed25519Blob($caPublic));
        $signature = self::str(self::str('ssh-ed25519').self::str(sodium_crypto_sign_detached($body, $caSecret)));

        return $certType.' '.base64_encode($body.$signature).' '.preg_replace('/\s+/', '_', $keyId);
    }

    /**
     * A KRL revoking certificates by serial for one or more CAs.
     *
     * @param  array<string, array<int, int>>  $serialsByCaBlob  CA public key blob => revoked serials
     */
    public static function krl(array $serialsByCaBlob, int $version, int $generatedAt, string $comment = 'WorkSuite CloudPanel SSH CA'): string
    {
        $out = "SSHKRL\n\0".self::u32(1).self::u64($version).self::u64($generatedAt).self::u64(0).self::str('').self::str($comment);
        foreach ($serialsByCaBlob as $caBlob => $serials) {
            $serials = array_values(array_unique(array_map('intval', $serials)));
            sort($serials);
            $section = self::str((string) $caBlob).self::str('');
            if ($serials) {
                $section .= chr(0x20).self::str(implode('', array_map([self::class, 'u64'], $serials))); // KRL_SECTION_CERT_SERIAL_LIST
            }
            $out .= chr(1).self::str($section); // KRL_SECTION_CERTIFICATES
        }

        return $out;
    }
}
