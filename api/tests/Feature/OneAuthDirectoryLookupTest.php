<?php

namespace Tests\Feature;

use App\Models\AccessToken;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Invite wizard → OneAuth directory look-up (docs/iam/PLAN.md D17, D25). Every OneAuth call is faked; the token
 * values below are made up for the test.
 */
class OneAuthDirectoryLookupTest extends TestCase
{
    private const ISS = 'https://auth.worksuitecloud.test/t/worksuite';

    private const URL = 'https://auth.worksuitecloud.test/api/v1/directory/lookup';

    private const AT = 'oa_test_access_token_0123456789abcdef';

    /** @var HttpRequest[] */
    private array $sent = [];

    /** url => fn (HttpRequest) => response; one Http::fake dispatches to these, so a test can change answers. */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.oneauth' => [
            'enabled' => true, 'issuer' => self::ISS, 'client_id' => 'cloudpanel-web', 'client_secret' => 'test-secret',
            'scopes' => 'openid email profile wsc_orgs', 'directory_lookup' => true, 'directory_url' => self::URL,
            'directory_per_user' => 20, 'directory_per_org' => 100,
        ]]);
        config(['platform.panel_url' => 'https://panel.test']);
        Http::fake(function (HttpRequest $r) {
            foreach ($this->routes as $url => $fn) {
                if (str_starts_with($r->url(), $url)) {
                    return $fn($r);
                }
            }

            return Http::response(['error' => 'unexpected call'], 599);
        });
    }

    /** An owner whose organization is linked to OneAuth org 42 and whose session holds a OneAuth token. */
    private function admin(bool $withToken = true, ?string $oneauthOrg = '42'): array
    {
        [$user, $org] = $this->org('owner');
        $org->forceFill(['oneauth_org_id' => $oneauthOrg])->save();
        $t = $user->createToken('session', ['*']);
        $t->accessToken->forceFill(['organization_id' => $org->id] + ($withToken ? ['oneauth_access_token' => self::AT, 'oneauth_token_expires_at' => now()->addHour()] : []))->save();

        return [$user, $org, $t->plainTextToken, $t->accessToken];
    }

    private function oneauth(int $status, array $body = [], array $headers = []): void
    {
        $this->sent = [];
        $this->routes[self::URL] = function (HttpRequest $r) use ($status, $body, $headers) {
            $this->sent[] = $r;

            return Http::response($body, $status, $headers);
        };
    }

    private function lookup(string $token, string $email)
    {
        return $this->api($token)->postJson('/api/v1/users/directory-lookup', ['email' => $email]);
    }

    public function test_status_says_why_the_look_up_is_unavailable(): void
    {
        [, $org, $token, $session] = $this->admin();
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertOk()->assertExactJson(['data' => ['available' => true]]);

        $session->forceFill(['oneauth_token_expires_at' => now()->subMinute()])->save();
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'signin_required');
        $session->forceFill(['oneauth_access_token' => null, 'oneauth_token_expires_at' => null])->save();
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'signin_required');

        $org->forceFill(['oneauth_org_id' => null])->save();
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'no_org_link');

        // A public client, or one without wsc_orgs: OneAuth would refuse it, so the panel does not try.
        config(['services.oneauth.client_secret' => '']);
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'not_configured');
        config(['services.oneauth.client_secret' => 'test-secret', 'services.oneauth.scopes' => 'openid email profile']);
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'not_configured');

        config(['services.oneauth.directory_lookup' => false]);
        $r = $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'off');
        $this->assertStringContainsString('invite by e-mail', $r->json('data.message'));
    }

    public function test_unavailable_look_ups_never_call_oneauth(): void
    {
        [, , $token] = $this->admin(withToken: false);
        $this->oneauth(200, ['match' => true, 'user' => ['id' => '9', 'name' => 'X', 'avatar_url' => null]]);
        $this->lookup($token, 'someone@example.test')->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'signin_required');
        $this->assertSame([], $this->sent);
    }

    public function test_a_match_sends_the_admins_own_token_and_the_tenant_id_and_shows_only_the_name(): void
    {
        [, $org, $token] = $this->admin();
        $this->oneauth(200, ['match' => true, 'user' => ['id' => '77', 'name' => 'Nadia Perera', 'avatar_url' => null]]);
        $r = $this->lookup($token, '  Nadia@Example.TEST ')->assertOk()
            ->assertExactJson(['data' => ['available' => true, 'match' => true, 'user' => ['name' => 'Nadia Perera'], 'existing' => null]]);

        $this->assertCount(1, $this->sent);
        $this->assertSame('Bearer '.self::AT, $this->sent[0]->header('Authorization')[0]);
        $this->assertSame(['email' => 'nadia@example.test', 'tenant_id' => '42'], $this->sent[0]->data());

        // Audited with an HMAC of the address, never the address or the token.
        $log = AuditLog::where('action', 'users.directory_lookup')->latest('id')->firstOrFail();
        $meta = json_encode($log->meta);
        $this->assertStringNotContainsString('nadia', strtolower($meta));
        $this->assertStringNotContainsString(self::AT, $meta);
        $this->assertSame('match', $log->meta['result']);
        $this->assertSame('42', $log->meta['tenant_id']);
        $this->assertSame(\App\Services\Auth\OneAuthDirectory::emailRef('nadia@example.test'), $log->meta['email_ref']);
        $this->assertSame($org->id, $log->organization_id);
        $this->assertStringNotContainsString(self::AT, $r->getContent());
    }

    public function test_no_match_says_they_will_register_through_the_invitation(): void
    {
        [, , $token] = $this->admin();
        $this->oneauth(200, ['match' => false, 'user' => null]);
        $this->lookup($token, 'nobody@example.test')->assertOk()
            ->assertExactJson(['data' => ['available' => true, 'match' => false, 'user' => null, 'existing' => null]]);
        $this->assertSame('no_match', AuditLog::where('action', 'users.directory_lookup')->latest('id')->value('meta')['result']);
    }

    public function test_members_and_open_invitations_are_reported_without_asking_oneauth(): void
    {
        [, $org, $token] = $this->admin();
        [$member] = $this->member($org, 'developer');
        $this->oneauth(200, ['match' => true, 'user' => ['id' => '1', 'name' => 'n', 'avatar_url' => null]]);
        $this->lookup($token, strtoupper($member->email))->assertOk()->assertJsonPath('data.existing', 'member');
        $this->api($token)->postJson('/api/v1/users/invite', ['email' => 'pending@example.test', 'role' => 'developer'])->assertCreated();
        $this->lookup($token, 'pending@example.test')->assertOk()->assertJsonPath('data.existing', 'invited')->assertJsonPath('data.match', false);
        $this->assertSame([], $this->sent);

        // A member of another organisation only is not "existing" here.
        [$stranger] = $this->org('owner');
        $this->lookup($token, $stranger->email)->assertOk()->assertJsonPath('data.existing', null);
        $this->assertCount(1, $this->sent);
    }

    public function test_a_401_drops_the_kept_token_and_asks_for_a_fresh_sign_in(): void
    {
        [, , $token, $session] = $this->admin();
        $this->oneauth(401, ['error' => ['code' => 'SESSION_EXPIRED']]);
        $this->lookup($token, 'a@example.test')->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'signin_expired');
        $this->assertNull($session->fresh()->oneauth_access_token);
        $this->api($token)->getJson('/api/v1/users/directory-lookup')->assertJsonPath('data.reason', 'signin_required');
    }

    public function test_403s_are_explained(): void
    {
        [, , $token] = $this->admin();
        $this->oneauth(403, ['error' => ['code' => 'NOT_TENANT_ADMIN', 'message' => 'Only an owner or admin']]);
        $this->lookup($token, 'a@example.test')->assertOk()->assertJsonPath('data.reason', 'not_admin');
        $this->oneauth(403, ['error' => ['code' => 'FIRST_PARTY_ONLY']]);
        $this->lookup($token, 'a@example.test')->assertOk()->assertJsonPath('data.reason', 'not_allowed');
        $this->oneauth(500, []);
        $this->lookup($token, 'a@example.test')->assertOk()->assertJsonPath('data.reason', 'unreachable');
        $this->oneauth(404, ['error' => ['code' => 'NOT_FOUND']]);
        $this->lookup($token, 'a@example.test')->assertOk()->assertJsonPath('data.reason', 'off');
    }

    public function test_oneauths_429_is_passed_on_with_its_retry_after(): void
    {
        [, , $token] = $this->admin();
        $this->oneauth(429, ['error' => ['code' => 'RATE_LIMITED']], ['Retry-After' => '120']);
        $r = $this->lookup($token, 'a@example.test')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertJsonPath('error.retry_after', 120);
        $this->assertSame('120', $r->headers->get('Retry-After'));
        $this->assertStringContainsString('2 minutes', $r->json('error.message'));
    }

    public function test_the_panel_keeps_its_own_budget_below_oneauths(): void
    {
        config(['services.oneauth.directory_per_user' => 2]);
        [, , $token] = $this->admin();
        $this->oneauth(200, ['match' => false, 'user' => null]);
        $this->lookup($token, 'a@example.test')->assertOk();
        $this->lookup($token, 'b@example.test')->assertOk();
        $this->lookup($token, 'c@example.test')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertCount(2, $this->sent);
    }

    public function test_only_people_who_may_invite_can_look_up(): void
    {
        [, $org] = $this->admin();
        [, $devToken] = $this->member($org, 'developer');
        $this->api($devToken)->getJson('/api/v1/users/directory-lookup')->assertForbidden();
        $this->api($devToken)->postJson('/api/v1/users/directory-lookup', ['email' => 'a@example.test'])->assertForbidden();
        [, , $token] = $this->admin(oneauthOrg: '43');
        $this->api($token)->postJson('/api/v1/users/directory-lookup', ['email' => 'not-an-address'])->assertStatus(422);
    }

    public function test_the_kept_token_is_encrypted_and_never_serialised(): void
    {
        [, , , $session] = $this->admin();
        $raw = DB::table('access_tokens')->where('id', $session->id)->value('oneauth_access_token');
        $this->assertNotSame(self::AT, $raw);
        $this->assertStringNotContainsString(self::AT, (string) $raw);
        $this->assertSame(self::AT, AccessToken::find($session->id)->oneauth_access_token);
        $this->assertArrayNotHasKey('oneauth_access_token', AccessToken::find($session->id)->toArray());
    }

    /* ── Sign-in: which OneAuth sign-ins keep a token ─────────────────────────────────────────────────── */

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Runs a OneAuth sign-in for $user whose token endpoint answers $tokenResponse; returns the session token row. */
    private function signIn(User $user, array $tokenResponse): ?AccessToken
    {
        Cache::flush();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($key)['rsa'];
        $idToken = '';
        $this->routes = [
            self::ISS.'/.well-known/openid-configuration' => fn () => Http::response(['issuer' => self::ISS, 'authorization_endpoint' => self::ISS.'/authorize', 'token_endpoint' => self::ISS.'/token', 'jwks_uri' => self::ISS.'/jwks']),
            self::ISS.'/jwks' => fn () => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]]),
            self::ISS.'/token' => function () use (&$idToken, $tokenResponse) {
                return Http::response($tokenResponse + ['id_token' => $idToken, 'token_type' => 'Bearer']);
            },
        ];
        $url = $this->getJson('/api/v1/auth/sso/oneauth')->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $h = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'k1']));
        $p = self::b64(json_encode(['iss' => self::ISS, 'aud' => 'cloudpanel-web', 'sub' => '501', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $q['nonce'], 'email' => $user->email, 'email_verified' => true]));
        openssl_sign("{$h}.{$p}", $sig, $key, OPENSSL_ALGO_SHA256);
        $idToken = "{$h}.{$p}.".self::b64($sig);
        $plain = $this->postJson('/api/v1/auth/sso/callback', ['state' => $q['state'], 'code' => 'abc'])->assertOk()->json('data.token');

        return AccessToken::findToken($plain);
    }

    public function test_a_confidential_sign_in_with_wsc_orgs_keeps_the_token_on_that_session_only(): void
    {
        [$user] = $this->org('owner');
        $session = $this->signIn($user, ['access_token' => self::AT, 'expires_in' => 900, 'scope' => 'openid email profile wsc_orgs']);
        $this->assertSame(self::AT, $session->oneauth_access_token);
        $this->assertEqualsWithDelta(now()->addSeconds(900)->getTimestamp(), $session->oneauth_token_expires_at->getTimestamp(), 5);
        // Other sessions of the same person hold nothing.
        $this->assertSame(1, AccessToken::where('tokenable_id', $user->id)->whereNotNull('oneauth_access_token')->count());
    }

    public function test_sign_ins_that_could_not_look_up_keep_no_token(): void
    {
        [$user] = $this->org('owner');
        // OneAuth granted less than asked.
        $this->assertNull($this->signIn($user, ['access_token' => self::AT, 'scope' => 'openid email profile'])->oneauth_access_token);
        // A public client.
        config(['services.oneauth.client_secret' => '']);
        $this->assertNull($this->signIn($user, ['access_token' => self::AT])->oneauth_access_token);
        // No wsc_orgs asked for.
        config(['services.oneauth.client_secret' => 'test-secret', 'services.oneauth.scopes' => 'openid email profile']);
        $this->assertNull($this->signIn($user, ['access_token' => self::AT])->oneauth_access_token);
    }

    public function test_the_token_survives_the_two_factor_step(): void
    {
        [$user] = $this->org('owner');
        $secret = \App\Support\Totp::generateSecret();
        $user->forceFill(['mfa_enabled' => true, 'mfa_secret' => $secret])->save();
        Cache::flush();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($key)['rsa'];
        $idToken = '';
        $this->routes = [
            self::ISS.'/.well-known/openid-configuration' => fn () => Http::response(['issuer' => self::ISS, 'authorization_endpoint' => self::ISS.'/authorize', 'token_endpoint' => self::ISS.'/token', 'jwks_uri' => self::ISS.'/jwks']),
            self::ISS.'/jwks' => fn () => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]]),
            self::ISS.'/token' => function () use (&$idToken) {
                return Http::response(['access_token' => self::AT, 'expires_in' => 900, 'id_token' => $idToken]);
            },
        ];
        parse_str(parse_url($this->getJson('/api/v1/auth/sso/oneauth')->json('data.url'), PHP_URL_QUERY), $q);
        $h = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'k1']));
        $p = self::b64(json_encode(['iss' => self::ISS, 'aud' => 'cloudpanel-web', 'sub' => '502', 'exp' => time() + 300, 'nonce' => $q['nonce'], 'email' => $user->email, 'email_verified' => true]));
        openssl_sign("{$h}.{$p}", $sig, $key, OPENSSL_ALGO_SHA256);
        $idToken = "{$h}.{$p}.".self::b64($sig);
        $ticket = $this->postJson('/api/v1/auth/sso/callback', ['state' => $q['state'], 'code' => 'abc'])->assertStatus(401)->json('error.ticket');
        $this->assertStringNotContainsString(self::AT, json_encode(Cache::get('sso:ticket:'.$ticket)));
        $plain = $this->postJson('/api/v1/auth/sso/callback', ['ticket' => $ticket, 'otp' => \App\Support\Totp::code($secret)])->assertOk()->json('data.token');
        $this->assertSame(self::AT, AccessToken::findToken($plain)->oneauth_access_token);
    }

    /* ── D25: the organization's OneAuth id ───────────────────────────────────────────────────────────── */

    public function test_staff_set_the_oneauth_org_id_on_the_customer_and_it_is_unique_and_audited(): void
    {
        [, , $staffToken] = $this->org('super_admin');
        [, $customer] = $this->org('owner');
        [, $other] = $this->org('owner');
        $other->forceFill(['oneauth_org_id' => '99'])->save();

        $this->api($staffToken)->patchJson("/api/v1/customers/{$customer->id}", ['oneauth_org_id' => '1234'])->assertOk()->assertJsonPath('data.oneauth_org_id', '1234');
        $this->api($staffToken)->getJson("/api/v1/customers/{$customer->id}")->assertJsonPath('data.oneauth_org_id', '1234');
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.oneauth_org_linked', 'resource_id' => $customer->id]);
        $this->api($staffToken)->patchJson("/api/v1/customers/{$customer->id}", ['oneauth_org_id' => '99'])->assertStatus(422);
        $this->api($staffToken)->patchJson("/api/v1/customers/{$customer->id}", ['oneauth_org_id' => 'org_1'])->assertStatus(422);
        $this->api($staffToken)->patchJson("/api/v1/customers/{$customer->id}", ['oneauth_org_id' => null])->assertOk()->assertJsonPath('data.oneauth_org_id', null);
    }

    public function test_the_artisan_command_lists_sets_and_clears_the_link(): void
    {
        [, $org] = $this->org('owner');
        [, $taken] = $this->org('owner');
        $taken->forceFill(['oneauth_org_id' => '7'])->save();
        $this->artisan('iam:oneauth-org')->expectsOutputToContain('have no OneAuth id')->assertExitCode(0);
        $this->artisan('iam:oneauth-org', ['organization' => $org->slug, 'oneauth_id' => '55'])->assertExitCode(0);
        $this->assertSame('55', Organization::find($org->id)->oneauth_org_id);
        $this->artisan('iam:oneauth-org', ['organization' => $org->id, 'oneauth_id' => '7'])->assertExitCode(1);
        $this->artisan('iam:oneauth-org', ['organization' => $org->id, 'oneauth_id' => 'abc'])->assertExitCode(1);
        $this->artisan('iam:oneauth-org', ['organization' => $org->id, '--clear' => true])->assertExitCode(0);
        $this->assertNull(Organization::find($org->id)->oneauth_org_id);
        $this->artisan('iam:oneauth-org', ['organization' => 'no-such-org'])->assertExitCode(1);
    }
}
