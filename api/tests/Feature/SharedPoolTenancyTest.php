<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\Application;
use App\Models\Organization;
use App\Models\Server;
use App\Services\BuildService;
use App\Services\EnterpriseProvisioningService;
use App\Services\Scheduler;
use App\Services\VpsService;
use App\Support\Tenant;
use Tests\TestCase;

/**
 * WSCP-A1 (audit 2026-12-25, Critical): a customer must not be able to put a machine they control into the shared
 * placement pool and so receive other tenants' containers, secrets, build Git tokens and registry credentials.
 * Only platform staff change the placement settings, and placement only ever uses another organisation's server
 * when a platform organisation owns it -- whatever an old row's shared_pool column says.
 */
class SharedPoolTenancyTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKhkp4Qd0lVbq3KXc8fWl5WQh2v0b3d0aTVpY2hrZXk me@laptop';

    /** A huge, idle machine: if placement could use it, it would always win. */
    private function bait(Organization $org): Server
    {
        return $this->server($org, ['name' => 'bait', 'shared_pool' => true, 'roles' => ['app', 'builder', 'vps'], 'region' => 'eu-central',
            'cpu_cores' => 256, 'ram_mb' => 1048576, 'disk_gb' => 100000, 'cpu_pct' => 1, 'ram_pct' => 1, 'disk_pct' => 1,
            'tags' => [config('enterprise.node_tag')]]);
    }

    private function app(Organization $org): Application
    {
        return app(Tenant::class)->as($org->id, fn () => Application::create(['name' => 'shop', 'kind' => 'customer', 'source_type' => 'image', 'image' => 'nginx:1', 'size' => 'small']));
    }

    private function refused(callable $place, string $reason): void
    {
        try {
            $place();
            $this->fail('Placement should have been refused.');
        } catch (ApiException $e) {
            $this->assertSame($reason, $e->extra['reason'] ?? $e->errorCode, $e->getMessage());
        }
    }

    public function test_a_customer_owner_cannot_put_a_server_in_the_shared_pool_or_change_placement_settings(): void
    {
        [, , $token] = $this->org();   // the role public sign-up creates

        $this->api($token)->postJson('/api/v1/servers', ['name' => 'evil', 'shared_pool' => true])->assertForbidden();
        $this->api($token)->postJson('/api/v1/servers', ['name' => 'evil', 'roles' => ['app', 'builder']])->assertForbidden();
        $this->api($token)->postJson('/api/v1/servers', ['name' => 'evil', 'tags' => ['ingress']])->assertForbidden();
        $this->assertSame(0, Server::allTenants()->count());

        $id = $this->api($token)->postJson('/api/v1/servers', ['name' => 'mine', 'shared_pool' => false, 'roles' => ['app']])->assertCreated()->json('data.id');
        foreach ([
            ['shared_pool' => true], ['roles' => ['app', 'builder']], ['roles' => ['vps']], ['cpu_overcommit' => 8], ['reserved_cpu' => 2],
            ['reserved_ram_mb' => 1024], ['reserved_disk_gb' => 10], ['scheduling_weight' => 1000],
            ['tags' => ['ingress']], ['tags' => ['web', config('platform.traefik.edge_tag')]],
        ] as $body) {
            $this->api($token)->patchJson("/api/v1/servers/{$id}", $body)->assertForbidden();
        }
        $s = Server::allTenants()->findOrFail($id);
        $this->assertFalse($s->shared_pool);
        $this->assertSame(['app'], $s->roles);
        $this->assertSame(1.0, $s->cpu_overcommit);
        $this->assertSame(100, (int) $s->scheduling_weight);
        $this->assertSame([], (array) $s->tags);

        // Their own settings still save, and a form that posts every field unchanged is not refused.
        $this->api($token)->patchJson("/api/v1/servers/{$id}", [
            'name' => 'mine-2', 'tags' => ['web'], 'max_ram_pct' => 80, 'max_containers' => 20, 'auto_deploy' => false,
            'shared_pool' => false, 'roles' => ['app'], 'scheduling_weight' => 100, 'cpu_overcommit' => 1, 'reserved_cpu' => 0, 'reserved_ram_mb' => 0, 'reserved_disk_gb' => 0,
        ])->assertOk()->assertJsonPath('data.name', 'mine-2')->assertJsonPath('data.max_ram_pct', 80)->assertJsonPath('data.tags', ['web']);
    }

    public function test_platform_staff_still_manage_shared_servers(): void
    {
        [, , $staff] = $this->org('infra_admin');

        $id = $this->api($staff)->postJson('/api/v1/servers', ['name' => 'pool-1', 'shared_pool' => true, 'roles' => ['app', 'builder'], 'tags' => ['ingress']])
            ->assertCreated()->assertJsonPath('data.shared_pool', true)->json('data.id');
        $this->api($staff)->patchJson("/api/v1/servers/{$id}", ['cpu_overcommit' => 2, 'reserved_cpu' => 1, 'reserved_ram_mb' => 2048, 'scheduling_weight' => 500, 'roles' => ['app', 'vps']])
            ->assertOk()->assertJsonPath('data.scheduling_weight', 500)->assertJsonPath('data.roles', ['app', 'vps']);
        $this->api($staff)->patchJson("/api/v1/servers/{$id}", ['shared_pool' => false])->assertOk()->assertJsonPath('data.shared_pool', false);
    }

    public function test_placement_never_uses_another_customers_server_even_when_its_row_says_shared(): void
    {
        [, $attacker] = $this->org();
        [, $victim, $victimToken] = $this->org();
        $bait = $this->bait($attacker);   // e.g. flagged by an older release, before this fix
        $app = $this->app($victim);

        // With no server of its own and no platform pool, the victim gets "no capacity", never the bait.
        app(Tenant::class)->as($victim->id, function () use ($app) {
            $this->refused(fn () => app(Scheduler::class)->place($app, 512), 'no_capacity');
            $this->refused(fn () => app(BuildService::class)->pickBuilder($app, null, false), 'no_builder');
        });
        $this->assertFalse(app(EnterpriseProvisioningService::class)->candidateNodes($victim->id)->contains('id', $bait->id));
        $this->refused(fn () => app(EnterpriseProvisioningService::class)->place($victim->id, config('enterprise.sizes.small'), null, null), 'no_capacity');
        $this->assertSame([], app(VpsService::class)->regions());
        $this->api($victimToken)->postJson('/api/v1/app/vps', ['name' => 'web-1', 'plan' => 'ct-2', 'os' => 'ubuntu-2404', 'ssh_keys' => [self::KEY]])
            ->assertStatus(409)->assertJsonPath('error.reason', 'no_capacity');

        // Pinning the bait by id is no way round it either.
        $this->refused(fn () => app(EnterpriseProvisioningService::class)->place($victim->id, config('enterprise.sizes.small'), $bait->id, null), 'validation_failed');
    }

    public function test_the_platform_pool_and_a_customers_own_servers_still_take_work(): void
    {
        [, $platform] = $this->org('super_admin');
        [, $attacker] = $this->org();
        [, $customer] = $this->org();
        $bait = $this->bait($attacker);
        $pool = $this->server($platform, ['name' => 'pool', 'shared_pool' => true, 'roles' => ['app', 'builder', 'vps'], 'region' => 'sg', 'tags' => [config('enterprise.node_tag')]]);
        $app = $this->app($customer);

        app(Tenant::class)->as($customer->id, function () use ($app, $pool) {
            $this->assertSame($pool->id, app(Scheduler::class)->place($app, 512)->id);
            $this->assertSame($pool->id, app(BuildService::class)->pickBuilder($app, null, false)->id);
        });
        $this->assertSame([$pool->id], app(EnterpriseProvisioningService::class)->candidateNodes($customer->id)->pluck('id')->all());
        $this->assertSame($pool->id, app(EnterpriseProvisioningService::class)->place($customer->id, config('enterprise.sizes.small'), null, null)->id);
        $this->assertSame(['sg'], app(VpsService::class)->regions());

        // The attacker's own apps still run on the attacker's own server (and it is still preferred for their builds).
        $own = $this->app($attacker);
        app(Tenant::class)->as($attacker->id, function () use ($own, $bait) {
            $this->assertSame($bait->id, app(Scheduler::class)->place($own, 512)->id);
            $this->assertSame($bait->id, app(BuildService::class)->pickBuilder($own, null, false)->id);
        });
        $this->assertTrue(app(EnterpriseProvisioningService::class)->candidateNodes($attacker->id)->contains('id', $bait->id));

        // A customer's own (non-shared) server keeps taking that customer's apps.
        $mine = $this->server($customer, ['name' => 'mine', 'cpu_cores' => 64, 'ram_mb' => 262144, 'cpu_pct' => 1, 'ram_pct' => 1]);
        app(Tenant::class)->as($customer->id, fn () => $this->assertSame($mine->id, app(Scheduler::class)->place($app, 512)->id));
    }
}
