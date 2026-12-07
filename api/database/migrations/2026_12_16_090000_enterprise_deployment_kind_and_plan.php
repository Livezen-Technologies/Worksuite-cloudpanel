<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 1.75.0 WorkSuite CMS hosting (owner 2026-12-07): an enterprise deployment has a kind — `server` (WorkSuite Server,
 * every existing row) or `cms` (a WorkSuite CMS website on the lighter template, config enterprise.kinds.cms) — and a
 * CMS site carries its hosting plan {code, label, ecommerce, pages, products, storage_gb}. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enterprise_deployments', function (Blueprint $t) {
            $t->string('kind', 20)->default('server')->after('slug');
            $t->json('plan')->nullable()->after('kind');
            $t->index('kind');
        });
    }

    public function down(): void
    {
        Schema::table('enterprise_deployments', function (Blueprint $t) {
            $t->dropIndex(['kind']);
            $t->dropColumn(['kind', 'plan']);
        });
    }
};
