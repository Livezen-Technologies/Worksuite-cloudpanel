<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** C9: a WorkSuite Finance event as received (push or pull), unique per event id, and what was done with it. */
class FinanceEvent extends Model
{
    protected $table = 'finance_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'livemode' => 'boolean', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }
}
