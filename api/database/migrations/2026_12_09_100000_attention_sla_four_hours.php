<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2026-12-02: one 4-hour SLA for every priority. Re-date the open cases of
 * organisations that have not set their own SLA, so they match the new default.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->redate(240);
    }

    public function down(): void
    {
        // The earlier defaults were per priority.
        $this->redate(['critical' => 60, 'high' => 240, 'medium' => 1440, 'low' => 4320]);
    }

    private function redate(int|array $minutes): void
    {
        $custom = DB::table('organizations')->get(['id', 'settings'])
            ->filter(fn ($o) => ! empty(json_decode((string) $o->settings, true)['attention']['sla'] ?? null))
            ->pluck('id')->all();

        DB::table('attention_cases')->whereIn('status', ['open', 'acknowledged'])
            ->when($custom, fn ($q) => $q->whereNotIn('organization_id', $custom))
            ->orderBy('id')->each(function ($case) use ($minutes) {
                $add = is_int($minutes) ? $minutes : ($minutes[$case->priority] ?? 240);
                DB::table('attention_cases')->where('id', $case->id)
                    ->update(['due_at' => \Illuminate\Support\Carbon::parse($case->first_seen_at)->addMinutes($add)]);
            });
    }
};
