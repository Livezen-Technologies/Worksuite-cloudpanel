<?php

namespace App\Http\Middleware;

use App\Support\SessionCookie;
use Closure;
use Illuminate\Http\Request;

/**
 * SSO-ONEAUTH (BFF): with PANEL_SESSION_COOKIE=on, a request without an Authorization header that carries the
 * httpOnly `panel_session` cookie is authenticated with that token. Unsafe methods need `X-Requested-With:
 * XMLHttpRequest` and, when sent, a same-origin `Origin` (with SameSite=Lax this is the CSRF guard). Off: no-op.
 */
class SessionCookieAuth
{
    public function handle(Request $request, Closure $next)
    {
        if (! SessionCookie::enabled() || $request->headers->has('Authorization')) {
            return $next($request);
        }
        $token = $request->cookies->get(SessionCookie::NAME);
        if (! is_string($token) || $token === '') {
            return $next($request);
        }
        if (! SessionCookie::csrfOk($request)) {
            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'This request did not come from the panel. Reload the page and try again.',
                'fields' => (object) [], 'request_id' => $request->attributes->get('request_id')]], 403);
        }
        $request->headers->set('Authorization', 'Bearer '.$token);

        return $next($request);
    }
}
