<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // API Management STEP 2 (api_maanger docs/WIRING.md §1): which API console organisation acts as which panel
        // organisation, and through which service user, for `sub_type: credential` gateway callers. One row for
        // Livezen's own console organisation; written with `php artisan apim:gateway-link`.
        Schema::create('gateway_organizations', function (Blueprint $t) {
            $t->string('console_organization_id', 64)->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('service_user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamps();
        });
        // The API console credential (`cred:<id>` in the assertion) a partner client is reached through.
        Schema::table('partner_clients', function (Blueprint $t) {
            $t->string('gateway_credential_id', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('partner_clients', function (Blueprint $t) {
            $t->dropUnique(['gateway_credential_id']);
            $t->dropColumn('gateway_credential_id');
        });
        Schema::dropIfExists('gateway_organizations');
    }
};
