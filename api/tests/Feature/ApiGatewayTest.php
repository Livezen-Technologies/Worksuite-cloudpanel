<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PartnerClient;
use App\Services\Auth\Gateway\GatewayAssertion;
use App\Services\Auth\Gateway\GatewayAuthenticator;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** API Management STEP 2: callers through the API gateway (WS-API-Gateway assertion, config/apim_gateway.php). */
class ApiGatewayTest extends TestCase
{
    private array $vectors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vectors = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/gateway/assertion-vectors.json'), true);
        config(['apim_gateway.enabled' => true, 'apim_gateway.trusted_cidrs' => '127.0.0.1/32, 10.10.0.0/16', 'apim_gateway.audience' => 'cloudpanel']);
        app(GatewayAuthenticator::class)->using(GatewayAssertion::staticKeys(GatewayAssertion::pemsFromJwks($this->vectors['jwks'])));
    }

    /** Signs an assertion with the vectors' test-only key (the gateway's job in production). */
    private function assertion(string $method, string $path, array $claims = []): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $h = $b64(json_encode(['alg' => 'ES256', 'typ' => 'wsapi-gateway+jwt', 'kid' => 'test-vector-1']));
        $p = $b64(json_encode(array_merge([
            'iss' => 'https://api.worksuitecloud.com', 'aud' => 'cloudpanel', 'iat' => time(), 'exp' => time() + 30,
            'jti' => 'req_'.Str::random(12).':1', 'htm' => $method, 'htp' => $path, 'sub' => 'dev|someone', 'sub_type' => 'user',
            'org' => 'console-org-1', 'project' => 'proj-1', 'env' => 'staging', 'cred' => 'cred-1', 'cred_type' => 'oauth_app',
            'client_id' => 'wsc_client', 'scopes' => [], 'api' => 'panel.v1', 'route' => 'route-1', 'region' => 'global', 'node' => 'gw-01',
        ], $claims)));
        openssl_sign("{$h}.{$p}", $der, openssl_pkey_get_private($this->vectors['test_only_key']['private_key_pem']), OPENSSL_ALGO_SHA256);
        // DER ECDSA-Sig-Value → raw r||s
        $off = 3;
        $rl = ord($der[$off]);
        $r = substr($der, $off + 1, $rl);
        $off += 1 + $rl + 1;
        $sl = ord($der[$off]);
        $s = substr($der, $off + 1, $sl);
        $raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);

        return "{$h}.{$p}.".$b64($raw);
    }

    private function gw(string $token, array $server = []): static
    {
        app(Tenant::class)->set(null);
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables($server)->withHeaders(['Authorization' => 'WS-API-Gateway '.$token, 'Accept' => 'application/json']);
    }

    private function linkedOwner(string $sub = 'dev|someone'): array
    {
        [$user, $org, $token] = $this->org();
        $user->forceFill(['wsc_sub' => $sub])->save();

        return [$user, $org, $token];
    }

    public function test_flag_off_refuses_the_scheme_and_leaves_sanctum_alone(): void
    {
        config(['apim_gateway.enabled' => false]);
        [, , $token] = $this->linkedOwner();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_DISABLED')->assertHeader('WWW-Authenticate', 'WS-API-Gateway');
        $this->api($token)->getJson('/api/v1/app/apps')->assertOk();
        // partner API too
        $this->gw($this->assertion('GET', '/partner/v1/summary'))->getJson('/partner/v1/summary')->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_DISABLED');
    }

    public function test_flag_on_keeps_direct_bearer_tokens_working(): void
    {
        [, , $token] = $this->linkedOwner();
        $this->api($token)->getJson('/api/v1/app/apps')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->getJson('/api/v1/app/apps')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_user_caller_maps_by_subject_and_scopes_limit_it(): void
    {
        $this->linkedOwner();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')->assertOk();
        // read scope: no writes (app.manage only for safe methods)
        $this->gw($this->assertion('POST', '/api/v1/app/git/keys', ['scopes' => ['panel.apps.read']]))
            ->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/app/git/keys', [])->assertForbidden();
        // no scope at all: deny by default
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => []]))->getJson('/api/v1/app/apps')->assertForbidden();
        // write scope passes authorization and reaches validation
        $this->gw($this->assertion('POST', '/api/v1/app/git/keys', ['scopes' => ['panel.apps.write']]))
            ->withHeader('Idempotency-Key', 'k2')->postJson('/api/v1/app/git/keys', [])->assertStatus(422);
    }

    public function test_user_scopes_are_intersected_with_the_role(): void
    {
        $this->linkedOwner(); // owners lack enterprise.deploy
        $this->gw($this->assertion('GET', '/api/v1/enterprise/options', ['scopes' => ['panel.enterprise.deploy']]))->getJson('/api/v1/enterprise/options')->assertForbidden();
    }

    public function test_user_caller_maps_through_the_oneauth_identity_link(): void
    {
        // Sign in with WorkSuite: the person's own link (either WorkSuite issuer) maps the gateway subject.
        [$user] = $this->org();
        \App\Models\OneAuthIdentityLink::create(['user_id' => $user->id, 'issuer' => 'https://account.worksuitecloud.com/oauth', 'subject' => 'dev|linked', 'linked_via' => 'own', 'linked_at' => now()]);
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['sub' => 'dev|linked', 'scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')->assertOk();
        // A link under an issuer that does not count here maps nobody, and nothing is linked by the lookup.
        \App\Models\OneAuthIdentityLink::where('user_id', $user->id)->update(['issuer' => 'https://elsewhere.test']);
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['sub' => 'dev|linked', 'scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
        $this->assertNull($user->fresh()->wsc_sub);
    }

    public function test_oneauth_link_wins_over_a_staff_wsc_sub_for_the_same_subject(): void
    {
        [$linked] = $this->org();
        [$legacy] = $this->linkedOwner('dev|both');
        \App\Models\OneAuthIdentityLink::create(['user_id' => $linked->id, 'issuer' => 'https://account.worksuitecloud.com/oauth', 'subject' => 'dev|both', 'linked_via' => 'own', 'linked_at' => now()]);
        $this->gw($this->assertion('GET', '/api/v1/me', ['sub' => 'dev|both', 'scopes' => ['panel.apps.read']]))->getJson('/api/v1/me')
            ->assertOk()->assertJsonPath('data.user.id', $linked->id);
        $this->assertNotSame($legacy->id, $linked->id);
    }

    public function test_unlinked_user_and_anonymous_are_refused(): void
    {
        $this->org();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['sub' => 'dev|nobody', 'scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['sub' => 'anonymous', 'sub_type' => 'anonymous']))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
        $this->assertDatabaseMissing('users', ['wsc_sub' => 'dev|nobody']);
    }

    public function test_credential_caller_maps_through_the_console_organisation(): void
    {
        [, $org] = $this->org();
        [$svc] = $this->member($org, 'enterprise_service');
        $claims = ['sub' => 'cred:cred-9', 'sub_type' => 'credential', 'cred' => 'cred-9', 'cred_type' => 'api_key', 'client_id' => '', 'org' => 'console-livezen'];
        // not linked yet
        $this->gw($this->assertion('GET', '/api/v1/enterprise/options', $claims + ['scopes' => ['panel.enterprise.read']]))->getJson('/api/v1/enterprise/options')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
        $this->artisan('apim:gateway-link', ['console_org' => 'console-livezen', 'organization' => $org->id, 'service_user' => $svc->email])->assertSuccessful();
        $this->gw($this->assertion('GET', '/api/v1/enterprise/options', $claims + ['scopes' => ['panel.enterprise.read']]))->getJson('/api/v1/enterprise/options')->assertOk();
        // .read is read-only
        $this->gw($this->assertion('POST', '/api/v1/enterprise/deployments', $claims + ['scopes' => ['panel.enterprise.read']]))
            ->withHeader('Idempotency-Key', 'e1')->postJson('/api/v1/enterprise/deployments', [])->assertForbidden();
        $this->gw($this->assertion('POST', '/api/v1/enterprise/deployments', $claims + ['scopes' => ['panel.enterprise.deploy']]))
            ->withHeader('Idempotency-Key', 'e2')->postJson('/api/v1/enterprise/deployments', [])->assertStatus(422);
    }

    public function test_untrusted_peer_and_spoofed_forwarded_for(): void
    {
        $this->linkedOwner();
        $t = $this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]);
        $this->gw($t, ['REMOTE_ADDR' => '203.0.113.9'])->getJson('/api/v1/app/apps')->assertStatus(401)->assertJsonPath('error.code', 'untrusted_peer');
        $this->gw($t, ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'])->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'untrusted_peer');
        config(['apim_gateway.trusted_cidrs' => '']);
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'untrusted_peer');
    }

    public function test_replay_is_refused(): void
    {
        $this->linkedOwner();
        $t = $this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]);
        $this->gw($t)->getJson('/api/v1/app/apps')->assertOk();
        $this->gw($t)->getJson('/api/v1/app/apps')->assertStatus(401)->assertJsonPath('error.code', 'replay');
    }

    public function test_htp_is_the_rewritten_app_path(): void
    {
        $this->linkedOwner();
        // signed for the gateway's public path instead of the path the panel receives
        $this->gw($this->assertion('GET', '/v1/panel/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'htp');
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps?page=2')->assertOk();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['aud' => 'worksuite-cloud', 'scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')
            ->assertStatus(401)->assertJsonPath('error.code', 'aud');
    }

    public function test_admin_routes_refuse_the_scheme(): void
    {
        $this->linkedOwner();
        $this->gw($this->assertion('GET', '/api/v1/audit-logs', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/audit-logs')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_ROUTE');
    }

    public function test_mutations_are_audited_with_the_gateway_fields(): void
    {
        $this->linkedOwner();
        $this->gw($this->assertion('POST', '/api/v1/auth/logout', ['jti' => 'req_audit:1']))->withHeader('Idempotency-Key', 'l1')->postJson('/api/v1/auth/logout')->assertSuccessful();
        $log = AuditLog::withoutGlobalScopes()->where('action', 'auth.logout')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('req_audit:1', $log->meta['gateway']['jti']);
        $this->assertSame('dev|someone', $log->meta['gateway']['sub']);
        $this->assertSame('gw-01', $log->meta['gateway']['node']);
    }

    public function test_partner_branch(): void
    {
        $client = PartnerClient::create(['name' => 'WSC', 'key_id' => 'lzp_gw', 'secret' => 'x', 'webhook_secret' => 'y', 'scopes' => ['deployments:read'], 'active' => true]);
        $claims = ['sub' => 'cred:cred-p', 'sub_type' => 'credential', 'cred' => 'cred-p', 'cred_type' => '', 'client_id' => ''];
        $this->gw($this->assertion('GET', '/partner/v1/summary', $claims + ['scopes' => ['panel.partner.read']]))->getJson('/partner/v1/summary')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
        $this->artisan('apim:gateway-partner', ['partner' => 'WSC', 'credential' => 'cred-p'])->assertSuccessful();
        $this->gw($this->assertion('GET', '/partner/v1/summary', $claims + ['scopes' => ['panel.partner.read']]))->getJson('/partner/v1/summary')->assertOk();
        // the assertion must carry the scope …
        $this->gw($this->assertion('GET', '/partner/v1/summary', $claims + ['scopes' => ['panel.partner.write']]))->getJson('/partner/v1/summary')->assertForbidden();
        // … and the client must hold it
        $this->gw($this->assertion('POST', '/partner/v1/deployments', $claims + ['scopes' => ['panel.partner.write']]))
            ->withHeader('Idempotency-Key', 'p1')->postJson('/partner/v1/deployments', [])->assertForbidden();
        $client->forceFill(['scopes' => ['deployments:read', 'deployments:write']])->save();
        // Idempotency-Key is still required
        $this->gw($this->assertion('POST', '/partner/v1/deployments', $claims + ['scopes' => ['panel.partner.write']]))
            ->postJson('/partner/v1/deployments', [])->assertStatus(422);
        // a user caller is never a partner
        $this->gw($this->assertion('GET', '/partner/v1/summary', ['scopes' => ['panel.partner.read']]))->getJson('/partner/v1/summary')
            ->assertStatus(401)->assertJsonPath('error.code', 'GATEWAY_UNMAPPED');
    }

    public function test_keys_come_from_the_gateway_jwks(): void
    {
        $this->app->forgetInstance(GatewayAuthenticator::class);
        $this->app->singleton(GatewayAuthenticator::class);
        Http::fake(['https://api.worksuitecloud.com/.well-known/apim-gateway-jwks.json' => Http::response($this->vectors['jwks'])]);
        $this->linkedOwner();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')->assertOk();
        $this->gw($this->assertion('GET', '/api/v1/app/apps', ['scopes' => ['panel.apps.read']]))->getJson('/api/v1/app/apps')->assertOk();
        Http::assertSentCount(1);
        $this->assertNotNull(DB::table('users')->where('wsc_sub', 'dev|someone')->value('id'));
    }
}
