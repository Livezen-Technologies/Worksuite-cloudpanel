<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/**
 * C9: which WorkSuite Finance billing profile an organisation's `cloudpanel` product link points at. Not tenant-scoped:
 * only the cut-over services and staff read it.
 */
class FinanceAccountLink extends Model
{
    use Uuid;

    protected $table = 'finance_account_links';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }

    public function organization() { return $this->belongsTo(Organization::class); }
}
