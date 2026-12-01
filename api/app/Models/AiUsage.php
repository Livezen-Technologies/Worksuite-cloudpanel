<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** DEVOPS phase 1b: one model call's tokens and cost (ai_usage). */
class AiUsage extends Model
{
    use Uuid, BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $table = 'ai_usage';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost_usd' => 'float', 'created_at' => 'datetime'];
    }
}
