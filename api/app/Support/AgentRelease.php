<?php

namespace App\Support;

/**
 * DEVOPS 1c: checks a signed agent release (release.json from agent/cmd/release-sign) before agent:publish copies it.
 * The agent verifies the same ed25519 signature over the binary bytes before it replaces itself (internal/update).
 */
final class AgentRelease
{
    /**
     * @param  array<string,mixed>  $manifest  release.json
     * @param  list<string>  $binaries  paths of dockermgr-agent-linux-<arch>
     * @return list<string> what is wrong; empty when the release may be published
     */
    public static function problems(array $manifest, array $binaries, string $publicKey = ''): array
    {
        $out = [];
        if (! preg_match('/^\d+\.\d+\.\d+$/', (string) ($manifest['version'] ?? ''))) {
            $out[] = 'release.json has no x.y.z version.';
        }
        $pub = $publicKey !== '' ? base64_decode(trim($publicKey), true) : false;
        if ($publicKey !== '' && ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)) {
            $out[] = 'AGENT_UPDATE_PUBLIC_KEY is not a base64 ed25519 public key.';
            $pub = false;
        }
        $seen = [];
        foreach ($binaries as $path) {
            if (! preg_match('/dockermgr-agent-linux-(amd64|arm64)$/', $path, $m)) {
                continue;
            }
            $arch = $m[1];
            $seen[] = $arch;
            $sig = (string) ($manifest['signature'][$arch] ?? '');
            $sha = (string) ($manifest['sha256'][$arch] ?? '');
            if ($sig === '') {
                $out[] = "release.json has no signature for {$arch}.";

                continue;
            }
            if (! hash_equals($sha, (string) hash_file('sha256', $path))) {
                $out[] = "{$arch}: the binary's sha256 differs from release.json (rebuilt after signing?).";
            }
            if ($pub !== false) {
                $raw = base64_decode($sig, true);
                if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($raw, (string) file_get_contents($path), $pub)) {
                    $out[] = "{$arch}: the signature does not verify with AGENT_UPDATE_PUBLIC_KEY.";
                }
            }
        }
        foreach (array_keys((array) ($manifest['signature'] ?? [])) as $arch) {
            if (! in_array($arch, $seen, true)) {
                $out[] = "release.json signs {$arch} but there is no dockermgr-agent-linux-{$arch} beside it.";
            }
        }

        return $out;
    }
}
