<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEVOPS phase 1b: every model call is recorded with its tokens and cost (owner decision D8: a monthly AI budget
 * for DevOps, notice at 80%, stop at 100%). Before this the only limit was turns per day and nothing knew the cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('user_id')->nullable();
            $t->string('feature', 40); // assistant|devops.analyze|devops.mcp
            $t->string('model', 80);
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->unsignedInteger('cache_read_tokens')->default(0);
            $t->decimal('cost_usd', 10, 6)->default(0);
            $t->string('subject_type', 40)->nullable();
            $t->string('subject_id', 64)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['feature', 'created_at']);
            $t->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};
