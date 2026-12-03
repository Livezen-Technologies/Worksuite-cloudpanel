<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only SSH access timeline. Rows are never changed or removed by the application (spec §11). */
class SshAccessEvent extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $table = 'ssh_access_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('SSH access events are append-only.'));
        static::deleting(fn () => throw new LogicException('SSH access events are append-only.'));
    }

    public function grant() { return $this->belongsTo(SshAccessGrant::class, 'ssh_access_grant_id'); }
}
