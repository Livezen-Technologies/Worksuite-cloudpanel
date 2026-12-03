<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** Which actions need a second person: mode role|always|never, and the roles exempt from it. */
class ApprovalType extends Model
{
    use BelongsToOrganization, Uuid;

    protected $table = 'approval_types';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['exempt_roles' => 'array', 'enabled' => 'boolean', 'ttl_hours' => 'integer'];
    }
}
