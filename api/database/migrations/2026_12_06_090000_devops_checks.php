<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEVOPS phase 1a (docs/devops-agent/PLAN.md): deterministic checks feed the existing alerts as incidents.
 *
 * - alerts gain where they came from (`source` rule|devops), which check and target opened them (`check_key`,
 *   `fingerprint`), the evidence the check saw, and how often it has seen it since.
 * - devops_check_results keeps the latest result per check and target, so the checks page shows what is healthy
 *   too, and "last seen good" survives a resolved incident.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $t) {
            $t->string('source', 16)->default('rule');
            $t->string('check_key', 64)->nullable();
            $t->string('fingerprint', 191)->nullable()->index();
            $t->json('evidence')->nullable();
            $t->unsignedInteger('occurrences')->default(0);
            $t->timestamp('last_seen_at')->nullable();
        });

        Schema::create('devops_check_results', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('check_key', 64);
            $t->string('target_type', 32);
            $t->string('target_id', 64);
            $t->string('target_name')->nullable();
            $t->string('status', 16); // ok|warn|fail|unknown
            $t->string('summary', 500);
            $t->text('advice')->nullable();
            $t->json('evidence')->nullable();
            $t->foreignUuid('alert_id')->nullable();
            $t->timestamp('checked_at');
            $t->timestamp('last_ok_at')->nullable();
            $t->timestamps();
            $t->unique(['check_key', 'target_type', 'target_id']);
            $t->index(['status', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devops_check_results');
        Schema::table('alerts', function (Blueprint $t) {
            $t->dropIndex(['fingerprint']);
            $t->dropColumn(['source', 'check_key', 'fingerprint', 'evidence', 'occurrences', 'last_seen_at']);
        });
    }
};
