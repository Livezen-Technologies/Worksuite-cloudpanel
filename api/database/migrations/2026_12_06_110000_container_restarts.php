<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEVOPS phase 1c: what agent 1.3.0 reports about why a container stops — Docker's restart count, the last exit
 * code, whether the kernel killed it at its memory limit, and when it last stopped. Null until a 1.3.0 agent reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('containers', function (Blueprint $t) {
            $t->unsignedInteger('restart_count')->nullable();
            $t->integer('exit_code')->nullable();
            $t->boolean('oom_killed')->nullable();
            $t->timestamp('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('containers', fn (Blueprint $t) => $t->dropColumn(['restart_count', 'exit_code', 'oom_killed', 'finished_at']));
    }
};
