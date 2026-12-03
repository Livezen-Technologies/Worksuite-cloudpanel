<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // OneAuth sign-in: the identity provider's subject a panel account was linked to. One subject links to one
        // account; later sign-ins follow the subject, not the e-mail address.
        Schema::table('sso_identities', function (Blueprint $t) {
            $t->string('subject', 191)->nullable()->after('email');
            $t->unique(['provider', 'subject']);
        });
    }

    public function down(): void
    {
        Schema::table('sso_identities', function (Blueprint $t) {
            $t->dropUnique(['provider', 'subject']);
            $t->dropColumn('subject');
        });
    }
};
