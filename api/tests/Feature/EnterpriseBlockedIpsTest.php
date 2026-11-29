<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\EnterpriseDeployment;
use App\Models\FirewallBlockedIp;
use App\Models\FirewallIpList;
use App\Services\CrowdSecConfigService;
use App\Services\EnterpriseProvisioningService;
use App\Support\Tenant;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Enterprise Security tab → Blocked IPs: unblock (bulk), unblock and allow-list, block, the allow list; audited. */
class EnterpriseBlockedIpsTest extends TestCase
{
    private function ack(string $agent, string $type): void
    {
        foreach (array_filter($this->heartbeat($agent)['commands'], fn ($c) => $c['type'] === $type) as $c) {
            $this->commandResult($agent, $c['id'], 'succeeded', ['output' => ['container_id' => 'c-'.$c['id']]])->assertOk();
        }
    }

    private function sync(): void
    {
        app(Tenant::class)->set(null);
        app(EnterpriseProvisioningService::class)->sync();
    }

    /** A running deployment plus an ingress with its own agent: [base url, service token, org, ingress agent, deployment]. */
    private function ready(string $external = 'ent_ip', string $slug = 'acme'): array
    {
        [, $org, $ownerToken] = $this->org();
        $server = $this->server($org, ['ram_mb' => 65536, 'tags' => ['enterprise'], 'ip' => '51.89.7.10']);
        [$agent] = $this->enrollAgent($server, $ownerToken);
        [$svc] = $this->member($org, 'enterprise_service');
        $token = $this->tokenFor($svc, ['enterprise.deploy']);
        config(['enterprise.require_loaded_image' => false]);
        $id = $this->svc($token)->withHeader('Idempotency-Key', 'c-'.$external)->postJson('/api/v1/enterprise/deployments', [
            'external_id' => $external, 'customer_name' => 'Acme', 'slug' => $slug, 'version' => '3.2.0-3011', 'size' => 'small',
        ])->assertStatus(202)->json('data.deployment_id');
        $this->ack($agent, 'container.create');
        $this->sync();
        $this->ack($agent, 'container.create');
        $this->passHealthChecks($agent);
        $this->sync();

        $ingress = $this->server($org, ['name' => 'frontdoor-01', 'ip' => '51.254.220.203', 'tags' => ['ingress']]);
        [$edge] = $this->enrollAgent($ingress, $ownerToken);
        $this->heartbeat($edge);
        config(['platform.traefik.ingress_server_ids' => [$ingress->id]]);
        FirewallBlockedIp::create(['server_id' => $ingress->id, 'ip' => '203.0.113.5', 'origin' => 'crowdsec', 'scenario' => 'crowdsecurity/http-probing', 'country' => 'GB', 'events' => 5, 'started_at' => now()->subHour(), 'expires_at' => now()->addHours(3)]);
        FirewallBlockedIp::create(['server_id' => $ingress->id, 'ip' => '203.0.113.6', 'origin' => 'crowdsec', 'scenario' => 'crowdsecurity/http-crawl-non_statics', 'country' => 'US', 'started_at' => now()->subMinutes(5), 'expires_at' => now()->addHours(4)]);

        return ["/api/v1/enterprise/deployments/{$id}", $token, $org, $edge, EnterpriseDeployment::find($id)];
    }

    /** The API with a fresh Idempotency-Key, as Cloud Admin sends one per mutation. */
    private function svc(string $token)
    {
        return $this->api($token)->withHeader('Idempotency-Key', (string) Str::uuid());
    }

    private function commands(string $agent, string $type): array
    {
        return array_values(array_filter($this->heartbeat($agent)['commands'], fn ($c) => $c['type'] === $type));
    }

    private function audits(EnterpriseDeployment $dep, string $action)
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', $action)->where('resource_id', $dep->id)->orderBy('id')->get();
    }

    public function test_security_lists_both_kinds_the_allow_list_and_tls_details(): void
    {
        [$base, $token, , , $dep] = $this->ready();
        FirewallIpList::allTenants()->create(['organization_id' => $dep->organization_id, 'project_id' => $dep->project_id, 'list' => 'block', 'cidr' => '198.51.100.9/32', 'note' => 'abuse']);
        FirewallIpList::allTenants()->create(['organization_id' => $dep->organization_id, 'project_id' => $dep->project_id, 'list' => 'allow', 'cidr' => '192.0.2.1/32', 'note' => 'office']);

        $d = $this->svc($token)->getJson("{$base}/security")->assertOk()->json('data');
        $rows = collect($d['blocked_ips']);
        $this->assertSame(['manual', 'automatic', 'automatic'], $rows->pluck('kind')->all(), 'newest first');
        $this->assertSame('abuse', $rows->firstWhere('kind', 'manual')['reason']);
        $this->assertStringStartsWith('manual:', $rows->firstWhere('kind', 'manual')['key']);
        $this->assertSame('auto:203.0.113.5', $rows->firstWhere('ip', '203.0.113.5')['key']);
        $this->assertSame('Suspicious activity', $rows->firstWhere('ip', '203.0.113.5')['reason']);
        $this->assertSame(['192.0.2.1/32'], collect($d['allowlist'])->pluck('cidr')->all());
        $this->assertTrue($d['can_manage']);
        $this->assertNotNull($d['tls'][0]['domain_id']);
        $this->assertArrayHasKey('expires_at', $d['tls'][0]);
    }

    public function test_unblock_one_and_many_reaches_crowdsec_and_is_audited_with_the_person(): void
    {
        [$base, $token, , $edge, $dep] = $this->ready();
        $entry = FirewallIpList::allTenants()->create(['organization_id' => $dep->organization_id, 'project_id' => $dep->project_id, 'list' => 'block', 'cidr' => '198.51.100.9/32']);

        // A bad key anywhere in the batch changes nothing.
        $this->svc($token)->postJson("{$base}/security/blocked/unblock", ['keys' => ['auto:203.0.113.5', 'auto:nope']])->assertStatus(422);
        $this->svc($token)->postJson("{$base}/security/blocked/unblock", ['keys' => ['auto:203.0.113.5', 'shell:$(reboot)']])->assertStatus(422);
        $this->assertSame([], $this->commands($edge, 'crowdsec.decisions'));
        $this->assertSame(2, FirewallBlockedIp::count());

        $this->svc($token)->postJson("{$base}/security/blocked/unblock", ['keys' => ['auto:203.0.113.5', 'auto:203.0.113.6', "manual:{$entry->id}"], 'note' => 'customer office', 'actor' => 'Hasa Admin <h@example.test>'])
            ->assertOk()->assertJsonPath('data.unblocked', ['203.0.113.5', '203.0.113.6', '198.51.100.9/32'])->assertJsonPath('data.ingress_servers', 1);
        $sent = collect($this->commands($edge, 'crowdsec.decisions'))->pluck('payload')->all();
        $this->assertEqualsCanonicalizing([['op' => 'delete', 'ip' => '203.0.113.5'], ['op' => 'delete', 'ip' => '203.0.113.6']], $sent);
        $this->assertSame(0, FirewallBlockedIp::count());
        $this->assertNull(FirewallIpList::allTenants()->find($entry->id));

        $logs = $this->audits($dep, 'enterprise.security.unblock');
        $this->assertCount(3, $logs);
        $this->assertSame('203.0.113.5', $logs[0]->meta['ip']);
        $this->assertSame('customer office', $logs[0]->meta['note']);
        $this->assertSame('acme', $logs[0]->meta['deployment']);
        $this->assertSame('Hasa Admin <h@example.test>', $logs[0]->meta['by']);
        $this->assertSame('crowdsecurity/http-probing', $logs[0]->meta['previous'][0]['scenario']);
    }

    public function test_another_projects_block_entry_cannot_be_unblocked_from_here(): void
    {
        [$base, $token, , , $dep] = $this->ready();
        $other = FirewallIpList::allTenants()->create(['organization_id' => $dep->organization_id, 'project_id' => null, 'list' => 'block', 'cidr' => '198.51.100.10/32']);
        $this->svc($token)->postJson("{$base}/security/blocked/unblock", ['keys' => ["manual:{$other->id}"]])->assertNotFound();
        $this->assertNotNull(FirewallIpList::allTenants()->find($other->id));
    }

    public function test_unblock_and_allow_list_with_an_expiry_feeds_the_crowdsec_whitelist(): void
    {
        [$base, $token, , $edge, $dep] = $this->ready();
        $until = now()->addDays(7)->startOfSecond();
        $this->svc($token)->postJson("{$base}/security/blocked/allow", ['ip' => '203.0.113.5', 'key' => 'auto:203.0.113.5', 'note' => 'partner VPN', 'expires_at' => $until->toIso8601String(), 'actor' => 'Ops'])
            ->assertCreated()->assertJsonPath('data.cidr', '203.0.113.5/32')->assertJsonPath('data.note', 'partner VPN');
        $this->assertSame([['op' => 'delete', 'ip' => '203.0.113.5']], collect($this->commands($edge, 'crowdsec.decisions'))->pluck('payload')->all());
        $e = FirewallIpList::allTenants()->where('list', 'allow')->sole();
        $this->assertSame($dep->project_id, $e->project_id);
        $this->assertTrue($e->expires_at->equalTo($until));
        $this->assertCount(1, $this->audits($dep, 'enterprise.security.allow'));
        $this->assertCount(1, $this->audits($dep, 'enterprise.security.unblock'));

        $whitelist = app(CrowdSecConfigService::class)->render(Domain::allTenants()->get())['whitelist'];
        $this->assertStringContainsString("IpInRange(evt.Meta.source_ip, '203.0.113.5/32')", $whitelist);

        $this->svc($token)->getJson("{$base}/security/allowlist")->assertOk()->assertJsonPath('data.0.cidr', '203.0.113.5/32');
        $this->svc($token)->postJson("{$base}/security/blocked/allow", ['ip' => 'not-an-ip'])->assertStatus(422);
        $this->svc($token)->postJson("{$base}/security/blocked/allow", ['ip' => '203.0.113.9', 'expires_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->svc($token)->deleteJson("{$base}/security/allowlist/{$e->id}", ['actor' => 'Ops'])->assertNoContent();
        $this->assertSame(0, FirewallIpList::allTenants()->where('list', 'allow')->count());
        $this->assertSame('203.0.113.5/32', $this->audits($dep, 'enterprise.security.allow_remove')->first()->meta['ip']);
    }

    public function test_block_guards_protected_allow_listed_and_own_addresses(): void
    {
        [$base, $token, , , $dep] = $this->ready();
        $post = fn (array $b) => $this->svc($token)->postJson("{$base}/security/blocked", $b + ['duration' => '24h']);

        $post(['ip' => 'example.com'])->assertStatus(422);
        $post(['ip' => '1.2.3.4', 'duration' => 'forever'])->assertStatus(422);
        $post(['ip' => '51.89.7.10'])->assertStatus(409)->assertJsonPath('error.code', 'protected_address');          // the node
        $post(['ip' => '51.254.220.0/24', 'override' => true])->assertStatus(409)->assertJsonPath('error.code', 'protected_address'); // the ingress
        $post(['ip' => '10.1.2.3', 'override' => true])->assertStatus(409)->assertJsonPath('error.code', 'protected_address');

        FirewallIpList::allTenants()->create(['organization_id' => $dep->organization_id, 'project_id' => $dep->project_id, 'list' => 'allow', 'cidr' => '192.0.2.0/24']);
        $post(['ip' => '192.0.2.7'])->assertStatus(409)->assertJsonPath('error.code', 'allow_listed');
        $post(['ip' => '2001:db8::1', 'admin_ip' => '2001:db8::1'])->assertStatus(409)->assertJsonPath('error.code', 'self_block');
        $this->assertSame(0, FirewallIpList::allTenants()->where('list', 'block')->count());

        $r = $post(['ip' => '192.0.2.7', 'override' => true, 'reason' => 'Credential stuffing', 'note' => 'ticket 42', 'actor' => 'Ops'])->assertCreated()
            ->assertJsonPath('data.cidr', '192.0.2.7/32')->assertJsonPath('data.note', 'Credential stuffing · ticket 42');
        $this->assertStringStartsWith('manual:', $r->json('data.key'));
        $e = FirewallIpList::allTenants()->where('list', 'block')->sole();
        $this->assertSame($dep->project_id, $e->project_id);
        $this->assertEqualsWithDelta(now()->addDay()->timestamp, $e->expires_at->timestamp, 5);
        $post(['ip' => '192.0.2.7', 'override' => true])->assertStatus(409)->assertJsonPath('error.code', 'already_blocked');

        $this->svc($token)->postJson("{$base}/security/blocked", ['ip' => '2001:db8:1::/48', 'duration' => 'permanent'])->assertCreated()->assertJsonPath('data.expires_at', null);
        $log = $this->audits($dep, 'enterprise.security.block')->first();
        $this->assertSame(['192.0.2.7/32', 'Credential stuffing', 'ticket 42', '24h', true], [$log->meta['ip'], $log->meta['reason'], $log->meta['note'], $log->meta['duration'], $log->meta['override']]);

        $rows = collect($this->svc($token)->getJson("{$base}/security")->json('data.blocked_ips'))->where('kind', 'manual');
        $this->assertCount(2, $rows);
    }

    public function test_only_the_deploy_ability_reaches_these_endpoints(): void
    {
        [$base, , $org] = $this->ready();
        [, $viewer] = $this->member($org, 'viewer');
        $this->svc($viewer)->postJson("{$base}/security/blocked/unblock", ['keys' => ['auto:203.0.113.5']])->assertForbidden();
        $this->svc($viewer)->postJson("{$base}/security/blocked", ['ip' => '1.2.3.4', 'duration' => '1h'])->assertForbidden();
        $this->assertSame(2, FirewallBlockedIp::count());
    }
}
