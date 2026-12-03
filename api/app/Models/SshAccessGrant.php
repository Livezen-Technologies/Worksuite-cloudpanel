<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/**
 * One temporary SSH access: a request while pending, a grant once approved. The lifecycle lives in
 * App\Services\SshAccessService; phase 1 issues no credential and changes nothing on the server.
 */
class SshAccessGrant extends Model
{
    use BelongsToOrganization, Uuid;

    public const OPEN = ['pending', 'approved', 'active'];

    public const FINAL = ['expired', 'revoked', 'rejected'];

    protected $table = 'ssh_access_grants';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'connection_methods' => 'array',
            'policy_snapshot' => 'array',
            'duration_minutes' => 'integer',
            'extensions' => 'integer',
            'open_ended' => 'boolean',
            'emergency' => 'boolean',
            'starts_at' => 'datetime',
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'original_expires_at' => 'datetime',
            'decided_at' => 'datetime',
            'revoked_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function server() { return $this->belongsTo(Server::class); }
    public function user() { return $this->belongsTo(User::class); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }
    public function revoker() { return $this->belongsTo(User::class, 'revoked_by'); }
    public function key() { return $this->belongsTo(UserSshKey::class, 'user_ssh_key_id'); }

    /**
     * The status as of now: an active or approved access whose window has closed is expired even before the
     * expiry job has run, so the job's schedule never adds access time.
     */
    public function effectiveStatus(): string
    {
        if (in_array($this->status, ['approved', 'active'], true) && $this->expires_at && $this->expires_at->lte(now())) {
            return 'expired';
        }
        if ($this->status === 'approved' && (! $this->starts_at || $this->starts_at->lte(now()))) {
            return 'active';
        }

        return $this->status;
    }
}
