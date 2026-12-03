<?php

namespace App\Models;

use App\Models\Concerns\Uuid;
use App\Support\Rbac;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, Uuid;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'password' => 'hashed',
            'email_preferences' => 'array',
            'mfa_secret' => 'encrypted',
            'mfa_enabled' => 'boolean',
            'mfa_recovery_codes' => 'array',
            'managed_by_wsc' => 'boolean',
            'wsc_disabled_at' => 'datetime',
        ];
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class)->withoutGlobalScope('organization');
    }

    public function currentOrganization()
    {
        return $this->belongsTo(Organization::class, 'current_organization_id');
    }

    /**
     * The active, accepted membership in an organisation (the current one by default), or null. Finding 8 (D21): an
     * invitation that has not been accepted yet (it still carries a link hash) is not a membership, so it gives no
     * access, no role and no permissions until the person accepts it.
     */
    public function membership(?string $organizationId = null): ?Membership
    {
        $organizationId ??= $this->current_organization_id;

        return Membership::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->where('user_id', $this->id)
            ->where('status', 'active')
            ->accepted()
            ->first();
    }

    public function roleName(): ?string
    {
        return $this->membership()?->role;
    }

    /**
     * Effective permission grant in the current org (role, then this person's Allow / Deny overrides), or null.
     * Without an active, accepted membership there is nothing: an Allow override alone never grants (finding 8).
     */
    public function grant(string $permission): ?array
    {
        $role = $this->membership()?->role;

        return $role === null ? null : app(Rbac::class)->effectiveGrant($this->current_organization_id, $this->id, $role, $permission);
    }

    /** Every permission this person effectively holds in the current org: name => grant (none without a membership). */
    public function effectivePermissions(): array
    {
        $role = $this->membership()?->role;

        return $role === null ? [] : app(Rbac::class)->effective($this->current_organization_id, $this->id, $role);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->grant($permission) !== null;
    }

    /** MFA-POL: a second factor is set up when the person has an authenticator app or at least one passkey. */
    public function hasSecondFactor(): bool
    {
        return (bool) $this->mfa_enabled || \App\Models\Passkey::where('user_id', $this->id)->exists();
    }
}
