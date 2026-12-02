<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Approval;
use App\Models\ApprovalAction;
use App\Models\ApprovalType;
use App\Models\AttentionCase;
use App\Models\AttentionRule;
use App\Models\Container;
use App\Models\MaintenanceWindow;
use App\Models\Organization;
use App\Models\Server;
use App\Models\SshAccessEvent;
use App\Models\SshAccessGrant;
use App\Models\UserSshKey;
use App\Services\AttentionService;
use App\Services\SshAccessService;
use App\Support\Tenant;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Attention Center cases, Approval Center requests and super-administrator SSH access (docs/attention-approvals/PLAN.md). */
class AttentionApprovalsTest extends TestCase
{
    private Organization $org;

    private Server $server;

    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $org, $token] = $this->org('super_admin');
        $this->org = $org;
        $this->u['super'] = [$super, $token];
        foreach (['infra' => 'infra_admin', 'devops' => 'devops', 'staff' => 'support', 'viewer' => 'viewer', 'dev' => 'developer', 'owner2' => 'owner'] as $k => $role) {
            $this->u[$k] = $this->member($org, $role);
        }
        $this->server = $this->server($org, ['environment' => 'production']);
    }

    private function as(string $who): static
    {
        return $this->api($this->u[$who][1]);
    }

    private function id(string $who): string
    {
        return $this->u[$who][0]->id;
    }

    private function sync(): array
    {
        return app(Tenant::class)->as($this->org->id, fn () => app(AttentionService::class)->sync());
    }

    private function alert(array $attrs): Alert
    {
        return Alert::allTenants()->create(array_merge(['organization_id' => $this->org->id, 'status' => 'open', 'severity' => 'critical', 'title' => 'x'], $attrs));
    }

    private function container(string $name = 'api'): Container
    {
        return Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => $name, 'image' => 'i',
            'docker_id' => 'd'.Str::random(8), 'state' => 'exited', 'exit_code' => 1]);
    }

    // ------------------------------------------------------------ cases

    public function test_alerts_become_one_case_per_rule_and_subject_and_the_case_resolves_on_recovery(): void
    {
        $c = $this->container();
        // The same container reported by uptime and by the DEVOPS check: one case, two linked alerts.
        $a1 = $this->alert(['resource_type' => 'container', 'resource_id' => $c->id, 'title' => 'api exited unexpectedly']);
        $a2 = $this->alert(['resource_type' => 'container', 'resource_id' => $c->id, 'source' => 'devops', 'check_key' => 'container.state',
            'fingerprint' => 'devops:container.state:container:'.$c->id, 'title' => 'api is exited but its app should be running.']);

        $s = $this->sync();
        $this->assertSame(1, $s['opened']);
        $this->assertSame(2, $s['linked']);
        $case = AttentionCase::allTenants()->sole();
        $this->assertSame(['container.unexpected_exit', 'critical', 'infrastructure', 'api'], [$case->rule_key, $case->priority, $case->category, $case->subject_name]);
        $this->assertSame($case->id, $a1->fresh()->attention_case_id);
        $this->assertSame($case->id, $a2->fresh()->attention_case_id);
        $this->assertEqualsWithDelta(now()->addHours(4)->timestamp, $case->due_at->timestamp, 5, 'SLA 4 h (owner 2026-12-02)');

        $this->assertSame(0, $this->sync()['opened'], 'dedupe: no second case');

        // Recovery: every alert resolved → the case resolves itself.
        $a1->update(['status' => 'resolved']);
        $this->assertSame(0, $this->sync()['resolved'], 'one alert still open');
        $a2->update(['status' => 'resolved']);
        $this->assertSame(1, $this->sync()['resolved']);
        $this->assertSame(['resolved', 'auto'], [$case->fresh()->status, $case->fresh()->resolution]);

        // Back inside the cooldown: the same case reopens.
        $a3 = $this->alert(['resource_type' => 'container', 'resource_id' => $c->id, 'title' => 'api exited unexpectedly']);
        $this->assertSame(1, $this->sync()['reopened']);
        $this->assertSame(['open', 2], [$case->fresh()->status, $case->fresh()->occurrences]);
        $this->assertSame(1, AttentionCase::allTenants()->count());

        // Outside the cooldown: a new case.
        $a3->update(['status' => 'resolved']);
        $this->sync();
        AttentionCase::allTenants()->whereKey($case->id)->update(['resolved_at' => now()->subHours(2)]);
        $this->alert(['resource_type' => 'container', 'resource_id' => $c->id, 'title' => 'api exited unexpectedly']);
        $this->assertSame(1, $this->sync()['opened']);
        $this->assertSame(2, AttentionCase::allTenants()->count());

        $events = \App\Models\AttentionCaseActivity::allTenants()->where('attention_case_id', $case->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['opened', 'alert_linked', 'alert_linked', 'auto_resolved', 'reopened', 'alert_linked', 'auto_resolved'], $events);
    }

    public function test_rule_mapping_priority_thresholds_disabled_rules_and_maintenance(): void
    {
        app(Tenant::class)->as($this->org->id, fn () => app(\App\Services\AlertService::class)->seedDefaults($this->org));
        $this->sync();
        $disk = AlertRuleId::of($this->org, 'disk');
        // Disk: medium, critical over 95 %.
        $this->alert(['alert_rule_id' => $disk, 'resource_type' => 'Server', 'resource_id' => $this->server->id, 'severity' => 'warning', 'value' => 88, 'title' => 'DISK > 80% on s']);
        $s2 = $this->server($this->org);
        $this->alert(['alert_rule_id' => $disk, 'resource_type' => 'Server', 'resource_id' => $s2->id, 'severity' => 'warning', 'value' => 97, 'title' => 'DISK > 80% on s2']);
        // Website down (uptime), an unknown producer (edge), and a disabled rule.
        $this->alert(['resource_type' => 'domain', 'resource_id' => (string) Str::uuid(), 'title' => 'shop.example is down']);
        $this->alert(['resource_type' => 'server', 'resource_id' => $this->server->id, 'severity' => 'warning', 'title' => 'Edge failover on s']);
        AttentionRule::allTenants()->where('key', 'container.unhealthy')->update(['enabled' => false]);
        $this->alert(['resource_type' => 'container', 'resource_id' => $this->container('w')->id, 'severity' => 'warning', 'title' => 'w is unhealthy']);

        $this->sync();
        $cases = AttentionCase::allTenants()->get();
        $this->assertSame(['medium', 'critical'], [
            $cases->where('rule_key', 'server.disk')->firstWhere('subject_id', $this->server->id)->priority,
            $cases->where('rule_key', 'server.disk')->firstWhere('subject_id', $s2->id)->priority,
        ]);
        $this->assertSame('critical', $cases->firstWhere('rule_key', 'app.http_down')->priority);
        $this->assertSame('medium', $cases->firstWhere('rule_key', 'monitoring.other')->priority, 'its own severity (warning) sets the priority');
        $this->assertNull($cases->firstWhere('rule_key', 'container.unhealthy'), 'a disabled rule opens no case');

        // Thresholds written through to the default alert rules (one threshold, not two).
        $this->assertSame(80.0, (float) \App\Models\AlertRule::allTenants()->whereKey($disk)->value('threshold'));
        $this->assertSame(85.0, (float) \App\Models\AlertRule::allTenants()->where('organization_id', $this->org->id)->where('metric', 'ram')->value('threshold'));

        // A maintenance window on the server: case kept but suppressed and not counted.
        MaintenanceWindow::allTenants()->create(['organization_id' => $this->org->id, 'name' => 'patching', 'server_id' => $s2->id,
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'suppress_alerts' => true]);
        $before = $this->as('super')->getJson('/api/v1/attention/overview')->json('data.counters.critical');
        $this->sync();
        $this->assertTrue($cases->where('rule_key', 'server.disk')->firstWhere('subject_id', $s2->id)->fresh()->suppressed);
        $after = $this->as('super')->getJson('/api/v1/attention/overview')->assertOk()->json('data.counters');
        $this->assertSame($before - 1, $after['critical']);
        $this->assertSame(1, $after['suppressed']);
    }

    public function test_deployments_failed_and_stuck_open_and_close_cases(): void
    {
        $app = \App\Models\Application::allTenants()->create(['organization_id' => $this->org->id, 'name' => 'shop', 'status' => 'running', 'server_id' => $this->server->id, 'source_type' => 'image']);
        $d = \App\Models\Deployment::allTenants()->create(['organization_id' => $this->org->id, 'application_id' => $app->id, 'status' => 'failed']);
        $stuck = \App\Models\Deployment::allTenants()->create(['organization_id' => $this->org->id, 'application_id' => $app->id, 'status' => 'running']);
        \App\Models\Deployment::allTenants()->whereKey($stuck->id)->update(['created_at' => now()->subMinutes(30)]);
        \App\Models\Deployment::allTenants()->whereKey($d->id)->update(['created_at' => now()->subMinutes(40)]);
        $this->sync();
        $this->assertEqualsCanonicalizing(['deployment.failed', 'deployment.stuck'], AttentionCase::allTenants()->pluck('rule_key')->all());

        $stuck->update(['status' => 'succeeded']);
        $this->sync();
        $this->assertSame(0, AttentionCase::allTenants()->whereIn('status', AttentionCase::OPEN)->count(), 'the latest deployment succeeded');
    }

    public function test_case_actions_and_permissions(): void
    {
        $c = $this->container();
        $this->alert(['resource_type' => 'container', 'resource_id' => $c->id, 'title' => 'api exited unexpectedly']);
        $this->sync();
        $id = AttentionCase::allTenants()->sole()->id;

        $this->as('dev')->getJson('/api/v1/attention/cases')->assertForbidden();
        $this->as('viewer')->getJson('/api/v1/attention/cases')->assertOk()->assertJsonCount(1, 'data');
        $this->as('viewer')->postJson("/api/v1/attention/cases/{$id}/acknowledge")->assertForbidden();
        $this->as('staff')->patchJson('/api/v1/attention/rules/'.AttentionRule::allTenants()->first()->id, ['priority' => 'low'])->assertForbidden();

        $this->as('staff')->postJson("/api/v1/attention/cases/{$id}/acknowledge")->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->as('staff')->postJson("/api/v1/attention/cases/{$id}/assign", ['user_id' => $this->id('infra')])->assertOk()->assertJsonPath('data.assigned_to.id', $this->id('infra'));
        $this->as('infra')->getJson('/api/v1/attention/cases?view=mine')->assertJsonCount(1, 'data');
        $this->as('infra')->getJson('/api/v1/attention/overview')->assertJsonPath('data.counters.assigned_to_me', 1);
        $this->as('staff')->postJson("/api/v1/attention/cases/{$id}/assign", ['user_id' => (string) Str::uuid()])->assertStatus(422);
        $this->as('infra')->postJson("/api/v1/attention/cases/{$id}/comment", ['notes' => 'Looking at the logs'])->assertCreated();
        $this->as('infra')->postJson("/api/v1/attention/cases/{$id}/resolve")->assertStatus(422);
        $this->as('infra')->postJson("/api/v1/attention/cases/{$id}/resolve", ['notes' => 'Fixed the env var and restarted'])->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolution', 'manual');
        $this->assertSame('resolved', Alert::allTenants()->sole()->status, 'resolving a case resolves its alerts');
        $this->as('infra')->postJson("/api/v1/attention/cases/{$id}/acknowledge")->assertStatus(409);

        $show = $this->as('viewer')->getJson("/api/v1/attention/cases/{$id}")->assertOk()->json('data');
        $this->assertSame(['opened', 'alert_linked', 'acknowledged', 'assigned', 'comment', 'resolved'], array_column($show['activity'], 'event'));
        $this->assertCount(1, $show['alerts']);
        foreach (['attention.acknowledged', 'attention.assigned', 'attention.comment', 'attention.resolved'] as $action) {
            $this->assertTrue(\App\Models\AuditLog::where('action', $action)->where('resource_id', $id)->exists(), $action);
        }

        // Rules: thresholds validated and written through.
        $cpu = AttentionRule::allTenants()->where('key', 'server.cpu')->sole();
        $this->as('infra')->patchJson("/api/v1/attention/rules/{$cpu->id}", ['threshold' => 150])->assertStatus(422);
        $this->as('infra')->patchJson("/api/v1/attention/rules/{$cpu->id}", ['threshold' => 75, 'cooldown_minutes' => 5, 'priority' => 'critical'])->assertOk();
        // Owner 2026-12-02: one 4-hour SLA for every priority by default.
        $this->as('super')->getJson('/api/v1/attention/settings')->assertOk()
            ->assertJsonPath('data.sla', ['critical' => 240, 'high' => 240, 'medium' => 240, 'low' => 240]);
        $this->as('super')->patchJson('/api/v1/attention/settings', ['sla' => ['critical' => 30, 'high' => 120, 'medium' => 600, 'low' => 2000]])->assertOk()->assertJsonPath('data.sla.critical', 30);
        $this->as('infra')->getJson('/api/v1/attention/activity')->assertOk()->assertJsonPath('data.0.event', 'resolved');
    }

    public function test_other_organisations_see_none_of_it(): void
    {
        $this->alert(['resource_type' => 'container', 'resource_id' => $this->container()->id, 'title' => 'api exited unexpectedly']);
        $this->sync();
        [, , $other] = $this->org('super_admin');
        $this->api($other)->getJson('/api/v1/attention/cases')->assertOk()->assertJsonCount(0, 'data');
        $this->api($other)->getJson('/api/v1/attention/cases/'.AttentionCase::allTenants()->sole()->id)->assertNotFound();
    }

    // ------------------------------------------------------------ approvals

    private function parkRemoval(string $who): string
    {
        $c = Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => 'db', 'image' => 'postgres',
            'docker_id' => 'd'.Str::random(6), 'state' => 'running']);

        return $this->as($who)->postJson("/api/v1/containers/{$c->id}/actions", ['action' => 'remove'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending_approval')->json('data.approval_id');
    }

    public function test_a_parked_action_is_a_typed_request_with_a_follow_up_case_and_the_requester_cannot_decide(): void
    {
        [, $owner] = $this->member($this->org, 'owner');
        $id = $this->parkRemoval('owner2');
        $a = Approval::allTenants()->find($id);
        $this->assertSame(['containers.delete', 'Delete a production container', 'db'], [$a->approval_type, $a->title, $a->subject_name]);
        $case = AttentionCase::allTenants()->where('source', 'approval')->sole();
        $this->assertSame(['approval.pending', 'infrastructure', 'open'], [$case->rule_key, $case->category, $case->status]);
        $this->as('super')->getJson('/api/v1/attention/overview')->assertJsonPath('data.counters.pending_approval', 1);

        // The requester: neither approve nor reject; may cancel only their own.
        $this->as('owner2')->postJson("/api/v1/approvals/{$id}/approve")->assertForbidden();
        $this->as('owner2')->postJson("/api/v1/approvals/{$id}/reject", ['notes' => 'nope'])->assertForbidden();
        $this->api($owner)->postJson("/api/v1/approvals/{$id}/cancel")->assertForbidden();
        // No decide permission.
        $this->as('staff')->postJson("/api/v1/approvals/{$id}/approve")->assertForbidden();
        $this->as('staff')->getJson("/api/v1/approvals/{$id}")->assertOk()->assertJsonPath('data.can.approve', false);
        // Reject needs a note.
        $this->as('infra')->postJson("/api/v1/approvals/{$id}/reject")->assertStatus(422);

        $this->as('infra')->postJson("/api/v1/approvals/{$id}/approve", ['notes' => 'Checked the backup first'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decision_notes', 'Checked the backup first');
        $this->assertSame('resolved', $case->fresh()->status);
        $this->assertSame(['requested', 'approved'], ApprovalAction::allTenants()->where('approval_id', $id)->orderBy('id')->pluck('action')->all());
        $this->assertSame(1, \App\Models\AgentCommand::allTenants()->where('type', 'container.remove')->count(), 'the parked action ran');

        $show = $this->as('owner2')->getJson("/api/v1/approvals/{$id}")->assertOk()->json('data');
        $this->assertSame('approved', $show['status']);
        $this->assertCount(2, $show['history']);
        $this->as('super')->getJson('/api/v1/approvals?status=history')->assertJsonCount(1, 'data');
        $this->as('super')->getJson('/api/v1/approvals/overview')->assertJsonPath('data.counters.approved_today', 1);
    }

    public function test_cancel_reject_and_type_configuration(): void
    {
        $id = $this->parkRemoval('owner2');
        $this->as('owner2')->postJson("/api/v1/approvals/{$id}/cancel", ['notes' => 'Wrong container'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, AttentionCase::allTenants()->whereIn('status', AttentionCase::OPEN)->count());

        $id2 = $this->parkRemoval('owner2');
        $this->as('infra')->postJson("/api/v1/approvals/{$id2}/reject", ['notes' => 'Still in use'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(0, \App\Models\AgentCommand::allTenants()->where('type', 'container.remove')->count());

        // Configuration: only approvals.configure; mode never → no request; exemption → no request.
        $type = ApprovalType::allTenants()->where('organization_id', $this->org->id)->where('key', 'containers.delete')->sole();
        $this->as('infra')->patchJson("/api/v1/approvals/types/{$type->id}", ['mode' => 'never'])->assertForbidden();
        $this->as('super')->patchJson("/api/v1/approvals/types/{$type->id}", ['mode' => 'banana'])->assertStatus(422);
        $this->as('super')->patchJson("/api/v1/approvals/types/{$type->id}", ['mode' => 'never'])->assertOk();
        $c = Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => 'tmp', 'image' => 'x', 'docker_id' => 'dz', 'state' => 'running']);
        $this->as('owner2')->postJson("/api/v1/containers/{$c->id}/actions", ['action' => 'remove'])->assertStatus(202)->assertJsonStructure(['data' => ['job_id']]);

        $this->as('super')->patchJson("/api/v1/approvals/types/{$type->id}", ['mode' => 'role', 'exempt_roles' => ['super_admin', 'owner']])->assertOk();
        $c2 = Container::allTenants()->create(['organization_id' => $this->org->id, 'server_id' => $this->server->id, 'name' => 'tmp2', 'image' => 'x', 'docker_id' => 'dy', 'state' => 'running']);
        $this->as('owner2')->postJson("/api/v1/containers/{$c2->id}/actions", ['action' => 'remove'])->assertStatus(202)->assertJsonStructure(['data' => ['job_id']]);

        $types = $this->as('viewer')->getJson('/api/v1/approvals/types')->assertOk()->json('data.types');
        $this->assertCount(count(\App\Services\ApprovalCenter::TYPES), $types);
        $this->assertTrue(collect($types)->firstWhere('key', 'ssh.temporary_access')['wired']);
        $this->assertFalse(collect($types)->firstWhere('key', 'finance.refund')['wired']);
        $this->as('dev')->getJson('/api/v1/approvals/types')->assertForbidden();
    }

    public function test_requests_expire_and_close_their_case(): void
    {
        $id = $this->parkRemoval('owner2');
        Approval::allTenants()->whereKey($id)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('attention:sync')->assertSuccessful();
        $this->assertSame('expired', Approval::allTenants()->find($id)->status);
        $this->assertSame(0, AttentionCase::allTenants()->whereIn('status', AttentionCase::OPEN)->count());
        $this->as('infra')->postJson("/api/v1/approvals/{$id}/approve")->assertStatus(409);
    }

    // ------------------------------------------------------------ SSH through the Approval Center

    private function sshBody(array $over = []): array
    {
        return array_merge(['access_level' => 'standard', 'connection_methods' => ['web'], 'duration_minutes' => 60, 'purpose' => 'Check the disk on the node (TCK-9)'], $over);
    }

    public function test_a_staff_ssh_request_is_an_approval_request_and_both_screens_stay_in_step(): void
    {
        $g = $this->as('staff')->postJson("/api/v1/servers/{$this->server->id}/ssh/access", $this->sshBody())->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data.id');
        $a = Approval::allTenants()->where('resource_type', 'ssh_access')->where('resource_id', $g)->sole();
        $this->assertSame(['ssh.temporary_access', 'pending'], [$a->approval_type, $a->status]);
        $this->assertSame('security', AttentionCase::allTenants()->where('subject_id', $a->id)->sole()->category);

        // The staff member sees their own request but cannot decide it; infra approves from the Approval Center.
        $this->as('staff')->getJson('/api/v1/approvals?status=pending')->assertJsonCount(1, 'data');
        $this->as('staff')->postJson("/api/v1/approvals/{$a->id}/approve")->assertForbidden();
        $this->as('infra')->postJson("/api/v1/approvals/{$a->id}/approve", ['notes' => 'ok'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('active', SshAccessGrant::allTenants()->find($g)->status);
        $this->assertSame('resolved', AttentionCase::allTenants()->where('subject_id', $a->id)->sole()->status);

        // Rejected on the SSH screen → rejected in the Approval Center.
        $g2 = $this->as('staff')->postJson("/api/v1/servers/{$this->server->id}/ssh/access", $this->sshBody())->json('data.id');
        $this->as('devops')->postJson("/api/v1/ssh/access/{$g2}/reject", ['notes' => 'Use the runbook instead'])->assertOk();
        $this->assertSame(['rejected', 'Use the runbook instead'], [Approval::allTenants()->where('resource_id', $g2)->value('status'), Approval::allTenants()->where('resource_id', $g2)->value('decision_notes')]);

        // Cancelled by the requester in the Approval Center → withdrawn on the SSH side.
        $g3 = $this->as('staff')->postJson("/api/v1/servers/{$this->server->id}/ssh/access", $this->sshBody())->json('data.id');
        $a3 = Approval::allTenants()->where('resource_id', $g3)->sole();
        $this->as('staff')->postJson("/api/v1/approvals/{$a3->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('revoked', SshAccessGrant::allTenants()->find($g3)->status);
        $this->assertSame('withdrawn', SshAccessEvent::allTenants()->where('ssh_access_grant_id', $g3)->orderByDesc('id')->value('event'));

        // An auto-approved access never creates a request.
        $dev = $this->server($this->org, ['environment' => 'development']);
        $this->as('infra')->postJson("/api/v1/servers/{$dev->id}/ssh/access", $this->sshBody())->assertJsonPath('data.status', 'active');
        $this->assertSame(3, Approval::allTenants()->where('resource_type', 'ssh_access')->count());
    }

    // ------------------------------------------------------------ super administrator access

    public function test_super_admin_access_is_open_ended_recorded_and_revocable(): void
    {
        $key = UserSshKey::create(['user_id' => $this->id('super'), 'name' => 'mac book', 'public_key' => 'ssh-ed25519 AAAA'.Str::random(40), 'fingerprint' => 'SHA256:'.Str::random(43)]);
        $panel = $this->as('super')->getJson("/api/v1/servers/{$this->server->id}/ssh/super-access")->assertOk()->json('data');
        $this->assertTrue($panel['available']);
        $this->assertNull($panel['grant']);
        $this->assertFalse($panel['connect']['enabled']);

        $data = $this->as('super')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'root', 'user_ssh_key_id' => $key->id])
            ->assertCreated()->json('data');
        $g = $data['grant'];
        $this->assertSame(['active', true, 'root', null, null], [$g['status'], $g['open_ended'], $g['linux_user'], $g['expires_at'], $g['expires_in_seconds']]);
        $this->assertSame(0, Approval::allTenants()->count(), 'no approval request');

        // Commands: built from the address, user and key name; never a password or key material.
        $cmds = collect($data['commands'])->pluck('command', 'id');
        $this->assertSame("ssh -i ~/.ssh/mac_book root@{$this->server->ip}", $cmds['unix']);
        $this->assertStringContainsString('$env:USERPROFILE\\.ssh\\mac_book', $cmds['windows']);
        $this->assertStringContainsString('-J ', $cmds['gateway']);
        $json = json_encode($data);
        $this->assertStringNotContainsString($key->public_key, $json);
        $this->assertStringNotContainsStringIgnoringCase('password', implode(' ', $cmds->all()));

        // Asking again returns the same grant; changing the Linux user is recorded.
        $again = $this->as('super')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'ubuntu'])->json('data.grant');
        $this->assertSame($g['id'], $again['id']);
        $this->assertSame('ubuntu', $again['linux_user']);
        $this->assertSame(['super_access_opened', 'super_access_changed'], SshAccessEvent::allTenants()->where('ssh_access_grant_id', $g['id'])->orderBy('id')->pluck('event')->all());
        $this->assertTrue(\App\Models\AuditLog::where('action', 'ssh.super_access_opened')->exists());

        // No expiry: the job never ends it, extend is refused, the gateway decision allows it.
        $this->travel(30)->days();
        $this->artisan('ssh:expire')->assertSuccessful();
        $grant = SshAccessGrant::allTenants()->find($g['id']);
        $this->assertSame('active', $grant->effectiveStatus());
        app(Tenant::class)->set($this->org->id);
        $this->assertTrue(app(SshAccessService::class)->authorizeConnection($grant, $this->u['super'][0], 'ssh'));
        $this->travelBack();
        $this->as('super')->postJson("/api/v1/ssh/access/{$g['id']}/extend", ['minutes' => 60])->assertStatus(409);
        $this->as('super')->getJson("/api/v1/servers/{$this->server->id}/ssh/access")->assertJsonPath('stats.active', 1);

        // Revocable by an approver with ssh.revoke, and then gone from the gateway decision.
        $this->as('infra')->postJson("/api/v1/ssh/access/{$g['id']}/revoke", ['reason' => 'Rotating access'])->assertOk()->assertJsonPath('data.status', 'revoked');
        app(Tenant::class)->set($this->org->id);
        $this->assertFalse(app(SshAccessService::class)->authorizeConnection($grant->fresh(), $this->u['super'][0], 'ssh'));
    }

    public function test_only_super_admins_get_open_ended_access_and_staff_are_unchanged(): void
    {
        $this->as('infra')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'root'])->assertForbidden();
        $this->as('staff')->getJson("/api/v1/servers/{$this->server->id}/ssh/super-access")->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.commands', []);
        $this->as('super')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'Root; rm -rf'])->assertStatus(422);
        $this->as('super')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'root', 'user_ssh_key_id' => (string) Str::uuid()])->assertStatus(422);

        // A custom role holding ssh.super_access still cannot use it: the role must be super_admin.
        $role = \App\Models\Role::create(['name' => 'ops_custom', 'label' => 'Ops custom', 'scope' => 'platform']);
        $perm = \App\Models\Permission::where('name', 'ssh.super_access')->sole();
        $role->permissions()->attach($perm->id, ['constraint' => 'all', 'requires_approval' => false]);
        app(\App\Support\Rbac::class)->flush();
        [, $custom] = $this->member($this->org, 'ops_custom');
        $this->api($custom)->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'root'])->assertForbidden();

        // A disabled policy still refuses everyone (fail closed).
        app(Tenant::class)->as($this->org->id, fn () => \App\Models\SshAccessPolicy::create(array_merge(SshAccessService::defaults(), [
            'name' => 'Locked', 'scope' => 'server', 'scope_value' => $this->server->id, 'enabled' => false, 'is_default' => false])));
        $this->as('super')->postJson("/api/v1/servers/{$this->server->id}/ssh/super-access", ['linux_user' => 'root'])->assertStatus(409);

        // Staff: purpose, duration, a second person, an expiry, as before.
        $this->as('staff')->postJson("/api/v1/servers/{$this->server->id}/ssh/access", $this->sshBody(['purpose' => 'short']))->assertStatus(422);
        $this->as('staff')->postJson("/api/v1/servers/{$this->server->id}/ssh/access", $this->sshBody(['duration_minutes' => 0]))->assertStatus(422);
    }

    // ------------------------------------------------------------ counters

    public function test_header_counters_follow_permissions(): void
    {
        $this->alert(['resource_type' => 'container', 'resource_id' => $this->container()->id, 'title' => 'api exited unexpectedly']);
        $this->sync();
        $this->parkRemoval('owner2');
        $c = $this->as('super')->getJson('/api/v1/attention/counters')->assertOk()->json('data');
        $this->assertSame([2, 1, 1], [$c['attention']['open'], $c['attention']['critical'], $c['approvals']['pending']]);
        $d = $this->as('dev')->getJson('/api/v1/attention/counters')->assertOk()->json('data');
        $this->assertArrayNotHasKey('attention', $d);
        $this->assertArrayNotHasKey('approvals', $d);
        $this->assertSame(1, $this->as('staff')->getJson('/api/v1/attention/counters')->json('data.approvals.awaiting_me'));
    }
}

/** Test helper: the id of the organisation's default alert rule for a metric. */
final class AlertRuleId
{
    public static function of(Organization $org, string $metric): string
    {
        return \App\Models\AlertRule::allTenants()->where('organization_id', $org->id)->where('metric', $metric)->where('is_default', true)->value('id');
    }
}
