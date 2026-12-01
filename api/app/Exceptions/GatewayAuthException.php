<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A refused WS-API-Gateway assertion: 401 with the contract's reason code and `WWW-Authenticate: WS-API-Gateway`.
 * Codes: GATEWAY_DISABLED (flag off), GATEWAY_ROUTE (route not served through the gateway), GATEWAY_UNMAPPED (no
 * panel principal for the caller), or the verifier's reason (alg, typ, unknown_kid, signature, iss, aud, lifetime,
 * expired, iat_future, htm, htp, replay, untrusted_peer, malformed, missing).
 */
class GatewayAuthException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = 'The API gateway assertion was refused.')
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['error' => [
            'code' => $this->reason,
            'message' => $this->getMessage(),
            'fields' => (object) [],
            'request_id' => $request->attributes->get('request_id'),
        ]], 401, ['WWW-Authenticate' => 'WS-API-Gateway']);
    }

    public function report(): bool
    {
        return true; // handled; nothing to report
    }
}
