<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** C9: one usage_records row posted to Finance in one mode (shadow | live), under an event id kept forever. */
class FinanceUsageSend extends Model
{
    protected $table = 'finance_usage_sends';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'sent_at' => 'datetime', 'next_attempt_at' => 'datetime'];
    }
}
