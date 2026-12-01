<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in with WorkSuite (docs/oneauth.md), after WorkSuite core's wscloud_* tables:
 *
 *   oneauth_identity_links   one OneAuth identity (issuer + subject) per panel user, made by the person; unique both ways
 *   oneauth_flows            a started authorization: only the state's hash is kept (nonce and PKCE verifier are derived
 *                            from the state with the app key), bound to the browser, 10 minutes, single use
 *   oneauth_pending_links    a verified OneAuth identity waiting for the person's password or passkey to link it
 *   organizations.oneauth_org_id   which OneAuth organisation (`org_id`) a panel organisation is
 *   access_tokens.oneauth_*  a session opened through OneAuth, with its sid and subject, for back-channel logout
 *
 * Secrets are hashed (state, browser binding, pending token): the tables hold nothing that could be presented.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oneauth_identity_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $t->string('issuer', 190);
            $t->string('subject', 190);
            $t->string('email_at_link', 190)->nullable();
            $t->string('linked_via', 20); // own | first_sign_in
            $t->timestamp('linked_at');
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
            $t->unique(['issuer', 'subject']);
            $t->index('subject');
        });
        Schema::create('oneauth_flows', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->char('state_hash', 64)->unique();
            $t->char('browser_hash', 64);
            $t->string('issuer', 190);
            $t->string('mode', 10); // signin | link
            $t->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $t->string('return_to', 200)->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
        Schema::create('oneauth_pending_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->char('token_hash', 64)->unique();
            $t->char('browser_hash', 64);
            $t->string('issuer', 190);
            $t->string('subject', 190);
            $t->string('email', 190);
            $t->string('org_id', 64)->nullable();
            $t->string('sid', 255)->nullable();
            $t->boolean('idp_mfa')->default(false);
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamp('expires_at')->index();
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('oneauth_org_id', 64)->nullable()->unique();
        });
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->boolean('oneauth_session')->default(false);
            $t->string('oneauth_sid', 255)->nullable()->index();
            $t->string('oneauth_subject', 190)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->dropIndex(['oneauth_sid']);
            $t->dropIndex(['oneauth_subject']);
            $t->dropColumn(['oneauth_session', 'oneauth_sid', 'oneauth_subject']);
        });
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropUnique(['oneauth_org_id']);
            $t->dropColumn('oneauth_org_id');
        });
        Schema::dropIfExists('oneauth_pending_links');
        Schema::dropIfExists('oneauth_flows');
        Schema::dropIfExists('oneauth_identity_links');
    }
};
