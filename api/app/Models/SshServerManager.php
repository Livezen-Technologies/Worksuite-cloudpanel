<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\Uuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A Server Manager's assignment to one server (docs/ssh-access/PLAN.md §11). It is what the `assigned` constraint
 * means for ssh.* permissions: a role that holds ssh.approve as `assigned` may approve only on these servers, within
 * the limits the server's policy sets (manager_max_profile, manager_may_revoke). An assignment grants no Linux
 * privilege: the manager's own shell access is a grant like anyone else's.
 */
class SshServerManager extends Model
{
    use BelongsToOrganization, Uuid;

    protected $table = 'ssh_server_managers';

    protected $guarded = ['id'];

    public function server() { return $this->belongsTo(Server::class); }
    public function user() { return $this->belongsTo(User::class); }
    public function assigner() { return $this->belongsTo(User::class, 'assigned_by'); }
}
