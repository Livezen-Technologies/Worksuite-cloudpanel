<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only history of an approval request: requested, approved, rejected, cancelled, expired, comment. */
class ApprovalAction extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $table = 'approval_actions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Approval history is append-only.'));
        static::deleting(fn () => throw new LogicException('Approval history is append-only.'));
    }
}
