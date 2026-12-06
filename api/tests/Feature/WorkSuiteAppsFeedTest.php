<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The customer launcher feed: WorkSuite Account me/apps (faked) with the session's OneAuth token, server-side. */
class WorkSuiteAppsFeedTest extends TestCase
{
    private const AT = 'oneauth-access-token-abcdefghijklmnop';

    private const ME_APPS = [
        'audience' => 'customer',
        'mine' => [['id' => 'smtp', 'name' => 'SMTP', 'url' => 'https://smtp.worksuitecloud.com/']],
        'available' => [['id' => 'domain', 'name' => 'Domain', 'url' => 'https://domain.worksuitecloud.com/'], ['id' => 'x', 'name' => 'X', 'url' => 'javascript:alert(1)']],
    ];

    private function customer(bool $withToken = true): string
    {
        [$user, $org] = $this->org('owner');
        $t = $user->createToken('session', ['*']);
        $t->accessToken->forceFill(['organization_id' => $org->id] + ($withToken ? ['oneauth_access_token' => self::AT, 'oneauth_token_expires_at' => now()->addHour()] : []))->save();

        return $t->plainTextToken;
    }

    public function test_maps_me_apps_with_the_session_token_and_never_returns_the_token(): void
    {
        $sent = [];
        Http::fake(['account.worksuitecloud.com/api/v1/me/apps' => function (HttpRequest $r) use (&$sent) {
            $sent[] = $r;

            return Http::response(self::ME_APPS);
        }]);
        $res = $this->api($this->customer())->getJson('/api/v1/app/worksuite/apps')->assertOk()
            ->assertJsonPath('status', 'ok')->assertJsonPath('apps.0.id', 'smtp')->assertJsonPath('apps.1.id', 'domain')->assertJsonCount(2, 'apps');
        $this->assertStringNotContainsString(self::AT, $res->getContent());
        $this->assertSame('Bearer '.self::AT, $sent[0]->header('Authorization')[0]);
    }

    public function test_no_oneauth_token_means_no_call(): void
    {
        Http::fake();
        $this->api($this->customer(false))->getJson('/api/v1/app/worksuite/apps')->assertOk()->assertExactJson(['apps' => [], 'status' => 'no_token']);
        Http::assertNothingSent();
    }

    public function test_a_refused_token_is_reported(): void
    {
        Http::fake(['account.worksuitecloud.com/*' => Http::response(['error' => 'invalid_token'], 401)]);
        $this->api($this->customer())->getJson('/api/v1/app/worksuite/apps')->assertOk()->assertJsonPath('status', 'refused')->assertJsonPath('apps', []);
    }
}
