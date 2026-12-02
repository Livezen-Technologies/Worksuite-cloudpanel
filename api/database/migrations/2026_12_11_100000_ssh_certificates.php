<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SSH Access Management phase 2, slice 1 (docs/ssh-access/PLAN.md §10): the OpenSSH user CA (one per install, its
 * private key encrypted with SSH_CA_KEK), the certificates it issues (one serial each, the KRL is built from the
 * revoked ones), the per-grant Unix account and enforcement state, and each server's "SSH access enforceable" state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssh_certificate_authorities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('status', 10);                 // current | next | retired
            $t->text('public_key');                   // "ssh-ed25519 AAAA… comment"
            $t->text('private_key_encrypted');        // encrypted with SSH_CA_KEK, never APP_KEY
            $t->string('fingerprint', 80);
            $t->unsignedBigInteger('next_serial')->default(1);
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('ssh_certificates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('ssh_access_grant_id')->constrained('ssh_access_grants')->cascadeOnDelete();
            $t->foreignUuid('ca_id')->constrained('ssh_certificate_authorities');
            $t->unsignedBigInteger('serial');
            $t->string('key_id', 200);
            $t->string('principal', 32);
            $t->uuid('user_ssh_key_id')->nullable();
            $t->string('key_fingerprint', 80);
            $t->timestamp('valid_after');
            $t->timestamp('valid_before');
            $t->text('certificate');                  // public: a certificate is not a secret, but it is never logged
            $t->uuid('issued_by')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 120)->nullable();
            $t->timestamps();
            $t->unique(['ca_id', 'serial']);
            $t->index(['ssh_access_grant_id', 'revoked_at']);
        });

        Schema::table('ssh_access_grants', function (Blueprint $t) {
            $t->string('unix_account', 32)->nullable();
            // not_enforced | pending | enforced | failed | kill_pending | revoked | unconfirmed
            $t->string('enforcement', 20)->default('not_enforced');
            $t->timestamp('enforcement_at')->nullable();
            $t->text('enforcement_message')->nullable();
            $t->index(['enforcement', 'enforcement_at']);
        });

        Schema::table('servers', function (Blueprint $t) {
            // null (never configured) | pending | ready | failed
            $t->string('ssh_enforcement', 20)->nullable();
            $t->timestamp('ssh_enforcement_at')->nullable();
            $t->text('ssh_enforcement_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $t) {
            $t->dropColumn(['ssh_enforcement', 'ssh_enforcement_at', 'ssh_enforcement_message']);
        });
        Schema::table('ssh_access_grants', function (Blueprint $t) {
            $t->dropIndex(['enforcement', 'enforcement_at']);
            $t->dropColumn(['unix_account', 'enforcement', 'enforcement_at', 'enforcement_message']);
        });
        Schema::dropIfExists('ssh_certificates');
        Schema::dropIfExists('ssh_certificate_authorities');
    }
};
