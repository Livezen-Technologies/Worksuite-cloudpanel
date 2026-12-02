<?php

namespace App\Support\WorkSuite;

use Laravel\Sanctum\Contracts\HasAbilities;

/**
 * Stands in for a Sanctum token when the caller came through OneAuth or API Manager, so the
 * existing tenant binding (organization_id), rate limiting (id) and ability checks (Authorizer)
 * apply unchanged. Never stored.
 */
class WorkSuiteAccessToken implements HasAbilities
{
    /** @param string[] $abilities */
    public function __construct(
        public readonly string $id,
        public readonly string $organization_id,
        public readonly array $abilities,
        public readonly string $source,
        public readonly bool $mfa = false,
    ) {}

    public function can($ability)
    {
        return in_array('*', $this->abilities, true) || in_array($ability, $this->abilities, true);
    }

    public function cant($ability)
    {
        return ! $this->can($ability);
    }

    /** Sign-out of a OneAuth session happens at OneAuth; nothing is stored here. */
    public function delete(): bool
    {
        return true;
    }

    /**
     * CloudPanel abilities from OAuth scopes: `cloudpanel` or `cloudpanel.*` = everything the role allows,
     * `cloudpanel.read` = read-only, `cloudpanel.<permission>` (e.g. cloudpanel.servers.manage) = that permission.
     *
     * @param  string[]  $scopes
     * @return string[]
     */
    public static function abilitiesFromScopes(array $scopes): array
    {
        $abilities = [];
        foreach ($scopes as $scope) {
            if ($scope === 'cloudpanel' || $scope === 'cloudpanel.*') {
                return ['*'];
            }
            if (str_starts_with($scope, 'cloudpanel.')) {
                $abilities[] = substr($scope, strlen('cloudpanel.'));
            }
        }

        return array_values(array_unique($abilities));
    }
}
