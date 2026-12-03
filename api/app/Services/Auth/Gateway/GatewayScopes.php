<?php

namespace App\Services\Auth\Gateway;

/**
 * Gateway scopes → panel abilities (WIRING.md §1), deny by default. Every rule is [ability, safe methods only,
 * route-name substring the rule is limited to (or null)]. A scope that is not listed grants nothing.
 *
 * `panel.apps.read` also grants `app.manage` for reads: every customer-panel route (`app.*`) sits behind
 * `perm:app.manage`, so `resources.view` / `logs.view` alone would open none of the read routes the catalogue maps to
 * that scope (GET /app/apps, /app/mail, /app/files, /app/vps, /app/projects/{id}/firewall).
 */
final class GatewayScopes
{
    public const ABILITIES = [
        'panel.apps.read' => [['resources.view', true, null], ['logs.view', true, null], ['app.manage', true, null]],
        'panel.apps.write' => [['app.manage', false, null]],
        'panel.backups.write' => [['app.manage', false, 'backup']],
        'panel.domains.write' => [['project_domains.manage', false, null], ['app.manage', false, 'domain']],
        'panel.vps.write' => [['app.manage', false, null], ['app.billing', false, null]],
        'panel.enterprise.read' => [['enterprise.deploy', true, null]],
        'panel.enterprise.deploy' => [['enterprise.deploy', false, null]],
    ];

    /** Partner API (`/partner/v1`): gateway scope → partner scope the route asks for. */
    public const PARTNER = [
        'panel.partner.read' => 'deployments:read',
        'panel.partner.write' => 'deployments:write',
        'panel.partner.operate' => 'deployments:operate',
        'panel.partner.lifecycle' => 'deployments:lifecycle',
    ];

    /**
     * @param  list<string>  $scopes
     * @return list<array{0: string, 1: bool, 2: ?string}>
     */
    public static function rules(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $s) {
            foreach (self::ABILITIES[$s] ?? [] as $rule) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /** @param list<string> $scopes */
    public static function partnerAllows(array $scopes, string $partnerScope): bool
    {
        foreach ($scopes as $s) {
            if ((self::PARTNER[$s] ?? null) === $partnerScope) {
                return true;
            }
        }

        return false;
    }
}
