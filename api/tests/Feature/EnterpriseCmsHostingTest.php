<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\EnterpriseDeployment;
use App\Models\EnvVar;
use App\Models\Image;
use App\Models\Project;
use App\Services\EnterpriseProvisioningService;
use App\Support\Tenant;
use Tests\TestCase;

/**
 * 1.75.0 WorkSuite CMS hosting (owner 2026-12-07): kind `cms` on the enterprise machine — the worksuite-cms image, one
 * web container, MariaDB, no worker, no Redis; the plan in the environment (WSCMS_*); the Cloud set-up wizard's
 * configure runs `cms:bootstrap`; POST …/plan moves Basic ⇄ Pro ⇄ Ultimate.
 */
class EnterpriseCmsHostingTest extends TestCase
{
    private function body(array $extra = []): array
    {
        return array_merge([
            'external_id' => 'cms_1', 'customer_name' => 'Kandy Cafe', 'slug' => 'kandycafe', 'version' => '2.0.0',
            'kind' => 'cms', 'plan' => ['code' => 'basic', 'ecommerce' => false, 'limits' => ['pages' => 10, 'products' => 0, 'storage_gb' => 2]],
            'callback_url' => 'https://account.worksuitecloud.test/api/v1/enterprise/webhook/x',
        ], $extra);
    }

    private function setUpPanel(): array
    {
        [$owner, $org, $ownerToken] = $this->org();
        $server = $this->server($org, ['ram_mb' => 65536, 'tags' => ['enterprise']]);
        [$agentSecret] = $this->enrollAgent($server, $ownerToken);
        [$svc] = $this->member($org, 'enterprise_service');

        return [$org, $this->tokenFor($svc, ['enterprise.deploy']), $server, $agentSecret];
    }

    private function sync(): void
    {
        app(Tenant::class)->set(null);
        app(EnterpriseProvisioningService::class)->sync();
    }

    private function ack(string $agentSecret, string $type): array
    {
        $cmds = array_values(array_filter($this->heartbeat($agentSecret)['commands'], fn ($c) => $c['type'] === $type));
        foreach ($cmds as $c) {
            $this->commandResult($agentSecret, $c['id'], 'succeeded', ['output' => ['container_id' => 'c-'.$c['id']]])->assertOk();
        }

        return $cmds;
    }

    private function env(string $appId): array
    {
        return EnvVar::allTenants()->where('application_id', $appId)->get()->mapWithKeys(fn ($v) => [$v->key => $v->value])->all();
    }

    public function test_a_cms_site_is_provisioned_set_up_and_replanned(): void
    {
        [, $token, $server, $agent] = $this->setUpPanel();

        $this->api($token)->getJson('/api/v1/enterprise/options')->assertOk()->assertJsonPath('data.kinds', ['server', 'cms'])->assertJsonPath('data.cms.plans.0.code', 'basic');
        $this->api($token)->withHeader('Idempotency-Key', 'k0')->postJson('/api/v1/enterprise/deployments', $this->body(['plan' => null, 'external_id' => 'cms_0']))->assertStatus(422);

        $res = $this->api($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/enterprise/deployments', $this->body())->assertStatus(202);
        $res->assertJsonPath('data.kind', 'cms')->assertJsonPath('data.plan.code', 'basic')->assertJsonPath('data.plan.ecommerce', false)
            ->assertJsonPath('data.image', 'worksuite-cms:2.0.0')->assertJsonPath('data.urls.platform', 'https://kandycafe.worksuite.lk');
        $id = $res->json('data.deployment_id');
        $dep = EnterpriseDeployment::findOrFail($id);
        $this->assertSame(['placement', 'image', 'database', 'app', 'domain', 'setup'], collect($dep->steps)->pluck('name')->all(), 'no Redis, no worker');
        $this->assertSame('CMS · Kandy Cafe', Project::allTenants()->find($dep->project_id)->name);
        $this->assertSame(0, $dep->limits['worker_ram_mb']);

        // MariaDB only.
        $created = $this->ack($agent, 'container.create');
        $this->assertSame(['mariadb:10.11'], array_column(array_column($created, 'payload'), 'image'));

        // Waits for worksuite-cms:2.0.0 on the node, not worksuite-server.
        $this->sync();
        $this->assertNull($dep->fresh()->app_application_id);
        Image::allTenants()->create(['organization_id' => $server->organization_id, 'server_id' => $server->id, 'docker_id' => 'sha256:cms', 'repository' => 'worksuite-cms', 'tags' => ['worksuite-cms:2.0.0']]);
        $this->sync();
        $dep->refresh();
        $this->assertNotNull($dep->app_application_id);
        $this->assertNull($dep->worker_application_id);

        $apps = $this->ack($agent, 'container.create');
        $this->assertCount(1, $apps, 'one web container');
        $p = $apps[0]['payload'];
        $this->assertSame('worksuite-cms:2.0.0', $p['image']);
        $this->assertArrayNotHasKey('cmd', array_filter((array) $p, fn ($v) => $v !== null), 'the image\'s own entrypoint and CMD');
        $env = (array) $p['env'];
        $this->assertSame('https://kandycafe.worksuite.lk', $env['app_baseURL']);
        $this->assertSame('db-ent-kandycafe-db', $env['database_default_hostname']);
        $this->assertSame('wscms', $env['database_default_database']);
        $this->assertSame('MySQLi', $env['database_default_DBDriver']);
        $this->assertSame(['basic', '0', '10', '0', '2048'], [$env['WSCMS_PLAN'], $env['WSCMS_FEATURE_STORE'], $env['WSCMS_LIMIT_PAGES'], $env['WSCMS_LIMIT_PRODUCTS'], $env['WSCMS_LIMIT_STORAGE_MB']]);
        $this->assertArrayNotHasKey('APP_URL', $env);
        $this->assertArrayNotHasKey('REDIS_HOST', $env);
        $this->assertEqualsCanonicalizing(['ent-kandycafe-writable', 'ent-kandycafe-keys'], array_column($p['mounts'], 'source'));
        $app = Application::allTenants()->find($dep->app_application_id);
        $this->assertSame([80, '/api/health', 512], [$app->port, $app->health_path, $app->memory_limit_mb]);
        $this->passHealthChecks($agent);

        $this->sync();
        $this->api($token)->getJson("/api/v1/enterprise/deployments/{$id}")->assertJsonPath('data.status', 'awaiting_setup');

        // The Cloud wizard's answers go to cms:bootstrap on stdin.
        $this->api($token)->withHeader('Idempotency-Key', 'cfg')->postJson("/api/v1/enterprise/deployments/{$id}/configure", [
            'bootstrap' => ['site' => ['name' => 'Kandy Cafe'], 'administrator' => ['email' => 'pat@kandycafe.test', 'password' => 'S3cure-Passw0rd!']],
        ])->assertStatus(202)->assertJsonPath('data.status', 'configuring');
        $exec = collect($this->heartbeat($agent)['commands'])->first(fn ($c) => $c['type'] === 'cron.exec' && str_contains($c['payload']['command'], 'cms:bootstrap'));
        $this->assertNotNull($exec);
        $this->assertStringContainsString('| wscms-exec cms:bootstrap --json', $exec['payload']['command']);
        $this->assertStringNotContainsString('S3cure', $exec['payload']['command']);
        $this->commandResult($agent, $exec['id'], 'succeeded', ['output' => ['exit_code' => 0, 'output' => '{"ok":true,"admin_email":"pat@kandycafe.test","plan":"basic"}']])->assertOk();
        $dep->refresh();
        $this->assertSame('active', $dep->status);
        $show = $this->api($token)->getJson("/api/v1/enterprise/deployments/{$id}")->assertOk();
        $show->assertJsonPath('data.login.admin_email', 'pat@kandycafe.test');
        $status = collect($this->heartbeat($agent)['commands'])->first(fn ($c) => $c['type'] === 'cron.exec' && str_contains($c['payload']['command'], 'cms:status'));
        $this->assertNotNull($status, 'cms:status, not enterprise:status');

        // No WorkSuite Server licence and no Updates tab for a CMS site.
        $this->api($token)->withHeader('Idempotency-Key', 'l1')->postJson("/api/v1/enterprise/deployments/{$id}/licence-refresh", [])->assertStatus(409);

        // Basic → Pro: the store turns on, the limits follow, the web app is redeployed.
        $this->api($token)->withHeader('Idempotency-Key', 'pl1')->postJson("/api/v1/enterprise/deployments/{$id}/plan", ['plan' => ['code' => 'pro', 'ecommerce' => true, 'limits' => ['pages' => 50, 'products' => 200, 'storage_gb' => 10]]])
            ->assertStatus(202)->assertJsonPath('data.plan.code', 'pro')->assertJsonPath('data.plan.ecommerce', true);
        $env = $this->env($dep->app_application_id);
        $this->assertSame(['pro', '1', '50', '200', '10240'], [$env['WSCMS_PLAN'], $env['WSCMS_FEATURE_STORE'], $env['WSCMS_LIMIT_PAGES'], $env['WSCMS_LIMIT_PRODUCTS'], $env['WSCMS_LIMIT_STORAGE_MB']]);
        $this->assertSame(768, Application::allTenants()->find($dep->app_application_id)->memory_limit_mb);
        $this->assertSame('succeeded', collect($dep->fresh()->steps)->firstWhere('name', 'plan')['status']);

        // Pro → Basic: the store goes off again; the disk never shrinks.
        $this->api($token)->withHeader('Idempotency-Key', 'pl2')->postJson("/api/v1/enterprise/deployments/{$id}/plan", ['plan' => ['code' => 'basic', 'ecommerce' => false]])->assertStatus(202);
        $this->assertSame('0', $this->env($dep->app_application_id)['WSCMS_FEATURE_STORE']);
        $this->assertSame(20, $dep->fresh()->limits['disk_gb']);

        // The settings tab keeps the plan and CMS variables read-only.
        $this->assertContains('WSCMS_FEATURE_STORE', \App\Http\Controllers\Enterprise\DeploymentProjectController::reservedKeys($dep->fresh()));
        $this->assertContains('app_baseURL', \App\Http\Controllers\Enterprise\DeploymentProjectController::reservedKeys($dep->fresh()));
    }

    public function test_plan_is_refused_on_a_server_and_updates_on_a_cms_site(): void
    {
        [, $token, , $agent] = $this->setUpPanel();
        config(['enterprise.require_loaded_image' => false]);
        $srv = $this->api($token)->withHeader('Idempotency-Key', 's1')->postJson('/api/v1/enterprise/deployments', [
            'external_id' => 'ent_9', 'customer_name' => 'Acme', 'slug' => 'acme', 'version' => '3.2.0-3011', 'size' => 'small',
        ])->assertStatus(202)->json('data.deployment_id');
        $this->assertSame('server', EnterpriseDeployment::find($srv)->kind, 'existing callers get a WorkSuite Server');
        $this->ack($agent, 'container.create');
        $this->sync();
        $this->ack($agent, 'container.create');
        $this->api($token)->withHeader('Idempotency-Key', 'p1')->postJson("/api/v1/enterprise/deployments/{$srv}/plan", ['plan' => ['code' => 'pro', 'ecommerce' => true]])->assertStatus(409);

        $cms = $this->api($token)->withHeader('Idempotency-Key', 'c1')->postJson('/api/v1/enterprise/deployments', $this->body())->json('data.deployment_id');
        $this->expectException(\App\Exceptions\ApiException::class);
        app(\App\Services\EnterpriseUpdateService::class)->request(EnterpriseDeployment::find($cms), '2.1.0', null, 'manual', null);
    }
}
