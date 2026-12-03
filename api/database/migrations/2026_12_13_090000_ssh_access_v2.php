<?php

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SSH access, spec v2 (docs/ssh-access/PLAN.md §11):
 *  - ssh_server_managers: the per-server assignment behind the `assigned` constraint on ssh.* permissions
 *    (the "Server Manager" template role holds its SSH permissions as `assigned`);
 *  - the approval limits a Super Admin sets per server (policy: manager_max_profile, manager_may_revoke) and whether
 *    emergency root is offered there;
 *  - grants: the emergency (break-glass) flag;
 *  - events: where an event came from (panel or the server's agent) and the agent's own event id, so events shipped
 *    twice with a heartbeat are stored once.
 *
 * Re-runs the reference seeder so the new server_manager role reaches existing installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssh_server_managers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('server_id')->constrained('servers')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['server_id', 'user_id']);
            $t->index(['user_id', 'organization_id']);
        });

        Schema::table('ssh_access_policies', function (Blueprint $t) {
            $t->string('manager_max_profile', 20)->default('standard'); // none | standard | sudo
            $t->boolean('manager_may_revoke')->default(true);
            $t->boolean('allow_emergency')->default(true);
        });

        Schema::table('ssh_access_grants', function (Blueprint $t) {
            $t->boolean('emergency')->default(false);
        });

        Schema::table('ssh_access_events', function (Blueprint $t) {
            $t->string('source', 10)->default('panel'); // panel | agent
            $t->string('agent_event_id', 64)->nullable();
            $t->unique(['server_id', 'agent_event_id']);
        });

        if (DB::table('roles')->count() > 0) {
            (new ReferenceDataSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::table('ssh_access_events', function (Blueprint $t) {
            $t->dropUnique(['server_id', 'agent_event_id']);
            $t->dropColumn(['source', 'agent_event_id']);
        });
        Schema::table('ssh_access_grants', fn (Blueprint $t) => $t->dropColumn('emergency'));
        Schema::table('ssh_access_policies', fn (Blueprint $t) => $t->dropColumn(['manager_max_profile', 'manager_may_revoke', 'allow_emergency']));
        Schema::dropIfExists('ssh_server_managers');
    }
};
