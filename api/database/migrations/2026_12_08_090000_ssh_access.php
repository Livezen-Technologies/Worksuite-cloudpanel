<?php

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SSH Access Management, phase 1 (docs/ssh-access/PLAN.md §2): temporary access records, their policies and an
 * append-only event timeline. A request is a grant in `pending`; public keys are the existing `user_ssh_keys`;
 * every event is also written to the hash-chained `audit_logs`. Nothing here reaches a node.
 *
 * Re-runs the reference seeder so the new ssh.* permissions reach role_permissions on an existing install.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssh_access_policies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('scope', 20)->default('organization'); // organization | environment | server_group | server
            $t->string('scope_value', 64)->nullable();         // environment name, server_group id or server id
            $t->json('access_levels');
            $t->json('connection_methods');
            $t->unsignedInteger('max_duration_minutes')->default(1440);
            $t->unsignedTinyInteger('max_extensions')->default(2);
            $t->string('approval', 32)->default('production_or_privileged'); // always | production_or_privileged | never
            $t->boolean('require_mfa')->default(true);
            $t->boolean('allow_sudo')->default(true);
            $t->json('allowed_cidrs')->nullable();
            $t->unsignedTinyInteger('max_concurrent_sessions')->default(2);
            $t->boolean('enabled')->default(true);
            $t->boolean('is_default')->default(false);
            $t->timestamps();
            $t->index(['organization_id', 'scope', 'scope_value']);
        });

        Schema::create('ssh_access_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('server_id')->constrained('servers')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignUuid('user_ssh_key_id')->nullable()->constrained('user_ssh_keys')->nullOnDelete();
            $t->foreignUuid('policy_id')->nullable()->constrained('ssh_access_policies')->nullOnDelete();
            $t->json('policy_snapshot');
            $t->uuid('project_id')->nullable();
            $t->string('access_level', 20);   // monitoring | standard | admin | custom
            $t->json('connection_methods');   // web | ssh | sftp
            $t->text('purpose');
            $t->string('ticket_ref', 120)->nullable();
            $t->unsignedInteger('duration_minutes');
            $t->string('status', 20)->default('pending');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('original_expires_at')->nullable();
            $t->unsignedTinyInteger('extensions')->default(0);
            $t->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->text('decision_notes')->nullable();
            $t->foreignUuid('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->text('revoke_reason')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status']);
            $t->index(['server_id', 'status']);
            $t->index(['user_id', 'status']);
            $t->index(['status', 'expires_at']);
        });

        Schema::create('ssh_access_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('ssh_access_grant_id')->nullable()->constrained('ssh_access_grants')->cascadeOnDelete();
            $t->uuid('server_id')->nullable()->index();
            $t->uuid('user_id')->nullable()->index();   // the grantee
            $t->uuid('actor_id')->nullable();
            $t->string('actor', 190);
            $t->string('event', 40);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->text('notes')->nullable();
            $t->json('meta')->nullable();
            $t->string('ip', 64)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'created_at']);
            $t->index(['ssh_access_grant_id', 'id']);
        });

        if (DB::table('roles')->count() > 0) {
            (new ReferenceDataSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ssh_access_events');
        Schema::dropIfExists('ssh_access_grants');
        Schema::dropIfExists('ssh_access_policies');
    }
};
