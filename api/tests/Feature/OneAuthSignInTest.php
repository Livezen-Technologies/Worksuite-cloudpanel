<?php

namespace Tests\Feature;

use App\Models\AccessToken;
use App\Models\Membership;
use App\Models\OneAuthIdentityLink;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sign in with WorkSuite (docs/oneauth.md) against a fake OneAuth: flow, linking rules, policy, logout. */
class OneAuthSignInTest extends TestCase
{
    private const ACCOUNT = 'https://account.worksuitecloud.com/oauth';

    private const AUTH = 'https://auth.worksuitecloud.com';

    private $key;

    private string $idToken = '';

    private array $tokenRequest = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials(); // JSON test requests send cookies only with this; browsers send them same-origin
        $this->configure();
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($this->key)['rsa'];
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]];
        $fake = [];
        foreach ([self::ACCOUNT, self::AUTH] as $iss) {
            $fake[$iss.'/.well-known/openid-configuration'] = Http::response(['issuer' => $iss, 'authorization_endpoint' => $iss.'/authorize', 'token_endpoint' => $iss.'/token', 'jwks_uri' => $iss.'/jwks']);
            $fake[$iss.'/jwks'] = Http::response($jwks);
            $fake[$iss.'/token'] = function ($req) {
                $this->tokenRequest = ['body' => $req->data(), 'auth' => $req->header('Authorization')[0] ?? ''];

                return Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->idToken]);
            };
        }
        Http::fake($fake);
    }

    private function configure(array $over = []): void
    {
        config(['services.oneauth' => array_replace([
            'issuer' => self::ACCOUNT, 'client_id' => 'cloudpanel', 'client_secret' => 'secret', 'redirect_uri' => 'https://panel.test/auth/oneauth/callback',
            'accepted_issuers' => null, 'policy' => 'oneauth_optional', 'breakglass' => '', 'trust_idp_mfa' => false,
        ], $over)]);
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

    /** Starts a sign-in in a browser; returns [state, nonce, browser cookie]. */
    private function begin(?string $browser = null): array
    {
        $req = $browser ? $this->withUnencryptedCookie('cp_oneauth', $browser) : $this;
        $res = $req->getJson('/api/v1/auth/oneauth/start')->assertOk();
        $cookie = $res->getCookie('cp_oneauth', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/api/v1/auth/oneauth', $cookie->getPath());
        $this->assertSame('lax', $cookie->getSameSite());
        parse_str(parse_url($res->json('data.url'), PHP_URL_QUERY), $q);

        return [$q['state'], $q['nonce'], $cookie->getValue(), $q];
    }

    private function idToken(string $nonce, array $claims = [], string $iss = self::ACCOUNT, $key = null): void
    {
        $this->idToken = $this->jwt(array_replace([
            'iss' => $iss, 'aud' => 'cloudpanel', 'sub' => 'ws|alice', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $nonce,
            'email' => 'alice@example.test', 'email_verified' => true, 'sid' => 'sid-1', 'amr' => ['pwd'],
        ], $claims), $key);
    }

    private function back(string $state, string $browser, array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/callback', ['state' => $state, 'code' => 'the-code'] + $extra);
    }

    /** A staff member (super_admin) linked to ws|alice. */
    private function linkedStaff(string $email = 'alice@example.test', string $issuer = self::ACCOUNT): User
    {
        [$user] = $this->org('super_admin');
        $user->forceFill(['email' => $email])->save();
        OneAuthIdentityLink::create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => 'ws|alice', 'linked_via' => 'own', 'linked_at' => now()]);

        return $user->fresh();
    }

    // ── Settings and the start ──────────────────────────────────────────────

    public function test_default_policy_is_local_and_changes_nothing(): void
    {
        config(['services.oneauth.policy' => env('ONEAUTH_POLICY_UNSET')]); // unset → local
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonPath('data.oneauth.enabled', false)->assertJsonPath('data.oneauth.policy', 'local');
        $this->getJson('/api/v1/auth/oneauth/start')->assertNotFound();
        [$u, , $t] = $this->org();
        $this->api($t)->getJson('/api/v1/me/oneauth')->assertOk()->assertJsonPath('data.offered', false)->assertJsonPath('data.link', null);
        $this->api($t)->postJson('/api/v1/me/oneauth/link')->assertNotFound();
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password'])->assertOk();
    }

    public function test_unset_client_is_local_whatever_the_policy(): void
    {
        $this->configure(['client_secret' => null, 'policy' => 'oneauth_required']);
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.enabled', false)->assertJsonPath('data.oneauth.policy', 'local');
    }

    public function test_start_uses_pkce_and_stores_only_the_state_hash(): void
    {
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.enabled', true)->assertJsonPath('data.oneauth.policy', 'oneauth_optional');
        [$state, $nonce, , $q] = $this->begin();
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('cloudpanel', $q['client_id']);
        $this->assertSame('https://panel.test/auth/oneauth/callback', $q['redirect_uri']);
        $this->assertSame('openid email profile', $q['scope']);
        $row = DB::table('oneauth_flows')->first();
        $this->assertSame(hash('sha256', $state), $row->state_hash);
        $this->assertStringNotContainsString($nonce, json_encode($row));
        $this->assertStringNotContainsString($state, json_encode($row));
    }

    // ── Signing in ──────────────────────────────────────────────────────────

    public function test_linked_staff_signs_in_and_the_session_is_marked(): void
    {
        $staff = $this->linkedStaff();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $token = $this->back($state, $browser)->assertOk()->json('data.token');
        $this->assertNotEmpty($token);
        // PKCE and client_secret_basic at the token endpoint.
        $this->assertSame(43, strlen($this->tokenRequest['body']['code_verifier']));
        $this->assertSame('Basic '.base64_encode('cloudpanel:secret'), $this->tokenRequest['auth']);
        $t = AccessToken::findOrFail(explode('|', $token)[0]);
        $this->assertTrue((bool) $t->oneauth_session);
        $this->assertSame('sid-1', $t->oneauth_sid);
        $this->assertSame('ws|alice', $t->oneauth_subject);
        $this->assertNotNull(OneAuthIdentityLink::where('user_id', $staff->id)->value('last_login_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'user_id' => $staff->id]);
        // Single use.
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.code', 'oneauth_expired');
    }

    public function test_the_flow_is_bound_to_the_browser_and_expires(): void
    {
        $this->linkedStaff();
        [$state, $nonce] = $this->begin();
        $this->idToken($nonce);
        $this->back($state, str_repeat('x', 43))->assertForbidden()->assertJsonPath('error.reason', 'bad_state');
        $this->withoutCookie('cp_oneauth');

        [$state2, $nonce2, $browser2] = $this->begin();
        $this->idToken($nonce2);
        $this->travel(11)->minutes();
        $this->back($state2, $browser2)->assertForbidden()->assertJsonPath('error.reason', 'bad_state');
    }

    private function withoutCookie(string $name): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }

    public function test_both_worksuite_addresses_are_one_identity(): void
    {
        // Linked under the account issuer; the panel now signs in through the auth issuer.
        $staff = $this->linkedStaff();
        $this->configure(['issuer' => self::AUTH]);
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, [], self::AUTH);
        $this->back($state, $browser, ['iss' => self::AUTH])->assertOk();
        $this->assertSame(1, OneAuthIdentityLink::count());
        $this->assertSame(1, AccessToken::where('tokenable_id', $staff->id)->where('oneauth_session', true)->count());
    }

    public function test_id_token_checks(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class); // many sign-ins in one test
        $this->linkedStaff();
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cases = [
            'bad_signature' => [[], self::ACCOUNT, $other],
            'wrong_audience' => [['aud' => 'someone-else'], self::ACCOUNT, null],
            'expired' => [['exp' => time() - 3600], self::ACCOUNT, null],
            'stale' => [['iat' => time() - 3600], self::ACCOUNT, null],
            'bad_nonce' => [['nonce' => 'not-it'], self::ACCOUNT, null],
            'no_subject' => [['sub' => ''], self::ACCOUNT, null],
            'wrong_audience_azp' => [['aud' => ['cloudpanel', 'x'], 'azp' => 'x'], self::ACCOUNT, null],
        ];
        foreach ($cases as $reason => [$claims, $iss, $key]) {
            [$state, $nonce, $browser] = $this->begin();
            $this->idToken($nonce, $claims, $iss, $key);
            $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.reason', str_replace('_azp', '', $reason));
        }
        // An id_token from the other WorkSuite address than the flow's own is not the flow's.
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, [], self::AUTH);
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.reason', 'bad_signature');
        // RFC 9207: the authorization response's iss must be the flow's.
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $this->back($state, $browser, ['iss' => 'https://evil.test'])->assertForbidden()->assertJsonPath('error.reason', 'wrong_issuer');
        $this->assertSame(0, AccessToken::where('oneauth_session', true)->count());
    }

    // ── Linking rules ───────────────────────────────────────────────────────

    public function test_first_sign_in_links_only_after_the_current_password(): void
    {
        [$user] = $this->org('super_admin');
        $user->forceFill(['email' => 'alice@example.test'])->save();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['email' => 'Alice@Example.test']);
        $res = $this->back($state, $browser)->assertStatus(409)->assertJsonPath('error.code', 'oneauth_link_required')->assertJsonPath('error.email', 'alice@example.test');
        $pending = $res->json('error.pending');
        $this->assertSame(0, OneAuthIdentityLink::count()); // never by matching the email alone
        $this->assertSame(0, AccessToken::where('tokenable_id', $user->id)->where('oneauth_session', true)->count());

        // Another browser cannot use the pending link.
        $this->withUnencryptedCookie('cp_oneauth', str_repeat('y', 43))->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('error.code', 'oneauth_expired');
        // A wrong password does not link.
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'wrong'])->assertStatus(401);
        $this->assertSame(0, OneAuthIdentityLink::count());
        // The right one links and signs in.
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password'])->assertOk()->assertJsonStructure(['data' => ['token']]);
        $link = OneAuthIdentityLink::firstOrFail();
        $this->assertSame([$user->id, self::ACCOUNT, 'ws|alice', 'first_sign_in'], [$link->user_id, $link->issuer, $link->subject, $link->linked_via]);
        $this->assertSame(1, AccessToken::where('tokenable_id', $user->id)->where('oneauth_session', true)->where('oneauth_subject', 'ws|alice')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.oneauth_linked', 'user_id' => $user->id]);
        // Single use.
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password'])->assertForbidden();
    }

    public function test_first_link_with_two_factor_needs_the_code_too(): void
    {
        [$user] = $this->org('super_admin');
        $user->forceFill(['email' => 'alice@example.test', 'mfa_enabled' => true, 'mfa_secret' => Totp::generateSecret()])->save();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $pending = $this->back($state, $browser)->assertStatus(409)->assertJsonPath('error.mfa_required', true)->json('error.pending');
        $c = $this->withUnencryptedCookie('cp_oneauth', $browser);
        $c->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password'])->assertStatus(401)->assertJsonPath('error.mfa_required', true);
        $this->assertSame(0, OneAuthIdentityLink::count());
        $c->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password', 'otp' => Totp::code($user->fresh()->mfa_secret)])->assertOk();
        $this->assertSame(1, OneAuthIdentityLink::count());
    }

    public function test_refusals_create_and_link_nobody(): void
    {
        $users = User::count();
        // No account with that email: nobody is created (no auto-created staff).
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['email' => 'nobody@example.test']);
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.reason', 'no_account');
        // Unverified email.
        [$user] = $this->org('super_admin');
        $user->forceFill(['email' => 'alice@example.test'])->save();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['email_verified' => false]);
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.reason', 'email_unverified');
        // The account is already linked to another WorkSuite identity.
        OneAuthIdentityLink::create(['user_id' => $user->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|bob', 'linked_via' => 'own', 'linked_at' => now()]);
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.reason', 'linked_elsewhere');
        $this->assertSame($users + 1, User::count());
        $this->assertSame(1, OneAuthIdentityLink::count());
    }

    public function test_links_are_unique_both_ways(): void
    {
        [$a] = $this->org();
        [$b] = $this->org();
        OneAuthIdentityLink::create(['user_id' => $a->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|x', 'linked_via' => 'own', 'linked_at' => now()]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        OneAuthIdentityLink::create(['user_id' => $b->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|x', 'linked_via' => 'own', 'linked_at' => now()]);
    }

    public function test_one_link_per_user(): void
    {
        [$a] = $this->org();
        OneAuthIdentityLink::create(['user_id' => $a->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|x', 'linked_via' => 'own', 'linked_at' => now()]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        OneAuthIdentityLink::create(['user_id' => $a->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|y', 'linked_via' => 'own', 'linked_at' => now()]);
    }

    public function test_signed_in_person_links_and_unlinks_their_own_account(): void
    {
        [$user, , $t] = $this->org();
        $user->forceFill(['email' => 'alice@example.test'])->save();
        $res = $this->api($t)->postJson('/api/v1/me/oneauth/link', ['return_to' => '/app/account'])->assertOk();
        $browser = $res->getCookie('cp_oneauth', false)->getValue();
        parse_str(parse_url($res->json('data.url'), PHP_URL_QUERY), $q);
        $this->assertSame('login', $q['prompt']);
        $this->idToken($q['nonce'], ['email' => 'ALICE@example.test']);
        $this->withHeaders(['Authorization' => ''])->back($q['state'], $browser)->assertOk()
            ->assertJsonPath('data.linked.email', 'alice@example.test')->assertJsonPath('data.return_to', '/app/account');
        $this->assertSame($user->id, OneAuthIdentityLink::where('subject', 'ws|alice')->value('user_id'));
        $this->api($t)->getJson('/api/v1/me/oneauth')->assertJsonPath('data.link.linked_via', 'own')->assertJsonPath('data.can_unlink', true);
        $this->api($t)->postJson('/api/v1/me/oneauth/link')->assertStatus(409);

        $this->api($t)->deleteJson('/api/v1/me/oneauth')->assertOk()->assertJsonPath('data.link', null);
        $this->assertSame(0, OneAuthIdentityLink::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.oneauth_unlinked', 'user_id' => $user->id]);
    }

    public function test_linking_needs_the_accounts_own_verified_email_and_a_free_identity(): void
    {
        [$user, , $t] = $this->org();
        $start = function () use ($t) {
            $res = $this->api($t)->postJson('/api/v1/me/oneauth/link')->assertOk();
            parse_str(parse_url($res->json('data.url'), PHP_URL_QUERY), $q);

            return [$q, $res->getCookie('cp_oneauth', false)->getValue()];
        };
        [$q, $browser] = $start();
        $this->idToken($q['nonce'], ['email' => 'someone-else@example.test']);
        $this->back($q['state'], $browser)->assertForbidden()->assertJsonPath('error.reason', 'email_mismatch');

        [$other] = $this->org();
        OneAuthIdentityLink::create(['user_id' => $other->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|alice', 'linked_via' => 'own', 'linked_at' => now()]);
        [$q, $browser] = $start();
        $this->idToken($q['nonce'], ['email' => $user->email]);
        $this->back($q['state'], $browser)->assertForbidden()->assertJsonPath('error.reason', 'identity_taken');
        $this->assertNull(OneAuthIdentityLink::where('user_id', $user->id)->first());
    }

    // ── Customers and organisations ─────────────────────────────────────────

    public function test_customer_signs_in_to_the_mapped_organisation_only(): void
    {
        [$owner, $org] = $this->org('owner');
        $owner->forceFill(['email' => 'alice@example.test'])->save();
        OneAuthIdentityLink::create(['user_id' => $owner->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|alice', 'linked_via' => 'own', 'linked_at' => now()]);

        // org_id absent, or not mapped: the normal "no access" path.
        foreach ([[], ['org_id' => 'org_unmapped']] as $claims) {
            [$state, $nonce, $browser] = $this->begin();
            $this->idToken($nonce, $claims);
            $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.code', 'oneauth_no_access');
        }
        // Mapped to an organisation the person is not in.
        [, $otherOrg] = $this->org('owner');
        $this->artisan('oneauth:org-link', ['organization' => $otherOrg->slug, 'org_id' => 'org_other'])->assertSuccessful();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['org_id' => 'org_other']);
        $this->back($state, $browser)->assertForbidden()->assertJsonPath('error.code', 'oneauth_no_access');

        // Mapped to their own organisation: signed in there.
        $this->artisan('oneauth:org-link', ['organization' => $org->id, 'org_id' => 'org_acme'])->assertSuccessful();
        $this->artisan('oneauth:org-link', ['organization' => $org->id, 'org_id' => 'org_other'])->assertFailed(); // one mapping per OneAuth org
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['org_id' => 'org_acme']);
        $this->back($state, $browser)->assertOk();
        $this->assertSame($org->id, $owner->fresh()->current_organization_id);
    }

    public function test_an_open_invitation_in_the_mapped_organisation_is_accepted(): void
    {
        [, $org] = $this->org('owner');
        $org->forceFill(['oneauth_org_id' => 'org_acme'])->save();
        $invitee = User::create(['name' => 'Inv', 'email' => 'alice@example.test', 'password' => 'password']);
        Membership::create(['organization_id' => $org->id, 'user_id' => $invitee->id, 'role' => 'developer', 'status' => 'invited', 'invite_token_hash' => str_repeat('a', 64)]);
        OneAuthIdentityLink::create(['user_id' => $invitee->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|alice', 'linked_via' => 'own', 'linked_at' => now()]);
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['org_id' => 'org_acme']);
        $this->back($state, $browser)->assertOk();
        $m = Membership::allTenants()->where('user_id', $invitee->id)->first();
        $this->assertSame('active', $m->status);
        $this->assertNull($m->invite_token_hash);
    }

    // ── The panel's second step ─────────────────────────────────────────────

    public function test_two_factor_stays_unless_trusted_idp_mfa(): void
    {
        $staff = $this->linkedStaff();
        $staff->forceFill(['mfa_enabled' => true, 'mfa_secret' => Totp::generateSecret()])->save();

        // OneAuth used MFA, but trusting it is off by default: asked.
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['amr' => ['pwd', 'mfa']]);
        $ticket = $this->back($state, $browser)->assertStatus(401)->assertJsonPath('error.mfa_required', true)->json('error.ticket');
        // The ticket is bound to the browser.
        $this->withUnencryptedCookie('cp_oneauth', str_repeat('z', 43))->postJson('/api/v1/auth/oneauth/second-factor', ['ticket' => $ticket, 'otp' => Totp::code($staff->mfa_secret)])->assertForbidden();
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/second-factor', ['ticket' => $ticket, 'otp' => '000000'])->assertStatus(401);
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/second-factor', ['ticket' => $ticket, 'otp' => Totp::code($staff->mfa_secret)])->assertOk();
        $this->assertSame(1, AccessToken::where('tokenable_id', $staff->id)->where('oneauth_session', true)->count());

        // Trusted, and amr has mfa: not asked.
        config(['services.oneauth.trust_idp_mfa' => true]);
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['amr' => ['pwd', 'mfa']]);
        $this->back($state, $browser)->assertOk();
        // Trusted, but amr without mfa: asked.
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce, ['amr' => ['pwd', 'otp']]);
        $this->back($state, $browser)->assertStatus(401)->assertJsonPath('error.mfa_required', true);
    }

    // ── Policy and break-glass ──────────────────────────────────────────────

    public function test_required_refuses_local_sign_in_except_break_glass(): void
    {
        [$admin] = $this->org('super_admin');
        [$customer] = $this->org('owner');
        $this->configure(['policy' => 'oneauth_required', 'breakglass' => strtoupper($admin->email).', not-an-email']);
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.policy', 'oneauth_required');
        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertForbidden()->assertJsonPath('error.code', 'oneauth_required');
        $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
        // No reset link either for those who must use WorkSuite.
        \Illuminate\Support\Facades\Mail::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $customer->email])->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $customer->email)->count());
        // Unlinking is refused for them (they would have no way back in); break-glass may.
        OneAuthIdentityLink::create(['user_id' => $customer->id, 'issuer' => self::ACCOUNT, 'subject' => 'ws|c', 'linked_via' => 'own', 'linked_at' => now()]);
        $t = $this->tokenFor($customer);
        $this->api($t)->getJson('/api/v1/me/oneauth')->assertJsonPath('data.can_unlink', false);
        $this->api($t)->deleteJson('/api/v1/me/oneauth')->assertForbidden();
    }

    public function test_required_without_a_usable_break_glass_account_is_preferred(): void
    {
        [$customer] = $this->org('owner');
        $this->configure(['policy' => 'oneauth_required', 'breakglass' => 'gone@example.test']);
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.policy', 'oneauth_preferred');
        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();
    }

    public function test_preferred_and_optional_keep_passwords(): void
    {
        [$u] = $this->org();
        foreach (['oneauth_optional', 'oneauth_preferred'] as $p) {
            $this->configure(['policy' => $p]);
            $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.policy', $p)->assertJsonPath('data.oneauth.enabled', true);
            $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password'])->assertOk();
        }
        $this->configure(['policy' => 'nonsense']);
        $this->getJson('/api/v1/auth/config')->assertJsonPath('data.oneauth.policy', 'local');
    }

    public function test_required_still_lets_a_pending_link_be_confirmed_with_the_password(): void
    {
        [$admin] = $this->org('super_admin');
        [$user] = $this->org('super_admin');
        $user->forceFill(['email' => 'alice@example.test'])->save();
        $this->configure(['policy' => 'oneauth_required', 'breakglass' => $admin->email]);
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $pending = $this->back($state, $browser)->assertStatus(409)->json('error.pending');
        $this->withUnencryptedCookie('cp_oneauth', $browser)->postJson('/api/v1/auth/oneauth/confirm-link', ['pending' => $pending, 'password' => 'password'])->assertOk();
    }

    // ── Back-channel logout ─────────────────────────────────────────────────

    private function logoutToken(array $claims = []): string
    {
        return $this->jwt(array_replace(['iss' => self::AUTH, 'aud' => 'cloudpanel', 'iat' => time(), 'jti' => bin2hex(random_bytes(8)),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []], 'sid' => 'sid-1'], $claims));
    }

    public function test_back_channel_logout_ends_only_sessions_opened_through_oneauth(): void
    {
        $staff = $this->linkedStaff();
        [$state, $nonce, $browser] = $this->begin();
        $this->idToken($nonce);
        $oneauthToken = $this->back($state, $browser)->assertOk()->json('data.token');
        $passwordToken = $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk()->json('data.token');
        $this->assertSame(1, AccessToken::where('tokenable_id', $staff->id)->where('oneauth_session', true)->count());

        // A bad token, and another session's sid, end nothing.
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $this->logoutToken(['aud' => 'other'])])->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $this->logoutToken(['nonce' => 'n'])])->assertStatus(400);
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $this->logoutToken(['sid' => 'sid-other'])])->assertOk();
        $this->assertSame(1, AccessToken::where('tokenable_id', $staff->id)->where('oneauth_session', true)->count());

        // Under either WorkSuite address, by sid.
        $tok = $this->logoutToken();
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $tok])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(0, AccessToken::where('tokenable_id', $staff->id)->where('oneauth_session', true)->count());
        $this->api($oneauthToken)->getJson('/api/v1/me')->assertStatus(401);
        $this->api($passwordToken)->getJson('/api/v1/me')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.oneauth_backchannel_logout']);
        // Replay is refused.
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $tok])->assertStatus(400);
    }

    public function test_back_channel_logout_by_subject(): void
    {
        $this->linkedStaff();
        foreach (['sid-a', 'sid-b'] as $sid) {
            [$state, $nonce, $browser] = $this->begin();
            $this->idToken($nonce, ['sid' => $sid]);
            $this->back($state, $browser)->assertOk();
        }
        $this->assertSame(2, AccessToken::where('oneauth_subject', 'ws|alice')->count());
        $this->post('/api/v1/auth/oneauth/backchannel-logout', ['logout_token' => $this->logoutToken(['sid' => null, 'sub' => 'ws|alice'])])->assertOk();
        $this->assertSame(0, AccessToken::where('oneauth_subject', 'ws|alice')->count());
    }
}
