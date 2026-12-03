<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Invite wizard → OneAuth directory look-up (docs/iam/PLAN.md D17, D25):
 *   - organizations.oneauth_org_id: the organization's OneAuth (WorkSuite Cloud) organization id, the `tenant_id` the
 *     look-up sends (D25). Digits only (wscloud_accounts.id); at most one panel organization per OneAuth one.
 *   - access_tokens.oneauth_access_token: the person's own OneAuth access token from a "WorkSuite account" sign-in,
 *     encrypted, kept only on the panel session that sign-in made and only when the sign-in may call the look-up
 *     (a confidential client with wsc_orgs). It dies with the session (sign-out, expiry, "sign out everywhere").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('oneauth_org_id', 20)->nullable()->unique();
        });
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->text('oneauth_access_token')->nullable();
            $t->timestamp('oneauth_token_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->dropColumn(['oneauth_access_token', 'oneauth_token_expires_at']);
        });
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropUnique(['oneauth_org_id']);
            $t->dropColumn('oneauth_org_id');
        });
    }
};
