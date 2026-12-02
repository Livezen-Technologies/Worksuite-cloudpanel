<?php

namespace App\Support;

use App\Models\Server;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * External SSH commands for one server, Linux user and key (spec §7). Built from the server's address, the SSH gateway
 * settings and the key's name only: never a password, never key material. A server reachable only on a private or
 * mesh address is reached through the gateway with `ssh -J`.
 */
final class SshCommands
{
    private const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fd00::/8'];

    /** @return list<array{id: string, label: string, command: string, note?: string}> */
    public static function for(Server $server, string $linuxUser, ?string $keyName = null): array
    {
        $host = (string) ($server->ip ?: $server->hostname ?: $server->mesh_ip ?: '');
        if ($host === '') {
            return [];
        }
        $file = self::keyFile($keyName);
        $private = filter_var($host, FILTER_VALIDATE_IP) && IpUtils::checkIp($host, self::PRIVATE);
        $gw = config('security.ssh_gateway');
        $jump = "{$gw['host']}:{$gw['port']}";
        $target = "{$linuxUser}@{$host}";
        $via = $private ? " -J {$jump}" : '';

        $out = [
            ['id' => 'unix', 'label' => 'macOS / Linux', 'command' => "ssh -i ~/.ssh/{$file}{$via} {$target}"],
            ['id' => 'windows', 'label' => 'Windows (PowerShell, OpenSSH)', 'command' => "ssh -i \$env:USERPROFILE\\.ssh\\{$file}{$via} {$target}"],
            ['id' => 'key', 'label' => 'Your key only (no other keys offered)', 'command' => "ssh -o IdentitiesOnly=yes -i ~/.ssh/{$file}{$via} {$target}"],
            ['id' => 'sftp', 'label' => 'SFTP', 'command' => "sftp -i ~/.ssh/{$file}{$via} {$target}"],
            ['id' => 'gateway', 'label' => 'Through the WorkSuite SSH gateway', 'command' => "ssh -i ~/.ssh/{$file} -J {$jump} {$target}",
                'note' => 'Arrives with the SSH gateway (next phase): today the gateway opens container shells only.'],
        ];

        return $out;
    }

    /** A file name for the key, from its label, without anything a shell would interpret. */
    public static function keyFile(?string $keyName): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $keyName) ?? '';
        $name = trim($name, '._-');

        return $name !== '' ? $name : 'id_ed25519';
    }
}
