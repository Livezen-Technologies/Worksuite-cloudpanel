<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * SSO-ONEAUTH (BFF): the panel session token travels in an httpOnly cookie instead of the SPA's localStorage.
 *
 * Switch `PANEL_SESSION_COOKIE` (`services.panel_session.mode`):
 * - `off` (default, the behaviour before): sign-in answers carry `token`; the SPA keeps it and sends a bearer header.
 * - `on`: sign-in answers carry no token. The token goes into the `panel_session` cookie (httpOnly, Secure,
 *   SameSite=Lax, path /api); SessionCookieAuth turns it into the bearer header for the API. A non-secret
 *   `panel_signed_in=1` hint cookie (readable by the page) tells the SPA to ask `/me` on load.
 *   While staff act as a customer (CUS-3) their own token waits in `panel_staff_session` (httpOnly), never in the page.
 * Bearer headers keep working in both modes (API tokens, MCP clients, the agent).
 */
class SessionCookie
{
    public const NAME = 'panel_session';

    public const STAFF = 'panel_staff_session';

    public const HINT = 'panel_signed_in';

    public const MODES = ['off', 'on'];

    public static function mode(): string
    {
        $m = strtolower(trim((string) config('services.panel_session.mode', 'off')));
        if ($m === '') {
            return 'off';
        }
        if (! in_array($m, self::MODES, true)) {
            Log::warning('PANEL_SESSION_COOKIE has an unknown value; using off.', ['value' => mb_substr($m, 0, 20)]);

            return 'off';
        }

        return $m;
    }

    public static function enabled(): bool
    {
        return self::mode() === 'on';
    }

    public static function secure(): bool
    {
        return (bool) config('services.panel_session.secure', true);
    }

    public static function make(string $name, string $value, int $minutes, bool $httpOnly = true): Cookie
    {
        return cookie($name, $value, $minutes, $name === self::HINT ? '/' : '/api', null, self::secure(), $httpOnly, true, Cookie::SAMESITE_LAX);
    }

    public static function forget(string $name): Cookie
    {
        return self::make($name, '', -2628000, $name !== self::HINT);
    }

    /**
     * The answer for a new session token: unchanged (`token` in the body) when the switch is off; otherwise the
     * token goes into the cookie and the body says `session: "cookie"` instead.
     */
    public static function respond(array $data, string $token, int $status = 200, int $minutes = 43200): JsonResponse
    {
        if (! self::enabled()) {
            return response()->json(['data' => ['token' => $token] + $data], $status);
        }

        return response()->json(['data' => ['session' => 'cookie'] + $data], $status)
            ->withCookie(self::make(self::NAME, $token, $minutes))
            ->withCookie(self::make(self::HINT, '1', $minutes, false));
    }

    /** Unsafe methods riding on the cookie must come from the panel's own page (CSRF): custom header + same origin. */
    public static function csrfOk(Request $request): bool
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        if ($request->headers->get('X-Requested-With') !== 'XMLHttpRequest') {
            return false;
        }
        $origin = $request->headers->get('Origin');

        return $origin === null || $origin === '' || rtrim($origin, '/') === $request->getSchemeAndHttpHost();
    }
}
