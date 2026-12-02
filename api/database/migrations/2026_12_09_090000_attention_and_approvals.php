<?php

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attention Center, Approval Center and super-admin SSH access, phase 1 (docs/attention-approvals/PLAN.md).
 *
 * - attention_rules / attention_cases / attention_case_activities: cases group the existing alerts per rule and
 *   subject (alerts.attention_case_id); alerts stay the producers' own record.
 * - approval_types / approval_actions, and the existing `approvals` table gains type, title, notes and cancel
 *   columns (it is the spec's approval_requests; nothing is copied).
 * - containers.stopped_by_panel_at: a completed container.stop, so an intended stop is never an incident.
 * - ssh_access_grants.open_ended / linux_user: super-administrator access with no expiry, still one keyed row.
 *
 * Re-runs the reference seeder so the attention.*, approvals.* and ssh.super_access permissions reach existing installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('containers', fn (Blueprint $t) => $t->timestamp('stopped_by_panel_at')->nullable());

        Schema::create('attention_rules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('key', 60);
            $t->string('name', 160);
            $t->string('category', 30);                 // infrastructure | deployments | security | hosting | finance | approvals
            $t->text('description')->nullable();
            $t->string('priority', 10)->default('medium'); // low | medium | high | critical
            $t->string('operator', 2)->nullable();      // > or <, for thresholds
            $t->float('threshold')->nullable();
            $t->float('critical_threshold')->nullable(); // crossing it raises the case to critical
            $t->string('unit', 20)->nullable();
            $t->unsignedInteger('duration_minutes')->default(0);
            $t->unsignedInteger('cooldown_minutes')->default(30);
            $t->boolean('auto_resolve')->default(true);
            $t->boolean('enabled')->default(true);
            $t->string('alert_metric', 40)->nullable(); // the alert_rules metric this rule's threshold writes to
            $t->timestamp('last_run_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'key']);
        });

        Schema::create('attention_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->unsignedBigInteger('number');
            $t->foreignUuid('attention_rule_id')->nullable()->constrained('attention_rules')->nullOnDelete();
            $t->string('rule_key', 60);
            $t->string('fingerprint', 190);
            $t->string('category', 30);
            $t->string('priority', 10);
            $t->string('status', 20)->default('open'); // open | acknowledged | resolved
            $t->string('title', 255);
            $t->text('summary')->nullable();
            $t->string('source', 30);                  // alert | deployment | approval | ssh
            $t->string('subject_type', 40)->nullable();
            $t->string('subject_id', 64)->nullable();
            $t->string('subject_name', 190)->nullable();
            $t->string('link', 255)->nullable();
            $t->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('first_seen_at');
            $t->timestamp('last_seen_at');
            $t->unsignedInteger('occurrences')->default(1);
            $t->boolean('suppressed')->default(false);
            $t->timestamp('acknowledged_at')->nullable();
            $t->foreignUuid('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('resolution', 20)->nullable();   // auto | manual
            $t->timestamps();
            $t->index(['organization_id', 'status', 'priority']);
            $t->index(['organization_id', 'fingerprint']);
            $t->index(['organization_id', 'assigned_to', 'status']);
        });

        Schema::create('attention_case_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('attention_case_id')->constrained('attention_cases')->cascadeOnDelete();
            $t->uuid('actor_id')->nullable();
            $t->string('actor', 190);
            $t->string('event', 40);
            $t->text('notes')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['attention_case_id', 'id']);
            $t->index(['organization_id', 'created_at']);
        });

        Schema::table('alerts', function (Blueprint $t) {
            $t->uuid('attention_case_id')->nullable()->index();
        });

        Schema::create('approval_types', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('key', 60);
            $t->string('category', 30);
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->string('mode', 10)->default('role');   // role | always | never
            $t->json('exempt_roles')->nullable();
            $t->unsignedInteger('ttl_hours')->default(24);
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['organization_id', 'key']);
        });

        Schema::table('approvals', function (Blueprint $t) {
            $t->string('approval_type', 60)->nullable()->index();
            $t->string('title', 255)->nullable();
            $t->text('summary')->nullable();
            $t->string('priority', 10)->default('normal'); // normal | urgent
            $t->string('subject_name', 190)->nullable();
            $t->string('link', 255)->nullable();
            $t->text('decision_notes')->nullable();
            $t->uuid('cancelled_by')->nullable();
            $t->timestamp('cancelled_at')->nullable();
        });

        Schema::create('approval_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('approval_id')->constrained('approvals')->cascadeOnDelete();
            $t->uuid('actor_id')->nullable();
            $t->string('actor', 190);
            $t->string('action', 30);                  // requested | approved | rejected | cancelled | expired | comment
            $t->text('notes')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['approval_id', 'id']);
            $t->index(['organization_id', 'created_at']);
        });

        Schema::table('ssh_access_grants', function (Blueprint $t) {
            $t->boolean('open_ended')->default(false);
            $t->string('linux_user', 32)->nullable();
        });

        if (DB::table('roles')->count() > 0) {
            (new ReferenceDataSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::table('ssh_access_grants', fn (Blueprint $t) => $t->dropColumn(['open_ended', 'linux_user']));
        Schema::dropIfExists('approval_actions');
        Schema::table('approvals', fn (Blueprint $t) => $t->dropIndex(['approval_type']));
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn(['approval_type', 'title', 'summary', 'priority', 'subject_name', 'link', 'decision_notes', 'cancelled_by', 'cancelled_at']));
        Schema::dropIfExists('approval_types');
        Schema::table('alerts', fn (Blueprint $t) => $t->dropIndex(['attention_case_id']));
        Schema::table('alerts', fn (Blueprint $t) => $t->dropColumn('attention_case_id'));
        Schema::dropIfExists('attention_case_activities');
        Schema::dropIfExists('attention_cases');
        Schema::dropIfExists('attention_rules');
        Schema::table('containers', fn (Blueprint $t) => $t->dropColumn('stopped_by_panel_at'));
    }
};
