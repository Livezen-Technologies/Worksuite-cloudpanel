<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** OneAuth sign-in for every panel account (ONEAUTH_SIGNIN_ENABLED): PKCE, id_token checks and the linking rules. */
class OneAuthSignInTest extends TestCase
{
    private const ISS = 'https://auth.worksuitecloud.test/t/worksuite';

    private $key;

    public string $pendingIdToken = '';

    public array $tokenBody = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.oneauth' => ['enabled' => true, 'issuer' => self::ISS, 'client_id' => 'cloudpanel-web', 'client_secret' => '', 'scopes' => 'openid email profile']]);
        config(['platform.panel_url' => 'https://panel.test']);
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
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

    /** Starts a flow, prepares the id_token OneAuth will return and gives back the state. */
    private function begin(array $claims = [], $signWith = null): string
    {
        Cache::flush();
        $d = openssl_pkey_get_details($this->key)['rsa'];
        Http::fake([
            self::ISS.'/.well-known/openid-configuration' => Http::response(['issuer' => self::ISS, 'authorization_endpoint' => self::ISS.'/authorize', 'token_endpoint' => self::ISS.'/token', 'jwks_uri' => self::ISS.'/jwks']),
            self::ISS.'/jwks' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'alg' => 'RS256', 'use' => 'sig', 'n' => self::b64($d['n']), 'e' => self::b64($d['e'])]]]),
            self::ISS.'/token' => function ($req) {
                $this->tokenBody = $req->data();

                return Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->pendingIdToken]);
            },
        ]);
        $url = $this->getJson('/api/v1/auth/sso/oneauth')->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith(self::ISS.'/authorize?', $url);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('cloudpanel-web', $q['client_id']);
        $this->assertSame('https://panel.test/auth/sso/callback', $q['redirect_uri']);
        $this->pendingIdToken = $this->jwt(array_replace([
            'iss' => self::ISS, 'aud' => 'cloudpanel-web', 'sub' => 'usr_1', 'exp' => time() + 300, 'iat' => time(),
            'nonce' => $q['nonce'], 'email' => 'nobody@example.test', 'email_verified' => true, 'org_id' => 'org_1',
        ], $claims), $signWith);

        return $q['state'];
    }

    private function finish(string $state)
    {
        return $this->postJson('/api/v1/auth/sso/callback', ['state' => $state, 'code' => 'abc']);
    }

    public function test_off_by_default_hidden_and_refused(): void
    {
        config(['services.oneauth.enabled' => false]);
        $keys = array_column($this->getJson('/api/v1/auth/config')->assertOk()->json('data.sso'), 'key');
        $this->assertNotContains('oneauth', $keys);
        $this->getJson('/api/v1/auth/sso/oneauth')->assertStatus(404);
    }

    public function test_offered_when_enabled(): void
    {
        $this->getJson('/api/v1/auth/config')->assertOk()->assertJsonFragment(['key' => 'oneauth', 'label' => 'WorkSuite account']);
    }

    public function test_links_an_existing_account_on_a_verified_email_and_then_follows_the_subject(): void
    {
        [$owner] = $this->org('owner');
        $state = $this->begin(['email' => strtoupper($owner->email), 'sub' => 'usr_7']);
        $this->finish($state)->assertOk()->assertJsonStructure(['data' => ['token']]);
        // A public PKCE client: the verifier is sent, no secret.
        $this->assertArrayHasKey('code_verifier', $this->tokenBody);
        $this->assertArrayNotHasKey('client_secret', $this->tokenBody);
        $this->assertDatabaseHas('sso_identities', ['user_id' => $owner->id, 'provider' => 'oneauth', 'subject' => 'usr_7']);
        // The state is single-use.
        $this->finish($state)->assertStatus(422);
        // Later sign-ins follow the subject even when the OneAuth e-mail changed.
        $this->finish($this->begin(['email' => 'renamed@example.test', 'sub' => 'usr_7']))->assertOk();
    }

    public function test_an_unverified_email_or_an_unknown_one_never_links_or_creates(): void
    {
        [$owner] = $this->org('owner');
        $this->finish($this->begin(['email' => $owner->email, 'email_verified' => false]))->assertStatus(401);
        $this->finish($this->begin(['email' => 'stranger@example.test']))->assertStatus(401);
        $this->assertDatabaseMissing('users', ['email' => 'stranger@example.test']);
        $this->assertDatabaseMissing('sso_identities', ['provider' => 'oneauth']);
    }

    public function test_an_account_linked_to_another_subject_is_refused(): void
    {
        [$owner] = $this->org('owner');
        $this->finish($this->begin(['email' => $owner->email, 'sub' => 'usr_1']))->assertOk();
        $this->finish($this->begin(['email' => $owner->email, 'sub' => 'usr_2']))->assertStatus(403);
    }

    public function test_bad_id_tokens_are_refused(): void
    {
        [$owner] = $this->org('owner');
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        foreach ([
            [['email' => $owner->email], $other],                         // not signed by the issuer
            [['email' => $owner->email, 'aud' => 'someone-else'], null],  // another client
            [['email' => $owner->email, 'iss' => 'https://evil.test'], null],
            [['email' => $owner->email, 'exp' => time() - 3600], null],
            [['email' => $owner->email, 'nbf' => time() + 3600], null],
            [['email' => $owner->email, 'nonce' => 'replayed'], null],
        ] as [$claims, $key]) {
            $this->finish($this->begin($claims, $key))->assertStatus(401);
        }
        $this->assertDatabaseMissing('sso_identities', ['provider' => 'oneauth']);
    }

    public function test_the_person_can_turn_it_off_for_their_account(): void
    {
        [$owner] = $this->org('owner');
        \App\Models\SsoIdentity::create(['user_id' => $owner->id, 'provider' => 'oneauth', 'blocked_at' => now()]);
        $this->finish($this->begin(['email' => $owner->email]))->assertStatus(403);
    }
}
