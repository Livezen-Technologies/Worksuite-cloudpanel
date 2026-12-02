<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** One thing that needs a person: the alerts (or request) behind it, who has it, by when, and its history. */
class AttentionCase extends Model
{
    use BelongsToOrganization, Uuid;

    public const OPEN = ['open', 'acknowledged'];

    protected $table = 'attention_cases';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'number' => 'integer', 'occurrences' => 'integer', 'suppressed' => 'boolean',
            'due_at' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
            'acknowledged_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    public function rule() { return $this->belongsTo(AttentionRule::class, 'attention_rule_id'); }
    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
    public function activities() { return $this->hasMany(AttentionCaseActivity::class); }

    public function isOverdue(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->due_at !== null && $this->due_at->isPast();
    }
}
