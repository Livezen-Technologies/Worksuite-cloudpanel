<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/** The panel's OpenSSH user CA (one per install, docs/ssh-access/PLAN.md §5). The private key is encrypted with SSH_CA_KEK. */
class SshCertificateAuthority extends Model
{
    use Uuid;

    protected $table = 'ssh_certificate_authorities';

    protected $guarded = ['id'];

    protected $hidden = ['private_key_encrypted'];

    protected function casts(): array
    {
        return ['next_serial' => 'integer', 'retired_at' => 'datetime'];
    }
}
