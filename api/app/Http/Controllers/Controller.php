<?php

namespace App\Http\Controllers;

use App\Models\Job;
use App\Services\Authorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function data(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** 202 for long-running mutations: { data: { job_id, ... } }. */
    protected function accepted(Job $job, array $extra = []): JsonResponse
    {
        return response()->json(['data' => array_merge(['job_id' => $job->id, 'status' => $job->status], $extra)], 202);
    }

    /**
     * Staff hold a platform-scope role and administer every tenant, so their list
     * views must not be limited to their own organisation.
     */
    protected function seesAllTenants(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        // Security finding 7 (docs/iam/PLAN.md §7): the role in the organisation the request acts in (the person's
        // active membership of their current organisation), not whichever membership row the database returns first.
        $role = $user->roleName();

        return $role !== null
            && \Illuminate\Support\Facades\DB::table('roles')->where('name', $role)->value('scope') === 'platform';
    }

    protected function authorizeFor(Request $request, string $permission, $resource = null): void
    {
        app(Authorizer::class)->authorize($request->user(), $permission, $resource, ! $request->isMethodSafe());
    }
}
