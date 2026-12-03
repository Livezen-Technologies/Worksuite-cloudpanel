<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** One Attention Center rule: priority, threshold, cooldown and whether it opens cases (docs/attention-approvals/PLAN.md). */
class AttentionRule extends Model
{
    use BelongsToOrganization, Uuid;

    protected $table = 'attention_rules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'threshold' => 'float', 'critical_threshold' => 'float', 'duration_minutes' => 'integer', 'cooldown_minutes' => 'integer',
            'auto_resolve' => 'boolean', 'enabled' => 'boolean', 'last_run_at' => 'datetime',
        ];
    }
}
