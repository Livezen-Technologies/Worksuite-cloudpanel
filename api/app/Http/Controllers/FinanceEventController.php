<?php

namespace App\Http\Controllers;

use App\Services\Finance\FinanceEvents;
use App\Support\FinanceBilling;
use Illuminate\Http\Request;

/**
 * POST /api/v1/webhooks/finance — WorkSuite Finance's signed push (C9; ws_finance MIGRATION-INTEGRATION "Events to apps").
 *
 * 404 while FINANCE_BILLING=off; 503 webhook_not_configured without a secret (Finance then waits 30 minutes without
 * counting an attempt); 401 on a bad or stale signature. A good event is stored once per id and answered 200 quickly —
 * including when applying it failed (CloudPanel keeps it and retries; staff see it on Finance → Cut-over), so Finance
 * does not resend what the panel already holds.
 */
class FinanceEventController extends Controller
{
    public function handle(Request $request, FinanceEvents $events)
    {
        if (FinanceBilling::off()) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Finance events are not enabled on this panel.']], 404);
        }
        if (trim((string) config('wsfinance.events.secret')) === '') {
            return response()->json(['error' => ['code' => 'WEBHOOK_NOT_CONFIGURED', 'message' => 'FINANCE_EVENTS_SECRET is not set.']], 503);
        }
        $raw = $request->getContent();
        if (! FinanceEvents::verify($raw, (string) $request->header('X-WS-Signature'))) {
            return response()->json(['error' => ['code' => 'invalid_signature', 'message' => 'Signature verification failed.']], 401);
        }
        $env = json_decode($raw, true);
        if (! is_array($env)) {
            return response()->json(['error' => ['code' => 'invalid_body', 'message' => 'Not JSON.']], 400);
        }
        try {
            [$event, $duplicate] = $events->receive($env, 'push');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => ['code' => 'invalid_event', 'message' => $e->getMessage()]], 422);
        }

        return response()->json(['received' => true, 'duplicate' => $duplicate, 'status' => $event->status]);
    }
}
