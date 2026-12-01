<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** Sign in with WorkSuite: one OneAuth identity (issuer + subject) linked by the person to their panel account. */
class OneAuthIdentityLink extends Model
{
    use Uuid;

    protected $table = 'oneauth_identity_links';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['linked_at' => 'datetime', 'last_login_at' => 'datetime'];
    }

    public function user() { return $this->belongsTo(User::class); }
}
