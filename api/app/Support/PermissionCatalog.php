<?php

namespace App\Support;

use App\Models\Permission;
use Illuminate\Support\Str;

/**
 * The panel's permissions arranged as modules x actions for the Role Manager's matrix (docs/iam/PLAN.md).
 * Placement comes from config('iam.placement'); a permission added later without a placement still shows:
 * its module is the first part of its name and its action the last part (attention.view -> Attention / View).
 */
class PermissionCatalog
{
    /** Where one permission sits: [module, module label, action, cell label]. */
    public static function place(string $name, string $label): array
    {
        $modules = config('iam.modules');
        $actions = config('iam.actions');
        if ($p = config('iam.placement')[$name] ?? null) {
            [$module, $action, $cell] = $p;
        } else {
            $parts = explode('.', $name);
            $module = $parts[0];
            $action = count($parts) > 1 ? str_replace('.', '_', implode('.', array_slice($parts, 1))) : 'manage';
            $cell = $actions[$action] ?? Str::headline($action);
        }

        return [$module, $modules[$module] ?? Str::headline($module), $action, $cell];
    }

    /**
     * Every permission grouped into modules, in config order (unknown modules last, alphabetically).
     * Each module lists only the actions it supports; two permissions never share a cell.
     *
     * @return array{actions: array<int, array{key: string, label: string}>, modules: array<int, array<string, mixed>>, total: int}
     */
    public static function modules(): array
    {
        $order = array_flip(array_keys(config('iam.modules')));
        $standard = config('iam.actions');
        $out = [];
        $total = 0;
        foreach (Permission::orderBy('name')->get(['name', 'label', 'group']) as $p) {
            [$module, $moduleLabel, $action, $cell] = self::place($p->name, $p->label);
            $out[$module] ??= ['key' => $module, 'label' => $moduleLabel, 'permissions' => []];
            $taken = array_column($out[$module]['permissions'], 'action');
            if (in_array($action, $taken, true)) {
                $action = str_replace('.', '_', $p->name);
                $cell = Str::after($p->label, ': ') ?: $p->label;
            }
            $out[$module]['permissions'][] = [
                'name' => $p->name, 'label' => $p->label, 'group' => $p->group,
                'action' => $action, 'cell' => $cell, 'standard' => array_key_exists($action, $standard),
            ];
            $total++;
        }
        uasort($out, fn ($a, $b) => [($order[$a['key']] ?? PHP_INT_MAX), $a['label']] <=> [($order[$b['key']] ?? PHP_INT_MAX), $b['label']]);
        $actionOrder = array_flip(array_keys($standard));
        foreach ($out as &$m) {
            usort($m['permissions'], fn ($a, $b) => [($actionOrder[$a['action']] ?? PHP_INT_MAX), $a['cell']] <=> [($actionOrder[$b['action']] ?? PHP_INT_MAX), $b['cell']]);
        }

        return [
            'actions' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v], array_keys($standard), $standard),
            'modules' => array_values($out),
            'total' => $total,
        ];
    }

    /** "system" (protected built-in), "template" (built-in, copyable) or "custom". */
    public static function kind(string $role): string
    {
        if (in_array($role, config('iam.system_roles'), true)) {
            return 'system';
        }

        return array_key_exists($role, config('rbac.roles')) ? 'template' : 'custom';
    }
}
