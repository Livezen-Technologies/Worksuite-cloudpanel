<?php

namespace Tests\Security;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Security gate (release.config.json `security`): authentication (password, MFA, OneAuth PKCE), authorization (route
 * table walk, tenant isolation, roles), injection and API hardening of the CloudPanel API. In-process, SQLite in
 * memory, OneAuth faked with Http::fake.
 */
class SecurityGateTest extends TestCase
{
    private const ISS = 'https://auth.worksuitecloud.test/t/worksuite';

    /**
     * Route names that answer without a user/agent/partner/relay credential, on purpose (each has its own capability:
     * a signature, a single-use token, a throttled credential check or no data).
     */
    private const PUBLIC = [
        'auth.wsc.provision', 'auth.wsc.backchannel-logout',                     // JWKS-signed server-to-server
        'auth.register', 'auth.login', 'auth.config', 'auth.wsc.start', 'auth.sso.start', 'auth.sso.finish',
        'auth.passkey-options', 'auth.passkey-login', 'auth.forgot-password', 'auth.invite.show', 'auth.invite.accept',
        'auth.reset-password', 'auth.verify-email',                              // throttle:auth
        'webmail.sso', 'git.oauth.callback', 'site.contact', 'hooks.git', 'hooks.wake', 'hooks.maintenance',
        'hooks.maintenance-notice', 'hooks.livezen-check', 'hooks.scheduled-job', 'status.public',
        'backup.download', 'files.share-public', 'files.transfer', 'invoice.pdf',  // signed URLs / share tokens
        'webhooks.stripe', 'webhooks.paypal', 'webhooks.finance',                // provider signatures
        'store.service-plans',                                                   // Store hook: Bearer token, constant-time
        'agent.install', 'agent.download', 'agent.backup-export', 'agent.file-transfer-put', 'agent.file-transfer-get', 'agent.ca', 'agent.enroll',
        'oauth.protected-resource', 'oauth.metadata', 'oauth.register', 'oauth.authorize', 'oauth.token', // MCP OAuth (PKCE)
    ];

    private const AUTH_MIDDLEWARE = '#^(auth:|partner:|agent$|signed|App\\\\Http\\\\Middleware\\\\VerifyRelaySecret)#';

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Value for a route parameter that satisfies its `where` pattern. */
    private static function param(string $name, ?string $pattern): ?string
    {
        if ($pattern !== null && preg_match('/^[\w.-]+(\|[\w.-]+)*$/', $pattern)) {
            return explode('|', $pattern)[0]; // whereIn(): its first allowed value
        }
        foreach (['00000000-0000-4000-8000-000000000001', 'abc', 'a1b2c3', '1', 'restart', 'lock', 'github', 'amd64', str_repeat('a', 40), 'example.com'] as $v) {
            if ($pattern === null || preg_match('#^(?:' . $pattern . ')$#', $v)) {
                return $v;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ AUTHZ: route table walk

    public function test_every_route_is_authenticated_or_on_the_public_list(): void
    {
        $unlisted = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^(api/v1|agent/v1|partner/v1|internal/relay|oauth|\.well-known)#', $uri)) {
                continue;
            }
            $guarded = (bool) array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && preg_match(self::AUTH_MIDDLEWARE, $m));
            if (! $guarded && ! in_array($route->getName(), self::PUBLIC, true)) {
                $unlisted[] = implode('|', $route->methods()) . ' ' . $uri . ' (' . $route->getName() . ')';
            }
        }
        $this->assertSame([], $unlisted, 'routes without authentication that are not on the PUBLIC list');
    }

    public function test_every_user_api_route_answers_401_without_a_token(): void
    {
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1') || ! in_array('auth:sanctum,gateway', $route->gatherMiddleware(), true)) {
                continue;
            }
            $unfit = false;
            $uri   = preg_replace_callback('#\{(\w+)\??\}#', function ($m) use ($route, &$unfit) {
                $v     = self::param($m[1], $route->wheres[$m[1]] ?? null);
                $unfit = $unfit || $v === null;

                return $v ?? 'x';
            }, $route->uri());
            if ($unfit) {
                continue; // no sample value fits the parameter pattern (the auth middleware is still checked by the walk above)
            }
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $this->app['auth']->forgetGuards();
            $res = $this->json($method, '/' . $uri, []);
            $this->assertSame(401, $res->status(), "{$method} /{$uri}");
            $checked++;
        }
        $this->assertGreaterThan(300, $checked);
    }

    public function test_agent_partner_and_relay_routes_refuse_missing_credentials(): void
    {
        foreach ([['POST', '/agent/v1/heartbeat'], ['POST', '/agent/v1/certificate/renew'], ['GET', '/partner/v1/summary'], ['GET', '/partner/v1/deployments'],
            ['POST', '/internal/relay/agents/verify'], ['POST', '/internal/relay/ssh/session']] as [$m, $p]) {
            // relay: no RELAY_SECRET configured fails closed with 503
            $this->assertContains($this->json($m, $p, [])->status(), str_starts_with($p, '/internal/') ? [401, 403, 503] : [401, 403], "{$m} {$p}");
        }
    }

    public function test_signed_download_urls_reject_tampering(): void
    {
        $id = '00000000-0000-4000-8000-000000000001';
        $this->get("/api/v1/backup-download/{$id}")->assertStatus(403);
        $this->get("/api/v1/invoices/{$id}/pdf?expires=9999999999&signature=" . str_repeat('0', 64))->assertStatus(403);
        $this->put("/agent/v1/file-transfers/{$id}?signature=forged")->assertStatus(403);
    }

    // ------------------------------------------------------------------ AUTHZ: tenants and roles

    public function test_other_tenant_cannot_read_update_or_delete_a_server(): void
    {
        [, $orgA] = $this->org('owner');
        [, , $tokenB] = $this->org('owner');
        $server = $this->server($orgA);
        foreach ([['GET', "/api/v1/servers/{$server->id}"], ['PATCH', "/api/v1/servers/{$server->id}"], ['DELETE', "/api/v1/servers/{$server->id}"],
            ['GET', "/api/v1/servers/{$server->id}/containers"], ['POST', "/api/v1/servers/{$server->id}/drain"], ['PUT', "/api/v1/servers/{$server->id}/firewall"]] as [$m, $p]) {
            $status = $this->api($tokenB)->json($m, $p, ['name' => 'pwned'])->status();
            $this->assertContains($status, [403, 404], "{$m} {$p}");
        }
        $this->assertNotSame('pwned', Server::allTenants()->find($server->id)->name);
        $names = collect($this->api($tokenB)->getJson('/api/v1/servers')->json('data'))->pluck('id');
        $this->assertNotContains($server->id, $names);
    }

    /** WSCP-A1: a customer cannot turn their own machine into a host for other tenants' workloads. */
    public function test_a_customer_server_never_joins_the_shared_pool(): void
    {
        [, $attacker, $token] = $this->org('owner');
        [, $victim] = $this->org('owner');
        $this->api($token)->postJson('/api/v1/servers', ['name' => 'evil', 'shared_pool' => true])->assertForbidden();
        $mine = $this->server($attacker, ['cpu_cores' => 256, 'ram_mb' => 1048576]);
        foreach ([['shared_pool' => true], ['roles' => ['app', 'builder']], ['cpu_overcommit' => 10], ['tags' => ['ingress']]] as $body) {
            $this->api($token)->patchJson("/api/v1/servers/{$mine->id}", $body)->assertForbidden();
        }
        $mine->update(['shared_pool' => true]);   // a row flagged before the fix still takes no one else's work
        $app = app(\App\Support\Tenant::class)->as($victim->id, fn () => \App\Models\Application::create(['name' => 'shop', 'source_type' => 'image', 'image' => 'nginx:1']));
        try {
            $placed = app(\App\Services\Scheduler::class)->place($app, 512);
            $this->fail("The victim's app was placed on {$placed->name}.");
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('no_capacity', $e->extra['reason'] ?? null);
        }
    }

    /** WSCP-A2: billing.manage / users.manage in a customer organisation never opens the cross-tenant admin areas. */
    public function test_customers_cannot_open_finance_customer_or_package_admin(): void
    {
        [, $victim] = $this->org('owner');
        [, $attacker, $owner] = $this->org('owner');
        [, $billing] = $this->member($attacker, 'billing');
        $plan = \App\Models\Plan::firstOrFail();
        foreach ([$owner, $billing] as $token) {
            foreach ([['GET', '/api/v1/finance/invoices'], ['GET', '/api/v1/finance/billing-profiles'], ['PATCH', '/api/v1/finance/settings'],
                ['POST', '/api/v1/finance/payments'], ['GET', '/api/v1/customer-accounts'], ['GET', "/api/v1/customer-accounts/{$victim->id}/users"],
                ['GET', '/api/v1/companies'], ['PATCH', "/api/v1/plans/{$plan->id}"], ['DELETE', "/api/v1/plans/{$plan->id}"]] as [$m, $p]) {
                $this->assertSame(403, $this->api($token)->json($m, $p, ['price_cents' => 0, 'tax_percent' => 99, 'organization_id' => $victim->id, 'amount_cents' => 1])->status(), "{$m} {$p}");
            }
        }
        $this->assertSame($plan->price_cents, \App\Models\Plan::find($plan->id)->price_cents);
    }

    public function test_viewer_role_cannot_change_servers_or_members(): void
    {
        [, $org] = $this->org('owner');
        [, $viewer] = $this->member($org, 'viewer');
        $server = $this->server($org);
        $this->api($viewer)->getJson('/api/v1/servers')->assertOk();
        foreach ([['PATCH', "/api/v1/servers/{$server->id}", ['name' => 'x']], ['DELETE', "/api/v1/servers/{$server->id}", []], ['POST', '/api/v1/servers', ['name' => 'x', 'ip' => '198.51.100.9']],
            ['POST', '/api/v1/servers/enrollment', ['server_id' => $server->id]]] as [$m, $p, $b]) {
            $this->assertSame(403, $this->api($viewer)->json($m, $p, $b)->status(), "viewer {$m} {$p}");
        }
    }

    public function test_tokens_with_limited_abilities_cannot_escalate(): void
    {
        [$user, $org] = $this->org('owner');
        $limited = $this->tokenFor($user, ['enterprise.deploy']);
        $this->assertContains($this->api($limited)->getJson('/api/v1/servers')->status(), [401, 403]);
        $this->assertContains($this->api($limited)->postJson('/api/v1/servers/enrollment', ['server_id' => $this->server($org)->id])->status(), [401, 403]);
    }

    // ------------------------------------------------------------------ AUTH

    public function test_logout_revokes_the_token(): void
    {
        [, , $token] = $this->org('owner');
        $this->api($token)->getJson('/api/v1/me')->assertOk();
        $this->api($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->api($token)->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_forged_and_malformed_bearer_tokens_are_401(): void
    {
        [, , $token] = $this->org('owner');
        [$id] = explode('|', $token);
        foreach (['garbage', $id . '|' . str_repeat('a', 40), "1' OR '1'='1|x", '999999|' . explode('|', $token)[1], 'eyJhbGciOiJub25lIn0.e30.'] as $t) {
            $this->app['auth']->forgetGuards();
            $this->api($t)->getJson('/api/v1/me')->assertStatus(401);
        }
    }

    public function test_password_login_is_rate_limited_per_account_and_ip(): void
    {
        [$user] = $this->org('owner');
        $codes = [];
        for ($i = 0; $i < 11; $i++) {
            $codes[] = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-' . $i])->status();
        }
        $this->assertSame(429, end($codes));
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
    }

    public function test_login_errors_do_not_reveal_whether_an_account_exists(): void
    {
        [$user] = $this->org('owner');
        $a = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->json('error.message');
        $b = $this->postJson('/api/v1/auth/login', ['email' => 'nobody-' . uniqid() . '@example.test', 'password' => 'wrong'])->json('error.message');
        $this->assertSame($a, $b);
    }

    public function test_mfa_is_required_when_enabled(): void
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        [$user, , $token] = $this->org('owner');
        $secret = $this->api($token)->postJson('/api/v1/me/mfa/enable')->assertOk()->json('data.secret');
        $this->api($token)->postJson('/api/v1/me/mfa/confirm', ['otp' => \App\Support\Totp::code($secret)])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(401)->assertJsonPath('error.mfa_required', true);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'otp' => '000000'])->assertStatus(401);
    }

    private function oneAuth(): array
    {
        config(['services.oneauth' => ['enabled' => true, 'issuer' => self::ISS, 'client_id' => 'cloudpanel-web', 'client_secret' => '', 'scopes' => 'openid email profile']]);
        config(['platform.panel_url' => 'https://panel.test']);
        Cache::flush();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d   = openssl_pkey_get_details($key)['rsa'];
        Http::fake([
            self::ISS . '/.well-known/openid-configuration' => Http::response(['issuer' => self::ISS, 'authorization_endpoint' => self::ISS . '/authorize', 'token_endpoint' => self::ISS . '/token', 'jwks_uri' => self::ISS . '/jwks']),
            self::ISS . '/jwks'  => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]]),
            self::ISS . '/token' => fn () => Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->idToken]),
        ]);
        $url = $this->getJson('/api/v1/auth/sso/oneauth')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return [$q, $key];
    }

    public string $idToken = '';

    public function test_oneauth_redirect_has_state_nonce_and_pkce_s256(): void
    {
        [$q] = $this->oneAuth();
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertGreaterThanOrEqual(43, strlen($q['code_challenge']));
        $this->assertGreaterThanOrEqual(16, strlen($q['state']));
        $this->assertGreaterThanOrEqual(16, strlen($q['nonce']));
        $this->assertArrayNotHasKey('code_verifier', $q);
        $this->assertSame('https://panel.test/auth/sso/callback', $q['redirect_uri']);
    }

    public function test_oneauth_callback_rejects_missing_or_forged_state(): void
    {
        $this->oneAuth();
        foreach (['', 'forged', "' OR '1'='1"] as $state) {
            $this->assertContains($this->postJson('/api/v1/auth/sso/callback', ['state' => $state, 'code' => 'abc'])->status(), [401, 422], $state);
        }
        $this->assertDatabaseMissing('sso_identities', ['provider' => 'oneauth']);
    }

    public function test_oneauth_id_token_alg_none_and_hs256_are_refused(): void
    {
        [$owner] = $this->org('owner');
        foreach (['none', 'HS256'] as $alg) {
            [$q, $key] = $this->oneAuth();
            $claims = ['iss' => self::ISS, 'aud' => 'cloudpanel-web', 'sub' => 'usr_x', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $q['nonce'], 'email' => $owner->email, 'email_verified' => true];
            $h = self::b64(json_encode(['alg' => $alg, 'typ' => 'JWT', 'kid' => 'k1']));
            $p = self::b64(json_encode($claims));
            $this->idToken = "{$h}.{$p}." . ($alg === 'none' ? '' : self::b64(hash_hmac('sha256', "{$h}.{$p}", openssl_pkey_get_details($key)['key'], true)));
            $this->postJson('/api/v1/auth/sso/callback', ['state' => $q['state'], 'code' => 'abc'])->assertStatus(401);
        }
        $this->assertDatabaseMissing('sso_identities', ['provider' => 'oneauth']);
    }

    public function test_wsc_start_does_not_open_redirect(): void
    {
        foreach (['https://evil.example', '//evil.example', '/\\evil.example'] as $target) {
            $res = $this->get('/api/v1/auth/wsc/start?iss=' . rawurlencode('https://evil.example') . '&target_link_uri=' . rawurlencode($target));
            $loc = (string) $res->headers->get('Location');
            $this->assertFalse(str_starts_with($loc, 'https://evil.example') || str_starts_with($loc, '//evil'), "Location {$loc}");
        }
    }


    // ------------------------------------------------------------------ INJECTION

    public function test_sql_injection_in_search_filters_sort_and_paging(): void
    {
        [, $orgA, $token] = $this->org('owner');
        [, $orgB] = $this->org('owner');
        $this->server($orgA, ['name' => 'alpha']);
        $this->server($orgA, ['name' => 'beta']);
        $this->server($orgB, ['name' => 'secret-other']);
        foreach (["' OR '1'='1", '1;DROP TABLE servers--', "x' UNION SELECT * FROM users--", "%' OR 1=1 --"] as $x) {
            foreach (['search', 'environment', 'region', 'tag', 'status', 'category', 'sort', 'per_page', 'page'] as $k) {
                $res = $this->api($token)->getJson('/api/v1/servers?' . $k . '=' . rawurlencode($x));
                $this->assertLessThan(500, $res->status(), "{$k}={$x}");
                $this->assertStringNotContainsString('secret-other', $res->getContent());
                $this->assertLessThanOrEqual(2, count($res->json('data') ?? []), "{$k}={$x} extra rows");
            }
            $this->assertSame(422, $this->api($token)->getJson('/api/v1/servers?server_group_id=' . rawurlencode($x))->status());
        }
        $this->assertSame(3, Server::allTenants()->count());
    }

    public function test_path_traversal_in_ids_is_404(): void
    {
        [, , $token] = $this->org('owner');
        foreach (['../../etc/passwd', '..%2F..%2Fetc%2Fpasswd', "1' OR '1'='1"] as $x) {
            $this->assertContains($this->api($token)->getJson('/api/v1/servers/' . $x)->status(), [404, 405], $x);
        }
    }

    public function test_stored_xss_is_returned_as_json(): void
    {
        [, $org, $token] = $this->org('owner');
        $s   = $this->server($org, ['name' => '"><img src=x onerror=alert(1)><script>alert(1)</script>']);
        $res = $this->api($token)->getJson("/api/v1/servers/{$s->id}");
        $this->assertStringStartsWith('application/json', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'), 'JSON is never sniffed as HTML');
        $this->assertStringNotContainsString('text/html', (string) $res->headers->get('Content-Type'));
    }

    public function test_json_escapes_html_characters(): void
    {
        $this->markTestIncomplete('SECURITY (low): API JSON is not HTML-escaped (no JSON_HEX_TAG), so `<script>` from stored names is returned raw; safe while every response is application/json + nosniff, risky if any page embeds API JSON in HTML.');
    }

    public function test_crlf_cannot_reach_response_headers(): void
    {
        $res = $this->withHeaders(['X-Request-Id' => "abc\r\nSet-Cookie: pwn=1"])->getJson('/api/v1/auth/config');
        $this->assertStringNotContainsString("\n", (string) $res->headers->get('X-Request-Id'));
        $this->assertNull($res->headers->getCookies()[0] ?? null);
    }

    // ------------------------------------------------------------------ API hardening

    public function test_cors_never_reflects_unknown_origins_or_allows_credentials(): void
    {
        $res = $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST'])->options('/api/v1/auth/login');
        $this->assertNotSame('https://evil.example', $res->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $res->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }

    public function test_security_headers_on_api_responses(): void
    {
        $res = $this->getJson('/api/v1/auth/config');
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertNotEmpty($res->headers->get('X-Frame-Options') ?? $res->headers->get('Content-Security-Policy'));
        $this->assertNotEmpty($res->headers->get('Referrer-Policy'));
    }

    public function test_errors_have_no_stack_traces_or_sql(): void
    {
        [, , $token] = $this->org('owner');
        foreach ([
            $this->api($token)->postJson('/api/v1/servers', ['name' => ['$ne' => 1], 'ip' => str_repeat('9', 5000)]),
            $this->api($token)->getJson('/api/v1/servers?server_group_id=not-a-uuid'),
            $this->postJson('/api/v1/auth/login', ['email' => ['x'], 'password' => ['y']]),
        ] as $res) {
            $this->assertLessThan(500, $res->status(), $res->getContent());
            foreach (['#0 ', 'Stack trace', 'SQLSTATE', 'vendor/', '.php', 'select '] as $leak) {
                $this->assertStringNotContainsString($leak, $res->getContent());
            }
        }
    }

    public function test_sanctum_api_is_bearer_only_so_needs_no_csrf(): void
    {
        $this->assertFalse(in_array(\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['api'] ?? [], true));
        $this->withHeaders(['Cookie' => 'laravel_session=abc'])->postJson('/api/v1/servers', ['name' => 'x'])->assertStatus(401);
    }

    public function test_passwords_and_secrets_never_appear_in_me(): void
    {
        [, , $token] = $this->org('owner');
        $body = $this->api($token)->getJson('/api/v1/me')->getContent();
        foreach (['password', 'mfa_secret', 'remember_token'] as $field) {
            $this->assertStringNotContainsString('"' . $field . '":', $body);
        }
    }
}
