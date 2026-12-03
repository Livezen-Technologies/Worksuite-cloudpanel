<?php

namespace Tests\Feature;

use App\Services\Auth\WscStaffSso;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Launcher sign-in (OIDC Core §4, third-party-initiated login): GET /api/v1/auth/wsc/start with
 * `iss`, `target_link_uri` and `login_hint` (worksuite-cloud docs/sso-launcher-login.md).
 */
class WscLauncherInitiationTest extends TestCase
{
    private const AUTH = WscStaffSso::ISSUER_AUTH;

    private const ACCOUNT = WscStaffSso::ISSUER_ACCOUNT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure();
        Http::fake([
            self::AUTH.'/.well-known/openid-configuration' => Http::response(['issuer' => self::AUTH, 'authorization_endpoint' => self::AUTH.'/authorize', 'token_endpoint' => self::AUTH.'/token', 'jwks_uri' => self::AUTH.'/jwks']),
        ]);
    }

    private function configure(array $extra = []): void
    {
        config(['services.wsc_oidc' => array_replace(['issuer' => self::AUTH, 'client_id' => 'staff-panel', 'client_secret' => 'test-secret', 'redirect_uri' => 'https://panel.test/auth/wsc/callback'], $extra)]);
    }

    /** @return array{0: array<string, string>, 1: \Illuminate\Testing\TestResponse} */
    private function initiate(array $params): array
    {
        $res = $this->get('/api/v1/auth/wsc/start?'.http_build_query($params));
        $res->assertStatus(302);
        $loc = (string) $res->headers->get('Location');
        $this->assertStringStartsWith(self::AUTH.'/authorize?', $loc);
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
        $this->assertNotNull(Cache::get('sso:state:'.$q['state']), 'the state is kept for the callback, as for the button');

        return [$q, $res];
    }

    private function nextCookie($res): ?string
    {
        foreach ($res->headers->getCookies() as $c) {
            if ($c->getName() === 'wsc_next') {
                return $c->getValue();
            }
        }

        return null;
    }

    public function test_the_configured_issuer_starts_a_normal_flow_and_hands_the_target_on(): void
    {
        [$q, $res] = $this->initiate(['iss' => self::AUTH.'/', 'target_link_uri' => 'https://panel.test/admin/servers?x=1', 'prompt' => 'none', 'sso' => '1']);
        $this->assertArrayNotHasKey('prompt', $q, 'a launcher sign-in is never prompt=none');
        $this->assertSame('staff-panel', $q['client_id']);
        $this->assertSame('https://panel.test/auth/wsc/callback', $q['redirect_uri']);
        $this->assertSame('/admin/servers?x=1', $this->nextCookie($res));
        $this->assertSame('no-store', explode(',', (string) $res->headers->get('Cache-Control'))[0]);
    }

    public function test_the_other_worksuite_issuer_is_accepted(): void
    {
        [$q] = $this->initiate(['iss' => self::ACCOUNT, 'target_link_uri' => 'https://panel.test/admin']);
        $this->assertSame('staff-panel', $q['client_id']);
    }

    public function test_an_unknown_issuer_starts_nothing(): void
    {
        $this->get('/api/v1/auth/wsc/start?'.http_build_query(['iss' => 'https://evil.test', 'target_link_uri' => 'https://panel.test/admin']))
            ->assertRedirect('/login?wsc=bad_issuer');
        Http::assertNothingSent();
    }

    public function test_an_explicit_accepted_issuers_list_is_honoured(): void
    {
        $this->configure(['accepted_issuers' => 'https://other.test']);
        $this->get('/api/v1/auth/wsc/start?iss='.rawurlencode(self::ACCOUNT))->assertRedirect('/login?wsc=bad_issuer');
        $this->initiate(['iss' => self::AUTH]);
    }

    public static function foreignTargets(): array
    {
        return [
            ['https://evil.test/admin'],
            ['//evil.test/admin'],
            ['/\\evil.test/admin'],
            ['javascript:alert(1)'],
            ['https://panel.test:8443/admin'],
            ['http://panel.test/admin'],
            ['https://user@panel.test/admin'],
            ['https://panel.test/admin/'.str_repeat('a', 2100)],
        ];
    }

    /** @dataProvider foreignTargets */
    public function test_a_foreign_target_is_dropped_not_followed(string $target): void
    {
        [, $res] = $this->initiate(['iss' => self::AUTH, 'target_link_uri' => $target]);
        $this->assertNull($this->nextCookie($res));
    }

    public function test_a_same_origin_path_target_is_accepted(): void
    {
        [, $res] = $this->initiate(['iss' => self::AUTH, 'target_link_uri' => '/admin/apps']);
        $this->assertSame('/admin/apps', $this->nextCookie($res));
    }

    public function test_login_hint_is_forwarded(): void
    {
        [$q] = $this->initiate(['iss' => self::AUTH, 'login_hint' => ' ops@livezen.lk ']);
        $this->assertSame('ops@livezen.lk', $q['login_hint']);
        [$q] = $this->initiate(['iss' => self::AUTH, 'login_hint' => str_repeat('a', 255)]);
        $this->assertArrayNotHasKey('login_hint', $q);
    }

    public function test_without_iss_it_is_the_buttons_flow(): void
    {
        [$q, $res] = $this->initiate(['prompt' => 'none', 'target_link_uri' => 'https://panel.test/admin']);
        $this->assertSame('none', $q['prompt'], 'without iss the silent switch works as on the XHR route');
        $this->assertNull($this->nextCookie($res), 'target_link_uri means nothing without iss');
        [$q] = $this->initiate([]);
        $this->assertArrayNotHasKey('prompt', $q);
    }

    public function test_local_policy_and_unconfigured_refuse_as_today(): void
    {
        $this->configure(['policy' => 'local']);
        $this->get('/api/v1/auth/wsc/start?iss='.rawurlencode(self::AUTH))->assertNotFound();
        $this->configure(['client_secret' => null]);
        $this->get('/api/v1/auth/wsc/start?iss='.rawurlencode(self::AUTH))->assertNotFound();
    }

    public function test_the_xhr_start_route_is_unchanged(): void
    {
        $url = $this->getJson('/api/v1/auth/sso/wsc?prompt=none')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('none', $q['prompt']);
        $this->assertArrayNotHasKey('login_hint', $q);
    }
}
