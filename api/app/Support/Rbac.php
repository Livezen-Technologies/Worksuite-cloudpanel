<?php

namespace App\Support;

use App\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Resolves role -> permission grants from the seeded roles tables, and a person's effective grants once their
 * Allow / Deny overrides are applied (docs/iam/PLAN.md §9). Both are memoised per request (the class is bound
 * `scoped`) and flush() drops them after any role or override write, so no stale decision outlives a change.
 */
class Rbac
{
    private ?array $matrix = null;

    /** @var array<string, array<string, array>> "org|user" => permission => override row */
    private array $overrides = [];

    private ?array $ceiling = null;

    private ?array $scopes = null;

    public function matrix(): array
    {
        if ($this->matrix === null) {
            $this->matrix = [];
            foreach (Role::with('permissions')->get() as $role) {
                foreach ($role->permissions as $permission) {
                    $this->matrix[$role->name][$permission->name] = [
                        'constraint' => $permission->pivot->constraint,
                        'requires_approval' => (bool) $permission->pivot->requires_approval,
                    ];
                }
            }
        }

        return $this->matrix;
    }

    public function grant(?string $role, string $permission): ?array
    {
        return $role ? ($this->matrix()[$role][$permission] ?? null) : null;
    }

    public function permissionsFor(?string $role): array
    {
        return $role ? array_keys($this->matrix()[$role] ?? []) : [];
    }

    /**
     * How far a constraint reaches: all = own_org > assigned > read. "all" and "own_org" rank the same because
     * reaching other organisations comes from the role's scope (platform), which is checked separately.
     */
    public const REACH = ['all' => 2, 'own_org' => 2, 'assigned' => 1, 'read' => 0];

    /**
     * Grants (name => [constraint, requires_approval]) that $role does not cover: a permission the role lacks,
     * a wider reach than the role has, or no approval where the role itself needs one. Empty = no escalation.
     *
     * @param  array<string, array{constraint?: string|null, requires_approval?: bool}>  $grants
     * @return array<int, string>
     */
    public function uncovered(?string $role, array $grants): array
    {
        return self::notCovered($role ? ($this->matrix()[$role] ?? []) : [], $grants);
    }

    /** Whether $actor's role holds at least everything $target's role grants (same reach, no approval skipped). */
    public function roleCovers(?string $actor, ?string $target): bool
    {
        if ($target === null || $actor === $target) {
            return true;
        }

        return $this->uncovered($actor, $this->matrix()[$target] ?? []) === [];
    }

    public function flush(): void
    {
        $this->matrix = null;
        $this->overrides = [];
        $this->ceiling = null;
        $this->scopes = null;
    }

    /** The active (unexpired) overrides of one person in one organisation: permission => row. */
    public function overrides(?string $organizationId, ?string $userId): array
    {
        if (! $organizationId || ! $userId) {
            return [];
        }

        return $this->overrides[$organizationId.'|'.$userId] ??= DB::table('user_permission_overrides')
            ->where('organization_id', $organizationId)->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()->keyBy('permission')->map(fn ($r) => (array) $r)->all();
    }

    /** The role's scope (platform, customer or both); null for an unknown role. */
    public function scopeOf(?string $role): ?string
    {
        $this->scopes ??= Role::pluck('scope', 'name')->all();

        return $role ? ($this->scopes[$role] ?? null) : null;
    }

    /**
     * Customer entitlement boundary: everything a customer role (config rbac.customer_roles) can hold. A person whose
     * role is not a staff (platform) role can never be given more than this by an override.
     */
    public function customerCeiling(): array
    {
        if ($this->ceiling === null) {
            $this->ceiling = [];
            foreach (config('rbac.customer_roles') as $r) {
                $this->ceiling += array_fill_keys(array_keys($this->matrix()[$r] ?? []), true);
            }
        }

        return $this->ceiling;
    }

    /** Permissions only a role can give (never an Allow override): config iam.role_only. */
    public static function roleOnly(string $permission): bool
    {
        return in_array($permission, config('iam.role_only', []), true);
    }

    /**
     * One permission for one person, in the spec's order (§12):
     *   1. platform restriction — no active membership, a service account, or a role-only permission an override tries to add;
     *   2. organisation / app entitlement — an Allow beyond the customer ceiling for a non-staff role;
     *   3. explicit Deny;
     *   4. the person's own Allow;
     *   5. the role.
     * Returns the grant (or null), where it came from and a sentence saying why.
     *
     * @return array{grant: array{constraint: string, requires_approval: bool}|null, source: string, reason: string, role_grant: array|null, override: array|null}
     */
    public function evaluate(?string $organizationId, ?string $userId, ?string $role, string $permission): array
    {
        $roleGrant = $this->grant($role, $permission);
        $override = $this->overrides($organizationId, $userId)[$permission] ?? null;
        $out = fn ($grant, $source, $reason) => ['grant' => $grant, 'source' => $source, 'reason' => $reason, 'role_grant' => $roleGrant, 'override' => $override];

        if ($role === null) {
            return $out(null, 'no_membership', 'Not an active member of this organisation.');
        }
        $service = in_array($role, config('iam.service_roles'), true);
        if ($override && $service) {
            // Service accounts take their role only; an override row (which the API refuses) is ignored.
            $override = null;
        }
        $allow = $override && $override['effect'] === 'allow';
        if ($allow && self::roleOnly($permission) && ! $roleGrant) {
            return $out(null, 'restricted', 'Platform restriction: only a role can give this permission, not a personal override.');
        }
        if ($allow && $this->scopeOf($role) !== 'platform' && ! isset($this->customerCeiling()[$permission]) && ! $roleGrant) {
            return $out(null, 'outside_entitlement', 'Outside this organisation’s entitlement: customer accounts can’t hold this permission.');
        }
        if ($override && $override['effect'] === 'deny') {
            return $out(null, 'deny', 'Explicitly denied for this person'.($override['reason'] ? ': '.$override['reason'] : '.'));
        }
        if ($allow && ! self::roleOnly($permission) && ($this->scopeOf($role) === 'platform' || isset($this->customerCeiling()[$permission]))) {
            return $out(['constraint' => $override['constraint'] ?: 'all', 'requires_approval' => (bool) $override['requires_approval']],
                'allow', 'Allowed for this person'.($override['reason'] ? ': '.$override['reason'] : '.'));
        }
        if ($roleGrant) {
            return $out($roleGrant, 'role', 'Granted by the role.');
        }

        return $out(null, 'not_granted', 'Neither the role nor an override grants it.');
    }

    public function effectiveGrant(?string $organizationId, ?string $userId, ?string $role, string $permission): ?array
    {
        return $this->evaluate($organizationId, $userId, $role, $permission)['grant'];
    }

    /** Every permission the person effectively holds: name => grant. */
    public function effective(?string $organizationId, ?string $userId, ?string $role): array
    {
        $names = array_unique(array_merge(array_keys($this->matrix()[$role] ?? []), array_keys($this->overrides($organizationId, $userId))));
        $out = [];
        foreach ($names as $name) {
            if ($g = $this->effectiveGrant($organizationId, $userId, $role, $name)) {
                $out[$name] = $g;
            }
        }
        ksort($out);

        return $out;
    }

    /** Grants in $grants that $mine (name => grant) does not cover: missing, wider reach, or approval skipped. */
    public static function notCovered(array $mine, array $grants): array
    {
        $over = [];
        foreach ($grants as $name => $g) {
            $have = $mine[$name] ?? null;
            $want = self::REACH[$g['constraint'] ?? 'all'] ?? 2;
            if (! $have
                || $want > (self::REACH[$have['constraint']] ?? 2)
                || ($have['requires_approval'] && ! ($g['requires_approval'] ?? false))) {
                $over[] = $name;
            }
        }

        return $over;
    }

    /** Parse a config grant like "all+approval". */
    public static function parse(string $grant): array
    {
        [$constraint, $flag] = array_pad(explode('+', $grant, 2), 2, null);

        return ['constraint' => $constraint, 'requires_approval' => $flag === 'approval'];
    }
}
