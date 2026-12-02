<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * IAM phase 2, part 2 (docs/iam/PLAN.md §10):
 *   - invitations get an explicit expiry (D9: 7 days; any other change to the membership no longer extends the link),
 *     who sent them, when, and whether the e-mail went out;
 *   - every change to a custom role is kept as a revision (label, scope, description and its grants).
 * Invitations already sent keep the expiry they had (updated_at + 14 days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $t) {
            $t->timestamp('invite_expires_at')->nullable();
            $t->timestamp('invite_sent_at')->nullable();
            $t->string('invite_delivery', 10)->nullable(); // sent | failed
            $t->uuid('invited_by')->nullable();
        });
        foreach (DB::table('memberships')->whereNotNull('invite_token_hash')->get(['id', 'updated_at', 'created_at']) as $m) {
            $from = $m->updated_at ?? $m->created_at ?? now();
            DB::table('memberships')->where('id', $m->id)->update([
                'invite_expires_at' => \Illuminate\Support\Carbon::parse($from)->addDays(14), 'invite_sent_at' => $from, 'invite_delivery' => 'sent',
            ]);
        }

        Schema::create('role_revisions', function (Blueprint $t) {
            $t->id();
            $t->uuid('role_id')->nullable()->index();
            $t->string('role_name', 80)->index();
            $t->unsignedInteger('revision');
            $t->string('action', 20); // create | update | archive | restore | import | delete
            $t->string('label', 120);
            $t->string('scope', 20);
            $t->text('description')->nullable();
            $t->json('grants');       // name => {constraint, requires_approval}
            $t->uuid('actor_id')->nullable();
            $t->string('actor', 190);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['role_name', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_revisions');
        Schema::table('memberships', function (Blueprint $t) {
            $t->dropColumn(['invite_expires_at', 'invite_sent_at', 'invite_delivery', 'invited_by']);
        });
    }
};
