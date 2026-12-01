<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;

/**
 * Password, passkey and self-registration endpoints are a break-glass path once WorkSuite OneAuth
 * is the sign-in (LOCAL_LOGIN_ENABLED=false turns them off).
 */
class LocalLoginEnabled
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('worksuite.local_login')) {
            throw ApiException::forbidden('Sign in with your WorkSuite account.');
        }

        return $next($request);
    }
}
