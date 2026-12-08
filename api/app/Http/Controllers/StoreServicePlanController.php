<?php

namespace App\Http\Controllers;

use App\Services\Store\StoreEntitlements;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/service/plans — Cloud Admin's Store provisioning hook (commerce contract, same shape as SMTP's
 * ServicePlans). Authorization: Bearer CLOUDPANEL_STORE_API_TOKEN (at least 32 characters, constant-time compare;
 * unset or short = closed). 200 {ok, entitlement:{plan,status,period_end}}; 401 bad token; 422 unknown plan/action.
 */
class StoreServicePlanController extends Controller
{
    public function handle(Request $request, StoreEntitlements $store)
    {
        $expected = (string) config('store.api_token');
        $given = (string) $request->bearerToken();
        if (strlen($expected) < 32 || ! hash_equals($expected, $given)) {
            return response()->json(['ok' => false, 'error' => ['code' => 'unauthorized', 'message' => 'Invalid Store API token.']], 401);
        }
        $data = $request->validate([
            'action' => ['required', 'string', Rule::in(StoreEntitlements::ACTIONS)],
            'ref' => ['required', 'string', 'max:120', 'regex:/^wscloud:[A-Za-z0-9_-]+$/'],
            'account_ref' => ['required', 'string', 'max:40', 'regex:/^(wscloud:)?[0-9]+$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'account_name' => ['nullable', 'string', 'max:255'],
            'plan' => ['required', 'string', 'max:40', Rule::in(StoreEntitlements::planCodes())],
            'cycle' => ['nullable', 'string', Rule::in(['monthly', 'yearly'])],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        return response()->json($store->apply($data));
    }
}
