<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only history of a case (also written to the hash-chained audit log). */
class AttentionCaseActivity extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $table = 'attention_case_activities';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Case activity is append-only.'));
        static::deleting(fn () => throw new LogicException('Case activity is append-only.'));
    }

    public function case() { return $this->belongsTo(AttentionCase::class, 'attention_case_id'); }
}
