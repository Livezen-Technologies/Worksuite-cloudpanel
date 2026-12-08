<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Commerce rule (2026-12-08): the plan entitlement Cloud Admin's Store sets through POST /api/v1/service/plans.
 * Entitlement only, never money (prices, invoices and payments live in WorkSuite Finance). Additive.
 *
 *   store_entitlements        one row per Store service (ref "wscloud:<service uid>"): plan, cycle, status, period,
 *                             the Cloud Admin account it belongs to and the panel organisation it was applied to.
 *   store_entitlement_events  one row per (ref, action, period_end): the idempotency key of the hook.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_entitlements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('ref', 120)->unique();
            $t->string('account_ref', 40)->index();
            $t->foreignUuid('organization_id')->nullable()->index();
            $t->string('email')->nullable();
            $t->string('account_name')->nullable();
            $t->string('plan', 40);
            $t->string('cycle', 10)->default('monthly');
            $t->string('status', 20);
            $t->unsignedInteger('quantity')->default(1);
            $t->timestamp('period_start')->nullable();
            $t->timestamp('period_end')->nullable();
            $t->string('last_action', 20);
            $t->timestamps();
        });
        Schema::create('store_entitlement_events', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 120);
            $t->string('action', 20);
            $t->string('period_end', 40);
            $t->json('response');
            $t->timestamps();
            $t->unique(['ref', 'action', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_entitlement_events');
        Schema::dropIfExists('store_entitlements');
    }
};
