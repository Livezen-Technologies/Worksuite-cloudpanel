<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WSCP-A1: the organisations platform staff work in -- any organisation with a member who holds a staff
 * (platform-scope) role. Only staff can give a staff role (UserController::guardAssignable, CustomerController,
 * RoleController), so a customer can never make their own organisation one of these.
 *
 * Only a server that one of these organisations owns can take other organisations' workloads (the shared pool,
 * Server::scopeSharedPool). A customer's server only ever runs that customer's own apps, builds, VPSs and
 * Enterprise deployments, whatever its shared_pool column says.
 */
final class PlatformOrganizations
{
    /** The platform organisations' ids, as a subquery for whereIn(). */
    public static function ids(): Builder
    {
        return DB::table('memberships')->select('memberships.organization_id')
            ->whereIn('memberships.role', DB::table('roles')->select('roles.name')->where('roles.scope', 'platform'));
    }

    public static function contains(?string $organizationId): bool
    {
        return $organizationId !== null && self::ids()->where('memberships.organization_id', $organizationId)->exists();
    }
}
