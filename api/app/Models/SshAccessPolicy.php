<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** SSH access policy: what may be granted on the servers it covers (docs/ssh-access/PLAN.md §2). */
class SshAccessPolicy extends Model
{
    use BelongsToOrganization, Uuid;

    protected $table = 'ssh_access_policies';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'access_levels' => 'array',
            'connection_methods' => 'array',
            'allowed_cidrs' => 'array',
            'max_duration_minutes' => 'integer',
            'max_extensions' => 'integer',
            'max_concurrent_sessions' => 'integer',
            'require_mfa' => 'boolean',
            'allow_sudo' => 'boolean',
            'enabled' => 'boolean',
            'is_default' => 'boolean',
            'manager_may_revoke' => 'boolean',
            'allow_emergency' => 'boolean',
        ];
    }
}
