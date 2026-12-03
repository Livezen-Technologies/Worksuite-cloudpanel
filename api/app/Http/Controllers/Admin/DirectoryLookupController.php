<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\OneAuthDirectory;
use App\Support\Tenant;
use Illuminate\Http\Request;

/**
 * Invite wizard, Identity step (docs/iam/PLAN.md D17/D25): look one exact address up in this organisation's WorkSuite
 * directory. `users.manage` (the invite permission) only. See OneAuthDirectory for who calls OneAuth and how.
 */
class DirectoryLookupController extends Controller
{
    public function __construct(private OneAuthDirectory $directory) {}

    /** Whether the look-up can run for this person here; the wizard shows the reason when it can't. */
    public function status(Request $request)
    {
        return $this->data($this->directory->status($request->user(), Tenant::current()));
    }

    public function lookup(Request $request)
    {
        $d = $request->validate(['email' => 'required|string|email|max:254']);

        return $this->data($this->directory->lookup($request->user(), Tenant::current(), $d['email']));
    }
}
