<?php

namespace App\Services\Auth\Gateway;

use Illuminate\Http\Request;
use Laravel\Sanctum\Contracts\HasAbilities;

/**
 * Stands in for the Sanctum token of a caller that came through the API gateway, so `SetTenant` (organization_id) and
 * `Authorizer` (can()) work unchanged. Abilities are the gateway scopes mapped by GatewayScopes, never `*` or `read`;
 * Authorizer still requires the user's own role grant, so a user caller gets the intersection of the two.
 * Nothing is stored: forceFill/save/delete are no-ops.
 */
final class GatewayAccessToken implements HasAbilities
{
    public readonly string $id;

    public readonly string $name;

    public $expires_at = null;

    /**
     * @param  array<string, mixed>  $claims  the verified assertion
     */
    public function __construct(public readonly array $claims, public ?string $organization_id, private readonly Request $request)
    {
        $this->id = 'gw:'.($claims['cred'] !== '' ? $claims['cred'] : $claims['sub']);
        $this->name = 'gateway';
    }

    public function can($ability): bool
    {
        $safe = $this->request->isMethodSafe();
        $route = (string) $this->request->route()?->getName();
        foreach (GatewayScopes::rules($this->claims['scopes']) as [$granted, $safeOnly, $routePart]) {
            if ($granted === $ability && (! $safeOnly || $safe) && ($routePart === null || str_contains($route, $routePart))) {
                return true;
            }
        }

        return false;
    }

    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }

    public function getKey(): ?string
    {
        return null;
    }

    public function forceFill(array $attributes): static
    {
        return $this;
    }

    public function save(): bool
    {
        return true;
    }

    public function delete(): bool
    {
        return true;
    }
}
