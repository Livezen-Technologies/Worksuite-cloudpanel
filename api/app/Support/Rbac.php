<?php

namespace App\Support;

use App\Models\Role;

/** Resolves role -> permission grants from the seeded roles tables (memoised per request). */
class Rbac
{
    private ?array $matrix = null;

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
        $mine = $role ? ($this->matrix()[$role] ?? []) : [];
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
    }

    /** Parse a config grant like "all+approval". */
    public static function parse(string $grant): array
    {
        [$constraint, $flag] = array_pad(explode('+', $grant, 2), 2, null);

        return ['constraint' => $constraint, 'requires_approval' => $flag === 'approval'];
    }
}
