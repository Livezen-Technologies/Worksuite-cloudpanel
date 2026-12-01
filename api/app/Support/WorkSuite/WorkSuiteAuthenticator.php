<?php

namespace App\Support\WorkSuite;

use App\Exceptions\ApiException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * The `worksuite` auth guard (registered with Auth::viaRequest). Accepts a OneAuth access token
 * (`Authorization: Bearer <jwt>`) or an API Manager assertion (`Authorization: WS-API-Gateway <jwt>`),
 * maps it to a local user and organisation, and attaches a WorkSuiteAccessToken so the tenant
 * middleware and the Authorizer apply CloudPanel's own RBAC unchanged. Returns null for anything
 * else (Sanctum tokens), so the next guard can try.
 *
 * Mapping: organizations.oneauth_tenant_id = tenant_id (or the gateway's `org`);
 * users.oneauth_subject = sub (a OneAuth user id, or "cred:<id>" for gateway credentials).
 */
class WorkSuiteAuthenticator
{
    public function __construct(
        private OneAuthTokenVerifier $oneAuth,
        private GatewayAssertionVerifier $gateway,
    ) {}

    public function __invoke(Request $request): ?User
    {
        $auth = (string) $request->header('Authorization', '');
        if (preg_match('/^WS-API-Gateway\s+(\S+)$/', $auth, $m)) {
            $trusted = config('worksuite.gateway.trusted_networks', []);
            if ($trusted !== [] && ! IpUtils::checkIp((string) $request->ip(), $trusted)) {
                throw new ApiException('unauthenticated', 'Gateway assertions are accepted only from the gateway network.', 401);
            }
            $principal = $this->gateway->verify($m[1], $request->getMethod(), $request->getPathInfo());
        } elseif (preg_match('/^Bearer\s+([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$/', $auth, $m) && config('worksuite.oneauth.enabled')) {
            $principal = $this->oneAuth->verify($m[1]);
        } else {
            return null;
        }

        $org = Organization::where('oneauth_tenant_id', $principal->tenant)->first();
        if (! $org) {
            throw ApiException::forbidden('This WorkSuite organisation is not connected to CloudPanel. Ask an administrator to link it.');
        }
        $user = $this->user($principal, $org);
        if (! $user->membership($org->id)) {
            throw ApiException::forbidden('You have no access to CloudPanel in this organisation.');
        }

        $abilities = WorkSuiteAccessToken::abilitiesFromScopes($principal->scopes);
        if ($abilities === [] && $principal->source === 'oneauth' && ! $principal->isClient
            && in_array($principal->clientId, config('worksuite.oneauth.first_party_clients'), true)) {
            // CloudPanel's own web client: the user's role decides, as with a session token.
            $abilities = ['*'];
        }
        $user->current_organization_id = $org->id;

        return $user->withAccessToken(new WorkSuiteAccessToken(
            id: $principal->source.':'.($principal->sessionId ?? $principal->subject),
            organization_id: $org->id,
            abilities: $abilities,
            source: $principal->source,
            mfa: $principal->mfa,
        ));
    }

    private function user(Principal $principal, Organization $org): User
    {
        $user = User::where('oneauth_subject', $principal->subject)->first();
        if ($user) {
            return $user;
        }
        // Gateway callers and client-credentials tokens must be linked explicitly (php artisan worksuite:link-user).
        if ($principal->source !== 'oneauth' || $principal->isClient) {
            throw ApiException::forbidden('This caller is not linked to a CloudPanel user.');
        }
        $cfg = config('worksuite.oneauth');
        $profile = ($cfg['link_by_email'] || $cfg['provision']) ? $this->userinfo($principal) : [];
        $email = is_string($profile['email'] ?? null) ? strtolower($profile['email']) : null;
        $verified = ($profile['email_verified'] ?? false) === true;

        if ($cfg['link_by_email'] && $email && $verified) {
            $existing = User::where('email', $email)->whereNull('oneauth_subject')->first();
            if ($existing && $existing->membership($org->id)) {
                $existing->forceFill(['oneauth_subject' => $principal->subject])->save();
                app(AuditLogger::class)->log('auth.oneauth_linked', 'users', $existing->id, ['tenant' => $principal->tenant], $org->id, $existing->id, $existing->email);

                return $existing;
            }
        }
        if ($cfg['provision'] && $email && $verified && ! User::where('email', $email)->exists()) {
            return DB::transaction(function () use ($principal, $org, $profile, $email, $cfg) {
                $user = User::create([
                    'name' => is_string($profile['name'] ?? null) ? $profile['name'] : $email,
                    'email' => $email,
                    // No usable local password: this account signs in through OneAuth only.
                    'password' => Str::random(64),
                    'current_organization_id' => $org->id,
                ]);
                $user->forceFill(['oneauth_subject' => $principal->subject, 'email_verified_at' => now()])->save();
                Membership::create(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => $cfg['provision_role']]);
                app(AuditLogger::class)->log('auth.oneauth_provisioned', 'users', $user->id, ['tenant' => $principal->tenant, 'role' => $cfg['provision_role']], $org->id, $user->id, $user->email);

                return $user;
            });
        }

        throw ApiException::forbidden('Your WorkSuite account is not linked to a CloudPanel user in this organisation.');
    }

    /** OneAuth userinfo (access tokens carry no profile claims). Only called for not-yet-linked subjects. */
    private function userinfo(Principal $principal): array
    {
        try {
            $res = Http::timeout(5)->acceptJson()->withToken((string) $principal->token)->get($principal->issuer.'/oauth/userinfo');

            return $res->successful() && is_array($res->json()) ? $res->json() : [];
        } catch (Throwable) {
            return [];
        }
    }
}
