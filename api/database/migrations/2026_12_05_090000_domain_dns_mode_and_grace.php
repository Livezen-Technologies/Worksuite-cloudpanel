<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CF-PROXY / DNS-GRACE. How the last DNS check found the domain (direct: the records name our
 * addresses; proxied: they resolve to Cloudflare, the customer's orange cloud), the outcome of the
 * last request sent through that proxy, and the grace a live domain gets when its check starts to
 * fail: when the first failure of the current run was seen and how many checks in a row failed.
 * All nullable or defaulted, so existing rows keep behaving exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $t) {
            $t->string('dns_mode', 16)->nullable();            // direct | proxied
            $t->json('proxy_check')->nullable();               // {status, http_status, message, checked_at}
            $t->timestamp('dns_failing_since')->nullable();
            $t->unsignedInteger('dns_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('domains', fn (Blueprint $t) => $t->dropColumn(['dns_mode', 'proxy_check', 'dns_failing_since', 'dns_failures']));
    }
};
