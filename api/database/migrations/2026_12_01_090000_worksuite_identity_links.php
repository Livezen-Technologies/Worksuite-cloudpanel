<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WorkSuite OneAuth / API Manager identity links: which OneAuth tenant an organisation is, and which
 * OneAuth subject (usr_…, or "cred:<id>" for API Manager credentials) a user is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('oneauth_tenant_id', 190)->nullable()->unique();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('oneauth_subject', 190)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropUnique(['oneauth_subject']);
            $t->dropColumn('oneauth_subject');
        });
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropUnique(['oneauth_tenant_id']);
            $t->dropColumn('oneauth_tenant_id');
        });
    }
};
