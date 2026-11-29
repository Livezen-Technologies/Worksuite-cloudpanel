<?php

namespace App\Providers;

use App\Services\Auth\Gateway\GatewayAuthenticator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

/** API Management STEP 2: the `gateway` guard (config/auth.php) for `Authorization: WS-API-Gateway` callers. */
class ApiGatewayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GatewayAuthenticator::class);
    }

    public function boot(): void
    {
        Auth::viaRequest('gateway', fn (Request $request) => $this->app->make(GatewayAuthenticator::class)->user($request));
    }
}
