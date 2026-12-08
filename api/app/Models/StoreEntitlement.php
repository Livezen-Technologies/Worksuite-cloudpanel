<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** A Store plan entitlement set by Cloud Admin (commerce rule). Entitlement only, never money. */
class StoreEntitlement extends Model
{
    use Uuid;

    protected $table = 'store_entitlements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_start' => 'datetime', 'period_end' => 'datetime', 'quantity' => 'integer'];
    }
}
