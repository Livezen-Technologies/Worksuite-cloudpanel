<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Support\Tenant;
use App\Support\WorkSuite\Jwks;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** WorkSuite OneAuth access tokens and API Manager identity assertions (docs/worksuite-integration.md). */
class WorkSuiteAuthTest extends TestCase
{
    private const ISSUER = 'https://auth.worksuitecloud.com/t/acme';

    private const GATEWAY = 'https://api.worksuitecloud.com';

    private \OpenSSLAsymmetricKey $rsa;

    private \OpenSSLAsymmetricKey $ec;

    private array $jwks = [];

    private int $fetches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->jwks = [
            self::ISSUER.'/oauth/jwks' => ['keys' => [$this->jwk($this->rsa, 'oa-1')]],
            self::GATEWAY.'/.well-known/apim-gateway-jwks.json' => ['keys' => [$this->jwk($this->ec, 'gw-1')]],
        ];
        Jwks::$fetcher = function (string $url) {
            $this->fetches++;

            return $this->jwks[$url] ?? [];
        };
        config([
            'worksuite.oneauth.enabled' => true,
            'worksuite.oneauth.issuers' => ['https://auth.worksuitecloud.com/t/*'],
            'worksuite.oneauth.audience' => 'cloudpanel',
            'worksuite.oneauth.first_party_clients' => ['cloudpanel-web'],
            'worksuite.gateway.enabled' => true,
            'worksuite.gateway.issuer' => self::GATEWAY,
            'worksuite.gateway.audience' => 'cloudpanel',
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Jwks::$fetcher = null;
        parent::tearDown();
    }

    private function jwk(\OpenSSLAsymmetricKey $key, string $kid): array
    {
        $d = openssl_pkey_get_details($key);
        $b = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        return isset($d['rsa'])
            ? ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'n' => $b($d['rsa']['n']), 'e' => $b($d['rsa']['e'])]
            : ['kty' => 'EC', 'kid' => $kid, 'use' => 'sig', 'crv' => 'P-256', 'x' => $b(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => $b(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))];
    }

    private function pem(\OpenSSLAsymmetricKey $key): string
    {
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    /** A linked organisation and user; returns [user, org]. */
    private function linked(string $role = 'owner', string $subject = 'usr_01ann'): array
    {
        [$user, $org] = $this->org($role);
        $org->forceFill(['oneauth_tenant_id' => 'ten_acme'])->save();
        $user->forceFill(['oneauth_subject' => $subject])->save();

        return [$user->fresh(), $org->fresh()];
    }

    private function accessToken(array $claims = [], array $header = []): string
    {
        $now = time();

        return JWT::encode(array_merge([
            'iss' => self::ISSUER, 'sub' => 'usr_01ann', 'aud' => ['cloudpanel', self::ISSUER.'/oauth/userinfo'],
            'client_id' => 'cloudpanel-web', 'scope' => 'openid profile email worksuite', 'jti' => Str::random(12),
            'iat' => $now, 'nbf' => $now, 'exp' => $now + 300, 'tenant_id' => 'ten_acme', 'sid' => 'sid_1',
            'auth_time' => $now, 'acr' => 'urn:worksuite:acr:1fa', 'amr' => ['pwd'],
        ], $claims), $this->pem($this->rsa), 'RS256', $header['kid'] ?? 'oa-1', array_merge(['typ' => 'at+jwt'], $header));
    }

    private function assertion(string $method, string $path, array $claims = [], array $header = [], ?\OpenSSLAsymmetricKey $key = null): string
    {
        $now = time();

        return JWT::encode(array_merge([
            'iss' => self::GATEWAY, 'aud' => 'cloudpanel', 'iat' => $now, 'exp' => $now + 30,
            'jti' => 'req_'.Str::random(10).':1', 'htm' => $method, 'htp' => $path,
            'sub' => 'usr_01ann', 'sub_type' => 'user', 'org' => 'ten_acme', 'cred' => 'c1', 'cred_type' => 'oauth_app',
            'client_id' => 'wsc_cli', 'scopes' => ['cloudpanel.read'], 'api' => 'cloudpanel.v1',
        ], $claims), $this->pem($key ?? $this->ec), 'ES256', $header['kid'] ?? 'gw-1', array_merge(['typ' => 'wsapi-gateway+jwt'], $header));
    }

    private function as(string $authorization): static
    {
        app(Tenant::class)->set(null);
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => $authorization, 'Accept' => 'application/json']);
    }

    public function test_oneauth_token_signs_in_a_linked_user(): void
    {
        [, $org] = $this->linked();
        $this->as('Bearer '.$this->accessToken())->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.organization.id', $org->id);
        // Logging out of the panel with a OneAuth token is harmless (the session ends at OneAuth).
        $this->as('Bearer '.$this->accessToken())->postJson('/api/v1/auth/logout')->assertNoContent();
    }

    public function test_oneauth_token_claims_are_checked(): void
    {
        $this->linked();
        $cases = [
            'audience' => $this->accessToken(['aud' => 'someone-else']),
            'issuer' => $this->accessToken(['iss' => 'https://evil.example/t/acme']),
            'expired' => $this->accessToken(['exp' => time() - 3600, 'iat' => time() - 4000, 'nbf' => time() - 4000]),
            'no tenant' => $this->accessToken(['tenant_id' => null]),
            'typ' => $this->accessToken([], ['typ' => 'JWT']),
        ];
        foreach ($cases as $name => $jwt) {
            $this->as('Bearer '.$jwt)->getJson('/api/v1/me')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        }
        // Signed by a key that is not in the issuer's JWKS.
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $forged = JWT::encode(['iss' => self::ISSUER, 'sub' => 'usr_01ann', 'aud' => 'cloudpanel', 'tenant_id' => 'ten_acme', 'exp' => time() + 60], $this->pem($other), 'RS256', 'oa-1', ['typ' => 'at+jwt']);
        $this->as('Bearer '.$forged)->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_unknown_kid_refetches_the_jwks_once(): void
    {
        $this->linked();
        $this->as('Bearer '.$this->accessToken())->getJson('/api/v1/me')->assertOk();
        $rotated = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->jwks[self::ISSUER.'/oauth/jwks']['keys'][] = $this->jwk($rotated, 'oa-2');
        $this->rsa = $rotated;
        $before = $this->fetches;
        $this->as('Bearer '.$this->accessToken([], ['kid' => 'oa-2']))->getJson('/api/v1/me')->assertOk();
        $this->assertSame($before + 1, $this->fetches);
    }

    public function test_oneauth_is_off_by_default_and_unlinked_tenants_are_refused(): void
    {
        $this->linked();
        $this->as('Bearer '.$this->accessToken(['tenant_id' => 'ten_other']))->getJson('/api/v1/me')->assertStatus(403);
        config(['worksuite.oneauth.enabled' => false]);
        $this->as('Bearer '.$this->accessToken())->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_first_sign_in_links_an_existing_member_by_verified_email(): void
    {
        [$user, $org] = $this->org('developer');
        $org->forceFill(['oneauth_tenant_id' => 'ten_acme'])->save();
        Http::fake([self::ISSUER.'/oauth/userinfo' => Http::response(['sub' => 'usr_02dev', 'email' => strtoupper($user->email), 'email_verified' => true])]);

        $this->as('Bearer '.$this->accessToken(['sub' => 'usr_02dev']))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', 'developer');
        $this->assertSame('usr_02dev', $user->fresh()->oneauth_subject);
    }

    public function test_unverified_email_does_not_link(): void
    {
        [$user, $org] = $this->org();
        $org->forceFill(['oneauth_tenant_id' => 'ten_acme'])->save();
        Http::fake([self::ISSUER.'/oauth/userinfo' => Http::response(['sub' => 'usr_03', 'email' => $user->email, 'email_verified' => false])]);

        $this->as('Bearer '.$this->accessToken(['sub' => 'usr_03']))->getJson('/api/v1/me')->assertStatus(403);
        $this->assertNull($user->fresh()->oneauth_subject);
    }

    public function test_other_clients_are_limited_to_their_cloudpanel_scopes(): void
    {
        $this->linked();
        $this->as('Bearer '.$this->accessToken(['client_id' => 'third-party']))->getJson('/api/v1/servers')->assertStatus(403);
        $this->as('Bearer '.$this->accessToken(['client_id' => 'third-party', 'scope' => 'openid cloudpanel.read']))->getJson('/api/v1/servers')->assertOk();
        $this->as('Bearer '.$this->accessToken(['client_id' => 'third-party', 'scope' => 'cloudpanel.read']))
            ->postJson('/api/v1/servers', ['name' => 'x'])->assertStatus(403);
    }

    public function test_oneauth_mfa_satisfies_an_organisation_mfa_requirement(): void
    {
        [, $org] = $this->linked();
        $org->forceFill(['settings' => ['security' => ['require_mfa' => true]]])->save();
        $this->as('Bearer '.$this->accessToken())->getJson('/api/v1/servers')->assertStatus(403);
        $this->as('Bearer '.$this->accessToken(['acr' => 'urn:worksuite:acr:mfa', 'amr' => ['pwd', 'otp']]))->getJson('/api/v1/servers')->assertOk();
    }

    public function test_gateway_assertion_is_accepted_once(): void
    {
        $this->linked();
        $jwt = $this->assertion('GET', '/api/v1/servers');
        $this->as('WS-API-Gateway '.$jwt)->getJson('/api/v1/servers')->assertOk();
        $this->as('WS-API-Gateway '.$jwt)->getJson('/api/v1/servers')->assertStatus(401)->assertJsonPath('error.message', 'Gateway assertion was already used.');
    }

    public function test_gateway_scopes_limit_what_the_caller_may_do(): void
    {
        $this->linked();
        $this->as('WS-API-Gateway '.$this->assertion('POST', '/api/v1/servers'))->postJson('/api/v1/servers', ['name' => 'x'])->assertStatus(403);
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers', ['scopes' => []]))->getJson('/api/v1/servers')->assertStatus(403);
    }

    public function test_gateway_assertion_checks(): void
    {
        $this->linked();
        $now = time();
        $cases = [
            'path' => $this->assertion('GET', '/api/v1/containers'),
            'method' => $this->assertion('POST', '/api/v1/servers'),
            'audience' => $this->assertion('GET', '/api/v1/servers', ['aud' => 'worksuite-cloud']),
            'issuer' => $this->assertion('GET', '/api/v1/servers', ['iss' => 'https://evil.example']),
            'lifetime' => $this->assertion('GET', '/api/v1/servers', ['iat' => $now, 'exp' => $now + 120]),
            'expired' => $this->assertion('GET', '/api/v1/servers', ['iat' => $now - 120, 'exp' => $now - 90]),
            'future iat' => $this->assertion('GET', '/api/v1/servers', ['iat' => $now + 120, 'exp' => $now + 150]),
            'no jti' => $this->assertion('GET', '/api/v1/servers', ['jti' => '']),
            'typ' => $this->assertion('GET', '/api/v1/servers', [], ['typ' => 'JWT']),
            'anonymous' => $this->assertion('GET', '/api/v1/servers', ['sub_type' => 'anonymous', 'org' => null, 'sub' => null]),
            'key' => $this->assertion('GET', '/api/v1/servers', [], [], openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])),
        ];
        foreach ($cases as $name => $jwt) {
            $res = $this->as('WS-API-Gateway '.$jwt)->getJson('/api/v1/servers');
            $this->assertSame(401, $res->status(), "{$name}: ".$res->getContent());
        }
        // Within the 30 s leeway, a just-expired assertion still passes.
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers', ['iat' => $now - 40, 'exp' => $now - 10]))->getJson('/api/v1/servers')->assertOk();
    }

    public function test_gateway_is_off_by_default(): void
    {
        $this->linked();
        config(['worksuite.gateway.enabled' => false]);
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers'))->getJson('/api/v1/servers')->assertStatus(401);
    }

    public function test_gateway_credentials_map_to_a_linked_service_user(): void
    {
        [, $org] = $this->linked();
        $claims = ['sub' => 'cred:0193abc', 'sub_type' => 'credential', 'cred_type' => 'api_key', 'client_id' => null];
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers', $claims))->getJson('/api/v1/servers')->assertStatus(403);

        [$service] = $this->member($org, 'viewer');
        $service->forceFill(['oneauth_subject' => 'cred:0193abc'])->save();
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers', $claims))->getJson('/api/v1/servers')->assertOk();
    }

    public function test_local_login_can_be_switched_off(): void
    {
        $this->getJson('/api/v1/auth/methods')->assertOk()->assertJsonPath('data.oneauth', true)->assertJsonPath('data.local_login', true);
        config(['worksuite.local_login' => false]);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.test', 'password' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/auth/register', ['name' => 'A', 'email' => 'a@example.test', 'password' => 'secret-pass', 'organization' => 'A'])->assertStatus(403);
        $this->assertSame(0, User::where('email', 'a@example.test')->count());
        // Existing panel tokens keep working.
        [, , $token] = $this->org();
        $this->api($token)->getJson('/api/v1/me')->assertOk();
        $this->assertInstanceOf(Organization::class, Organization::first());
    }

    public function test_auth_methods_names_the_browser_client_and_audience(): void
    {
        $this->getJson('/api/v1/auth/methods')->assertOk()
            ->assertJsonPath('data.oneauth_client.issuer', 'https://auth.worksuitecloud.com/t/worksuite')
            ->assertJsonPath('data.oneauth_client.client_id', 'cloudpanel-web')
            ->assertJsonPath('data.oneauth_client.audience', 'cloudpanel');
        config(['worksuite.oneauth.enabled' => false]);
        $this->getJson('/api/v1/auth/methods')->assertOk()->assertJsonPath('data.oneauth', false)->assertJsonPath('data.oneauth_client', null);
    }

    public function test_unknown_kids_refetch_at_most_once_a_minute(): void
    {
        $this->linked();
        $this->as('Bearer '.$this->accessToken())->getJson('/api/v1/me')->assertOk();
        $before = $this->fetches;
        $this->as('Bearer '.$this->accessToken([], ['kid' => 'made-up-1']))->getJson('/api/v1/me')->assertStatus(401);
        $this->as('Bearer '.$this->accessToken([], ['kid' => 'made-up-2']))->getJson('/api/v1/me')->assertStatus(401);
        $this->assertSame($before + 1, $this->fetches);
    }

    public function test_gateway_assertions_only_from_trusted_networks_when_configured(): void
    {
        $this->linked();
        config(['worksuite.gateway.trusted_networks' => ['10.20.0.0/16']]);
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers'))->getJson('/api/v1/servers')->assertStatus(401);
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.3.4']);
        $this->as('WS-API-Gateway '.$this->assertion('GET', '/api/v1/servers'))->getJson('/api/v1/servers')->assertOk();
    }
}
