<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Services\Launcher\WorkSuiteAppsFeed;
use Illuminate\Http\Request;

/** GET /api/v1/app/worksuite/apps: the signed-in customer's launcher apps (WorkSuite Account me/apps, server-side). */
class WorkSuiteAppsController extends Controller
{
    public function index(Request $request, WorkSuiteAppsFeed $feed)
    {
        $r = $feed->forUser($request->user());

        return response()->json(['apps' => $r['apps'], 'status' => $r['status']])->header('Cache-Control', 'private, no-store');
    }
}
