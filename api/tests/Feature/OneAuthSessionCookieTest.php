<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\Auth\WscStaffSso;
use App\Support\SessionCookie;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * SSO-ONEAUTH: the BFF session cookie (PANEL_SESSION_COOKIE), its CSRF guard, and the single break-glass path
 * (WSC_SSO_BREAKGLASS) under WSC_SSO_POLICY=oneauth_required. Defaults keep the behaviour before.
 */
class OneAuthSessionCookieTest extends TestCase
{
    private function wsc(array $extra = []): void
    {
        config(['services.wsc_oidc' => array_replace(['issuer' => WscStaffSso::ISSUER_ACCOUNT, 'client_id' => 'staff-panel',
            'client_secret' => 'test-secret', 'redirect_uri' => 'https://panel.test/auth/wsc/callback'], $extra)]);
    }

    private function cookieMode(): void
    {
        config(['services.panel_session' => ['mode' => 'on', 'secure' => true]]);
    }

    private function cookieOf($res, string $name): ?\Symfony\Component\HttpFoundation\Cookie
    {
        foreach ($res->headers->getCookies() as $c) {
            if ($c->getName() === $name) {
                return $c;
            }
        }

        return null;
    }

    // ---- switch values ------------------------------------------------------------------------

    public function test_cookie_mode_defaults_to_off_and_unknown_values_mean_off(): void
    {
        $this->assertSame('off', config('services.panel_session.mode'));
        $this->assertFalse(SessionCookie::enabled());
        Log::spy();
        config(['services.panel_session.mode' => 'maybe']);
        $this->assertSame('off', SessionCookie::mode());
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'PANEL_SESSION_COOKIE'));
        config(['services.panel_session.mode' => ' ON ']);
        $this->assertSame('on', SessionCookie::mode());
    }

    public function test_off_keeps_todays_bearer_token_and_sets_no_cookie(): void
    {
        [$u] = $this->org();
        $res = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password'])->assertOk();
        $this->assertNotEmpty($res->json('data.token'));
        $this->assertNull($this->cookieOf($res, SessionCookie::NAME));
    }

    // ---- cookie mode ----------------------------------------------------------------------------

    public function test_on_puts_the_session_in_an_httponly_secure_lax_cookie_and_not_in_the_body(): void
    {
        $this->cookieMode();
        [$u] = $this->org();
        $res = $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password'])->assertOk()
            ->assertJsonPath('data.session', 'cookie');
        $this->assertNull($res->json('data.token'));
        $this->assertStringNotContainsString('|', (string) $res->getContent(), 'no Sanctum token text in the body');
        $c = $this->cookieOf($res, SessionCookie::NAME);
        $this->assertNotNull($c);
        $this->assertTrue($c->isHttpOnly());
        $this->assertTrue($c->isSecure());
        $this->assertSame('lax', strtolower((string) $c->getSameSite()));
        $this->assertSame('/api', $c->getPath());
        $hint = $this->cookieOf($res, SessionCookie::HINT);
        $this->assertSame('1', $hint->getValue());
        $this->assertFalse($hint->isHttpOnly(), 'the hint holds no secret');

        // The cookie authenticates reads; writes need the CSRF marker.
        $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $c->getValue())->getJson('/api/v1/me')->assertOk();
        $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $c->getValue())->postJson('/api/v1/organizations', ['name' => 'X'])->assertStatus(403);
        $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $c->getValue())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'https://evil.example'])->postJson('/api/v1/auth/logout')->assertStatus(403);
        $out = $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $c->getValue())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'http://localhost'])->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertTrue($this->cookieOf($out, SessionCookie::NAME)->isCleared());
        $this->app['auth']->forgetGuards();
        $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $c->getValue())->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_cookie_is_ignored_while_the_switch_is_off(): void
    {
        [$u, , $token] = $this->org();
        $this->withCredentials()->withUnencryptedCookie(SessionCookie::NAME, $token)->getJson('/api/v1/me')->assertStatus(401);
    }

    // ---- break-glass ------------------------------------------------------------------------------

    public function test_break_glass_is_off_by_default(): void
    {
        $this->wsc();
        $this->assertSame('', (string) config('services.wsc_oidc.breakglass', ''));
        [$staff] = $this->org('super_admin');
        $this->assertFalse(app(WscStaffSso::class)->isBreakGlass($staff));
    }

    public function test_required_leaves_exactly_one_emergency_path_and_audits_it(): void
    {
        [$linked, $org] = $this->org('super_admin');
        $linked->forceFill(['wsc_sub' => 'staff:7'])->save();
        [$unlinkedStaff] = $this->member($org, 'devops');
        [$glass] = $this->member($org, 'devops');
        [$customer] = $this->org('owner');
        $this->wsc(['policy' => 'oneauth_required', 'breakglass' => $glass->email]);

        $this->postJson('/api/v1/auth/login', ['email' => $linked->email, 'password' => 'password'])->assertStatus(403);
        // No second path: platform staff who were never linked are refused too.
        $this->postJson('/api/v1/auth/login', ['email' => $unlinkedStaff->email, 'password' => 'password'])->assertStatus(403);
        // Hosting customers (never linked) keep their own sign-in: owner decision, not changed here.
        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();
        $this->assertFalse(AuditLog::where('action', 'auth.breakglass_used')->exists());

        $this->postJson('/api/v1/auth/login', ['email' => $glass->email, 'password' => 'password'])->assertOk();
        $this->assertTrue(AuditLog::where('action', 'auth.breakglass_used')->where('user_id', $glass->id)->exists());
    }

    public function test_break_glass_is_not_used_or_audited_outside_required(): void
    {
        [$u] = $this->org('super_admin');
        $this->wsc(['policy' => 'oneauth_optional', 'breakglass' => $u->email]);
        $this->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'password'])->assertOk();
        $this->assertFalse(AuditLog::where('action', 'auth.breakglass_used')->exists());
    }
}
