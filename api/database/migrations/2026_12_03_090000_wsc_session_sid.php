<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * SSO Phase B: back-channel logout from OneAuth. A session token made by a WorkSuite Cloud sign-in is
 * marked (`wsc_session`) and keeps the id_token's `sid`, so a logout token can end exactly the sessions
 * that OneAuth session made (by sid), or every OneAuth-made session of the user (by sub). Tokens made
 * with a password are never marked and never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->boolean('wsc_session')->default(false);
            $t->string('wsc_sid', 255)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('access_tokens', function (Blueprint $t) {
            $t->dropIndex(['wsc_sid']);
            $t->dropColumn(['wsc_session', 'wsc_sid']);
        });
    }
};
