<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * WorkSuite Finance cut-over (centralization C9, docs/finance-cutover.md). Additive only; nothing reads these tables
 * while FINANCE_BILLING=off.
 *
 *   finance_state          key/value rows: the billing freeze, the event pull cursor, the shadow halt.
 *   finance_account_links  one row per organisation: the Finance billing profile its `cloudpanel` product link points
 *                          at (the customer links it in Finance), the link's verification, when it was last checked.
 *   finance_events         every Finance event received (signed push or pull), unique per event id, with what was done
 *                          with it (applied, shadowed, ignored, failed, dead) — the dead-letter view reads it.
 *   finance_usage_sends    one row per usage_records row × mode (shadow | live): the event id it was posted under
 *                          (stable forever), Finance's answer, retries.
 *   subscriptions          + the Finance subscription and the open Finance order a plan change waits on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_state', function (Blueprint $t) {
            $t->string('key', 60)->primary();
            $t->json('value')->nullable();
            $t->timestamps();
        });

        Schema::create('finance_account_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->unique();
            $t->string('profile_id', 40)->nullable()->index();
            $t->string('verification', 20)->default('none');   // none | unverified | verified | ambiguous
            $t->string('profile_status', 20)->nullable();
            $t->string('currency', 3)->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->string('last_error', 300)->nullable();
            $t->timestamps();
        });

        Schema::create('finance_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_id', 64)->unique();
            $t->string('type', 60)->index();
            $t->string('source', 10);                            // push | pull
            $t->boolean('livemode')->default(false);
            $t->uuid('organization_id')->nullable()->index();
            $t->json('payload');
            $t->string('status', 20)->default('received')->index(); // received | applied | shadowed | ignored | failed | dead
            $t->unsignedInteger('attempts')->default(0);
            $t->string('result', 300)->nullable();
            $t->string('last_error', 500)->nullable();
            $t->timestamp('received_at');
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('finance_usage_sends', function (Blueprint $t) {
            $t->id();
            $t->uuid('usage_record_id');
            $t->string('mode', 10);                              // shadow | live
            $t->string('event_id', 128)->unique();
            $t->uuid('organization_id')->index();
            $t->string('metric', 80);
            $t->string('quantity', 30);
            $t->timestamp('occurred_at');
            $t->string('dimension', 100)->nullable();
            $t->string('status', 20)->default('pending')->index(); // pending | sent | replayed | waiting | rejected | late | conflict
            $t->unsignedInteger('attempts')->default(0);
            $t->string('finance_record_id', 40)->nullable();
            $t->string('last_error', 300)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('next_attempt_at')->nullable()->index();
            $t->timestamps();
            $t->unique(['usage_record_id', 'mode']);
        });

        Schema::table('subscriptions', function (Blueprint $t) {
            $t->string('finance_subscription_id', 40)->nullable()->index();
            $t->string('finance_order_id', 40)->nullable();
            $t->string('finance_order_plan', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->dropIndex(['finance_subscription_id']);
            $t->dropColumn(['finance_subscription_id', 'finance_order_id', 'finance_order_plan']);
        });
        Schema::dropIfExists('finance_usage_sends');
        Schema::dropIfExists('finance_events');
        Schema::dropIfExists('finance_account_links');
        Schema::dropIfExists('finance_state');
    }
};
