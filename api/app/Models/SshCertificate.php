<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** One OpenSSH user certificate issued for an SSH access grant (docs/ssh-access/PLAN.md §10). */
class SshCertificate extends Model
{
    use BelongsToOrganization, Uuid;

    protected $table = 'ssh_certificates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['serial' => 'integer', 'valid_after' => 'datetime', 'valid_before' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function authority() { return $this->belongsTo(SshCertificateAuthority::class, 'ca_id'); }
}
