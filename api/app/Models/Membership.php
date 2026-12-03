<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class Membership extends Model
{
    use Uuid, BelongsToOrganization;

    protected $table = 'memberships';

    protected $guarded = ['id'];

    protected $hidden = ['invite_token_hash'];

    protected function casts(): array
    {
        return [
            'invite_expires_at' => 'datetime',
            'invite_sent_at' => 'datetime',
        ];
    }

    public function user() { return $this->belongsTo(User::class); }

    /** Finding 8 (D21): an invitation not yet accepted (it still carries a link hash) is not membership: no access, no vote. */
    public function scopeAccepted($query)
    {
        return $query->whereNull($query->qualifyColumn('invite_token_hash'));
    }

    public function isAccepted(): bool
    {
        return ! $this->invite_token_hash;
    }
}
