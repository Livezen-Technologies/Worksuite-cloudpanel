<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IAM phase 2 (docs/iam/PLAN.md §9): per-person Allow / Deny overrides of one permission in one organisation.
 * "Inherit" is the absence of a row. An override may expire; an expired row is ignored on read and kept as history
 * until it is replaced. Evaluation order lives in App\Support\Rbac::evaluate().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_permission_overrides', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('permission', 100);
            $t->string('effect', 10);                 // allow | deny
            $t->string('constraint', 20)->nullable(); // allow only: all | own_org | assigned | read
            $t->boolean('requires_approval')->default(false);
            $t->string('reason', 300);
            $t->timestamp('expires_at')->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['organization_id', 'user_id', 'permission']);
            $t->index(['organization_id', 'permission', 'effect']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_permission_overrides');
    }
};
