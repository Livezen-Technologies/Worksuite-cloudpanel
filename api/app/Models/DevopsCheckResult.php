<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** DEVOPS phase 1a: the latest result of one check on one target (devops_check_results). */
class DevopsCheckResult extends Model
{
    use Uuid, BelongsToOrganization;

    protected $table = 'devops_check_results';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'checked_at' => 'datetime',
            'last_ok_at' => 'datetime',
        ];
    }
}
