<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\WscStaffSso;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\AccessToken as PersonalAccessToken;
use Tests\TestCase;

/**
 * SSO Phase B (docs/sso-phase-b.md): the issuer switch, accepted issuers, back-channel logout,
 * WSC_SSO_POLICY with break-glass, and APP_LOCAL_2FA.
 */
class WscSsoPhaseBTest extends TestCase
{
    private const ACCOUNT = WscStaffSso::ISSUER_ACCOUNT;

    private const AUTH = WscStaffSso::ISSUER_AUTH;

    private $key;

    public string $pendingIdToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure(self::ACCOUNT);
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->fakeIssuers();
    }

    private function configure(?string $issuer, array $extra = []): void
    {
        config(['services.wsc_oidc' => array_replace(['issuer' => $issuer, 'client_id' => 'staff-panel', 'client_secret' => 'test-secret', 'redirect_uri' => 'https://panel.test/auth/wsc/callback'], $extra)]);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function jwt(array $claims, $key = null): string
    {
        $h = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'k1']));
        $p = self::b64(json_encode($claims));
        openssl_sign("{$h}.{$p}", $sig, $key ?? $this->key, OPENSSL_ALGO_SHA256);

        return "{$h}.{$p}.".self::b64($sig);
    }

    /** Both WorkSuite issuers, each with its own endpoint paths (nothing is hard-coded under /oauth), one key set. */
    private function fakeIssuers(): void
    {
        $d = openssl_pkey_get_details($this->key)['rsa'];
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]];
        $token = fn () => Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->pendingIdToken]);
        Http::fake([
            self::ACCOUNT.'/.well-known/openid-configuration' => Http::response(['issuer' => self::ACCOUNT, 'authorization_endpoint' => self::ACCOUNT.'/authorize', 'token_endpoint' => self::ACCOUNT.'/token', 'jwks_uri' => self::ACCOUNT.'/jwks']),
            self::AUTH.'/.well-known/openid-configuration' => Http::response(['issuer' => self::AUTH, 'authorization_endpoint' => self::AUTH.'/authorize', 'token_endpoint' => self::AUTH.'/token', 'jwks_uri' => self::AUTH.'/jwks']),
            self::ACCOUNT.'/jwks' => Http::response($jwks),
            self::AUTH.'/jwks' => Http::response($jwks),
            self::ACCOUNT.'/token' => $token,
            self::AUTH.'/token' => $token,
            'https://evil.test/*' => Http::response($jwks),
        ]);
    }

    /** Starts a flow under the configured issuer and prepares the id_token the token endpoint returns. */
    private function begin(string $email, array $extra = []): string
    {
        $url = $this->getJson('/api/v1/auth/sso/wsc')->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith(rtrim((string) config('services.wsc_oidc.issuer'), '/').'/authorize?', $url, 'the endpoint comes from discovery');
        $this->pendingIdToken = $this->jwt(array_replace([
            'iss' => config('services.wsc_oidc.issuer'), 'aud' => 'staff-panel', 'sub' => 'staff:7', 'exp' => time() + 300, 'iat' => time(),
            'nonce' => $q['nonce'], 'email' => $email, 'email_verified' => true, 'name' => 'Staff', 'wsc_staff' => true, 'wsc_app_role' => 'infra_admin',
            'sid' => 'sid-1',
        ], $extra));

        return $q['state'];
    }

    private function finishWith(string $state, array $more = [])
    {
        return $this->postJson('/api/v1/auth/sso/callback', ['state' => $state, 'code' => 'abc'] + $more);
    }

    // ---- id_token iss is bound to the flow's issuer --------------------------------------------

    public function test_id_token_iss_must_equal_the_issuer_the_flow_started_under(): void
    {
        [$staff] = $this->org('super_admin');
        foreach ([[self::AUTH, self::ACCOUNT], [self::ACCOUNT, self::AUTH]] as [$flow, $other]) {
            Cache::flush();
            $this->configure($flow);
            $this->finishWith($this->begin($staff->email, ['iss' => $other]))->assertStatus(401);
            Cache::flush();
            $this->finishWith($this->begin($staff->email, ['iss' => $flow]))->assertOk()->assertJsonStructure(['data' => ['token']]);
        }
    }

    public function test_a_flip_mid_sign_in_finishes_under_the_flows_issuer_or_fails_cleanly(): void
    {
        [$staff] = $this->org('super_admin');
        // Started under the account issuer, flipped to the auth issuer: the flow keeps its own issuer.
        $state = $this->begin($staff->email);
        $this->configure(self::AUTH);
        $this->finishWith($state)->assertOk();
        Http::assertSent(fn ($r) => $r->url() === self::ACCOUNT.'/token');
        // Flipped to an issuer the flow's issuer is not accepted under: refused, nothing mixed.
        Cache::flush();
        $this->configure(self::ACCOUNT);
        $state = $this->begin($staff->email);
        $this->configure('https://evil.test');
        $this->finishWith($state)->assertStatus(401);
    }

    // ---- provisioning under either WorkSuite issuer ------------------------------------------

    private function event(array $claims = []): string
    {
        return $this->jwt(array_replace(['iss' => self::ACCOUNT, 'aud' => 'staff-panel', 'iat' => time(), 'exp' => time() + 300, 'jti' => (string) Str::uuid(),
            'event' => 'upsert', 'sub' => 'staff:5', 'email' => 'ops@example.test', 'name' => 'Ops Person', 'role' => 'devops'], $claims));
    }

    private function push(string $jwt)
    {
        return $this->call('POST', '/api/v1/auth/wsc/provision', [], [], [], ['CONTENT_TYPE' => 'application/jwt', 'HTTP_ACCEPT' => 'application/json'], $jwt);
    }

    public function test_provisioning_keeps_verifying_under_the_account_issuer_after_the_move(): void
    {
        $this->org('super_admin');
        $this->configure(self::AUTH);
        $this->push($this->event())->assertNoContent();                               // the primary issuer signs events
        $this->push($this->event(['iss' => self::AUTH, 'sub' => 'staff:6', 'email' => 'six@example.test']))->assertNoContent();
        $this->push($this->event(['iss' => 'https://evil.test']))->assertStatus(401); // a foreign issuer, even with our key
        $this->assertSame(2, User::whereIn('wsc_sub', ['staff:5', 'staff:6'])->count());
        // An explicit list narrows it (the configured issuer is always kept).
        $this->configure(self::AUTH, ['accepted_issuers' => self::AUTH]);
        $this->push($this->event())->assertStatus(401);
        $this->push($this->event(['iss' => self::AUTH]))->assertNoContent();
    }

    public function test_accepted_issuers_defaults(): void
    {
        $sso = app(WscStaffSso::class);
        $this->assertSame([self::ACCOUNT, self::AUTH], $sso->acceptedIssuers());
        $this->configure(self::AUTH.'/');
        $this->assertEqualsCanonicalizing([self::ACCOUNT, self::AUTH], $sso->acceptedIssuers());
        $this->configure('https://other-idp.test');
        $this->assertSame(['https://other-idp.test'], $sso->acceptedIssuers());
        $this->configure('https://other-idp.test', ['accepted_issuers' => ' https://a.test/ , https://b.test']);
        $this->assertSame(['https://other-idp.test', 'https://a.test', 'https://b.test'], $sso->acceptedIssuers());
    }

    // ---- back-channel logout ------------------------------------------------------------------

    private function logoutToken(array $claims = [], $key = null): string
    {
        return $this->jwt(array_filter(array_replace(['iss' => self::ACCOUNT, 'aud' => 'staff-panel', 'iat' => time(), 'jti' => (string) Str::uuid(),
            'events' => [WscStaffSso::LOGOUT_EVENT => (object) []], 'sub' => 'staff:7', 'sid' => 'sid-1'], $claims), fn ($v) => $v !== null), $key);
    }

    private function bcl(string $token)
    {
        return $this->post('/api/v1/auth/wsc/backchannel-logout', ['logout_token' => $token]);
    }

    /** A staff user linked to staff:7 with: two OneAuth sessions (sid-1, sid-2) and one password session. */
    private function sessions(): array
    {
        [$staff] = $this->org('super_admin');
        $staff->forceFill(['wsc_sub' => 'staff:7'])->save();
        $mk = function (?array $wsc) use ($staff) {
            $t = $staff->createToken('session');
            $t->accessToken->forceFill(['organization_id' => $staff->current_organization_id] + ($wsc ? ['wsc_session' => true, 'wsc_sid' => $wsc['sid']] : []))->save();

            return $t->accessToken->id;
        };

        return [$staff, $mk(['sid' => 'sid-1']), $mk(['sid' => 'sid-2']), $mk(null)];
    }

    public function test_sign_in_records_the_sid_on_the_session(): void
    {
        [$staff] = $this->org('super_admin');
        $this->finishWith($this->begin($staff->email, ['sid' => 'oneauth-sid-9']))->assertOk();
        $this->assertDatabaseHas('access_tokens', ['tokenable_id' => $staff->id, 'wsc_session' => true, 'wsc_sid' => 'oneauth-sid-9']);
        // Password sessions are not marked.
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
        $this->assertSame(1, PersonalAccessToken::where('tokenable_id', $staff->id)->where('wsc_session', true)->count());
    }

    public function test_logout_by_sid_ends_only_that_oneauth_session(): void
    {
        [, $a, $b, $pw] = $this->sessions();
        $this->bcl($this->logoutToken())->assertOk();
        $this->assertStringContainsString('no-store', (string) $this->bcl($this->logoutToken(['sid' => 'x']))->headers->get('Cache-Control'));
        $this->assertNull(PersonalAccessToken::find($a));
        $this->assertNotNull(PersonalAccessToken::find($b));
        $this->assertNotNull(PersonalAccessToken::find($pw), 'a password session is never touched');
    }

    public function test_logout_by_sub_only_ends_every_oneauth_session_of_the_user_under_either_issuer(): void
    {
        [, $a, $b, $pw] = $this->sessions();
        $this->configure(self::AUTH);
        $this->bcl($this->logoutToken(['sid' => null, 'iss' => self::ACCOUNT]))->assertOk(); // an old grant's issuer
        $this->assertNull(PersonalAccessToken::find($a));
        $this->assertNull(PersonalAccessToken::find($b));
        $this->assertNotNull(PersonalAccessToken::find($pw));
    }

    public function test_a_good_token_that_matches_nothing_is_still_200(): void
    {
        [, $a] = $this->sessions();
        $this->bcl($this->logoutToken(['sub' => 'staff:999', 'sid' => null]))->assertOk();
        $this->bcl($this->logoutToken(['sid' => 'unknown']))->assertOk();
        $this->assertNotNull(PersonalAccessToken::find($a));
    }

    public function test_bad_logout_tokens_are_refused_with_invalid_request(): void
    {
        [, $a] = $this->sessions();
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $bad = [
            'bad signature' => $this->logoutToken([], $other),
            'wrong aud' => $this->logoutToken(['aud' => 'staff-iot']),
            'foreign iss' => $this->logoutToken(['iss' => 'https://evil.test']),
            'missing events' => $this->logoutToken(['events' => null]),
            'other event' => $this->logoutToken(['events' => ['urn:other' => (object) []]]),
            'nonce present' => $this->logoutToken(['nonce' => 'n']),
            'no sub nor sid' => $this->logoutToken(['sub' => null, 'sid' => null]),
            'expired' => $this->logoutToken(['exp' => time() - 10]),
            'old iat' => $this->logoutToken(['iat' => time() - 600]),
            'future iat' => $this->logoutToken(['iat' => time() + 600]),
            'no jti' => $this->logoutToken(['jti' => null]),
            'not a jwt' => 'nope',
        ];
        foreach ($bad as $why => $t) {
            $this->bcl($t)->assertStatus(400)->assertExactJson(['error' => 'invalid_request']);
            $this->assertNotNull(PersonalAccessToken::find($a), $why);
        }
        $this->post('/api/v1/auth/wsc/backchannel-logout', [])->assertStatus(400);
    }

    public function test_a_replayed_jti_is_refused(): void
    {
        $this->sessions();
        $t = $this->logoutToken(['jti' => 'once', 'exp' => time() + 120]);
        $this->bcl($t)->assertOk();
        $this->bcl($t)->assertStatus(400);
    }

    // ---- WSC_SSO_POLICY ---------------------------------------------------------------------

    private function wscOffered(): bool
    {
        return in_array('wsc', array_column($this->getJson('/api/v1/auth/config')->assertOk()->json('data.sso'), 'key'), true);
    }

    public function test_policy_local_hides_the_button_and_refuses_the_sign_in_routes_but_keeps_server_routes(): void
    {
        [$staff] = $this->org('super_admin');
        $state = $this->begin($staff->email);
        $this->configure(self::ACCOUNT, ['policy' => 'local']);
        $this->assertFalse($this->wscOffered());
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.wsc_policy', 'local');
        $this->getJson('/api/v1/auth/sso/wsc')->assertStatus(404);
        $this->finishWith($state)->assertStatus(404);
        $this->push($this->event())->assertNoContent();
        $this->bcl($this->logoutToken())->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
    }

    public function test_policy_optional_is_the_default_and_today(): void
    {
        [$staff] = $this->org('super_admin');
        $this->assertTrue($this->wscOffered());
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.wsc_policy', 'oneauth_optional');
        $staff->forceFill(['wsc_sub' => 'staff:7'])->save();
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
        // Not set up: behaves as local.
        $this->configure(null);
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.wsc_policy', 'local');
    }

    public function test_an_unknown_policy_means_optional_with_a_warning(): void
    {
        Log::spy();
        $this->configure(self::ACCOUNT, ['policy' => 'sometimes']);
        $this->assertSame('oneauth_optional', app(WscStaffSso::class)->policy());
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'WSC_SSO_POLICY'));
    }

    public function test_policy_preferred_keeps_password_sign_in_for_everyone(): void
    {
        [$staff] = $this->org('super_admin');
        $staff->forceFill(['wsc_sub' => 'staff:7'])->save();
        $this->configure(self::ACCOUNT, ['policy' => 'oneauth_preferred']);
        $this->assertTrue($this->wscOffered());
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.wsc_policy', 'oneauth_preferred');
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
    }

    public function test_policy_required_refuses_password_sign_in_on_the_server_except_break_glass(): void
    {
        [$linked, $org] = $this->org('super_admin');
        $linked->forceFill(['wsc_sub' => 'staff:7'])->save();
        [$glass] = $this->member($org, 'devops');
        $glass->forceFill(['wsc_sub' => 'staff:8'])->save();
        [$localOnly] = $this->member($org, 'devops');
        $this->configure(self::ACCOUNT, ['policy' => 'oneauth_required', 'breakglass' => ' Someone@else.test , '.strtoupper($glass->email)]);

        $this->postJson('/api/v1/auth/login', ['email' => $linked->email, 'password' => 'password'])->assertStatus(403)
            ->assertJsonPath('error.message', WscStaffSso::PASSWORD_OFF);
        $this->postJson('/api/v1/auth/login', ['email' => $glass->email, 'password' => 'password'])->assertOk();
        // SSO-ONEAUTH: one emergency path only; platform staff never linked to OneAuth are refused too.
        $this->postJson('/api/v1/auth/login', ['email' => $localOnly->email, 'password' => 'password'])->assertStatus(403);
        // A wrong password still says only that.
        $this->postJson('/api/v1/auth/login', ['email' => $linked->email, 'password' => 'wrong'])->assertStatus(401);
        // WorkSuite Cloud sign-in still works for the linked user.
        $this->finishWith($this->begin($linked->email))->assertOk();
    }

    public function test_policy_required_also_covers_password_reset(): void
    {
        [$linked] = $this->org('super_admin');
        $linked->forceFill(['wsc_sub' => 'staff:7'])->save();
        $this->configure(self::ACCOUNT, ['policy' => 'oneauth_required']);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $linked->email])->assertOk()->assertJsonPath('data.sent', true);
        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'no reset link for a linked account');
        DB::table('password_reset_tokens')->insert(['email' => $linked->email, 'token' => Hash::make($t = str_repeat('a', 64)), 'created_at' => now()]);
        $this->postJson('/api/v1/auth/reset-password', ['email' => $linked->email, 'token' => $t, 'password' => 'new-password-1'])->assertStatus(403);
        $this->assertTrue(Hash::check('password', $linked->fresh()->password));
    }

    // ---- APP_LOCAL_2FA ----------------------------------------------------------------------

    private function mfaStaff(): User
    {
        [$staff] = $this->org('super_admin');
        $staff->forceFill(['mfa_enabled' => true, 'mfa_secret' => Totp::generateSecret()])->save();

        return $staff->fresh();
    }

    /** Sign-ins of the user whose audit entry says what the panel's own second step did. */
    private function logins(User $u, string $local2fa): int
    {
        return \App\Models\AuditLog::where('action', 'auth.login')->where('user_id', $u->id)->get()->filter(fn ($l) => ($l->meta['local_2fa'] ?? null) === $local2fa)->count();
    }

    public function test_local_2fa_always_asks_even_after_idp_mfa(): void
    {
        $staff = $this->mfaStaff();
        foreach ([null, 'always'] as $v) {
            Cache::flush();
            $this->configure(self::ACCOUNT, ['local_2fa' => $v]);
            $this->finishWith($this->begin($staff->email, ['amr' => ['pwd', 'otp', 'mfa'], 'acr' => 'urn:worksuite:acr:mfa']))->assertStatus(401)->assertJsonPath('error.mfa_required', true);
        }
    }

    public function test_local_2fa_when_idp_lacks_mfa_skips_only_after_a_verified_mfa_sign_in(): void
    {
        $staff = $this->mfaStaff();
        $this->configure(self::ACCOUNT, ['local_2fa' => 'when_idp_lacks_mfa']);
        foreach ([['amr' => ['pwd', 'otp', 'mfa']], ['amr' => ['hwk', 'mfa']], ['acr' => 'urn:worksuite:acr:mfa', 'amr' => ['pwd']]] as $claims) {
            Cache::flush();
            $this->finishWith($this->begin($staff->email, $claims))->assertOk()->assertJsonStructure(['data' => ['token']]);
        }
        $this->assertSame(3, $this->logins($staff, 'skipped_idp_mfa'));

        foreach ([['amr' => ['pwd'], 'acr' => 'urn:worksuite:acr:pwd'], ['amr' => null, 'acr' => null]] as $claims) {
            Cache::flush();
            $res = $this->finishWith($this->begin($staff->email, array_filter($claims) + ['sid' => 'sid-ticket']))->assertStatus(401)->assertJsonPath('error.mfa_required', true);
            // The second step completes the sign-in and the session keeps the sid.
            $this->postJson('/api/v1/auth/sso/callback', ['ticket' => $res->json('error.ticket'), 'otp' => Totp::code($staff->mfa_secret)])->assertOk();
            $this->assertDatabaseHas('access_tokens', ['tokenable_id' => $staff->id, 'wsc_session' => true, 'wsc_sid' => 'sid-ticket']);
        }
        $this->assertSame(2, $this->logins($staff, 'asked'));

        // Password sign-ins always ask.
        Cache::flush();
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertStatus(401)->assertJsonPath('error.mfa_required', true);
    }
}
