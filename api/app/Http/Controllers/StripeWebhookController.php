<?php

namespace App\Http\Controllers;

use App\Contracts\PaymentGateway;
use App\Drivers\StripePaymentGateway;
use Illuminate\Http\Request;

/** POST /api/v1/webhooks/stripe — signature-verified, idempotent per event id (UBIL-003). */
class StripeWebhookController extends Controller
{
    public function handle(Request $request, \App\Support\Payments $providers)
    {
        // C9: WorkSuite Finance owns payments; a 410 tells the provider to stop sending here.
        if (\App\Support\FinanceBilling::on()) {
            return response()->json(['error' => ['code' => 'finance_owns_payments', 'message' => 'Stripe payments are handled by WorkSuite Finance.']], 410);
        }
        // Stripe events are accepted whenever Stripe is configured, even if customers default to another provider.
        $payments = in_array('stripe', $providers->available(), true) ? $providers->make('stripe') : null;
        if (! $payments instanceof StripePaymentGateway) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Stripe is not the active payment driver.']], 404);
        }
        try {
            $event = $payments->constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'));
        } catch (\Stripe\Exception\SignatureVerificationException|\UnexpectedValueException $e) {
            return response()->json(['error' => ['code' => 'invalid_signature', 'message' => 'Webhook signature verification failed.']], 400);
        }
        $applied = $payments->handle($event);

        return response()->json(['received' => true, 'duplicate' => ! $applied]);
    }
}
