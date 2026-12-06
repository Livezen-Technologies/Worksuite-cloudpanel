<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\Membership;
use App\Models\User;
use App\Services\ProjectAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Staff SSO: "Sign in with WorkSuite Cloud" for panel staff (super_admin, infra_admin, devops).
 * OneAuth's staff audience vouches for a WorkSuite Cloud admin and, since part 2, for their panel role
 * (`wsc_app_role`, granted per app in Cloud Admin). The panel finds the user by `wsc_sub`, else links an
 * existing user by email, else creates one, and gives them that role in the staff organisation.
 * Cloud Admin also pushes signed provisioning events (upsert / disable) to POST /api/v1/auth/wsc/provision.
 * Authorisation code + PKCE, state and nonce are single-use, and every token is checked against the
 * issuer's JWKS (signature, iss, aud, exp; nonce for sign-in, a single-use jti for provisioning).
 * Configured from env only (services.wsc_oidc); while unset the option is not offered.
 *
 * SSO Phase B (docs/sso-phase-b.md): the issuer is the move switch and every endpoint comes from its discovery
 * document. A flow remembers the issuer it started under and its id_token must carry that `iss`. Provisioning
 * events and back-channel logout tokens are accepted under either WorkSuite issuer (accepted_issuers).
 * `policy` (WSC_SSO_POLICY) and `local_2fa` (APP_LOCAL_2FA) default to the behaviour before Phase B.
 */
class WscStaffSso
{
    public const KEY = 'wsc';

    public const LABEL = 'WorkSuite Cloud';

    /** The two WorkSuite issuers: the account issuer (today, and the one provisioning events are signed with) and the auth issuer. */
    public const ISSUER_ACCOUNT = 'https://account.worksuitecloud.com/oauth';

    public const ISSUER_AUTH = 'https://auth.worksuitecloud.com';

    public const POLICIES = ['local', 'oneauth_optional', 'oneauth_preferred', 'oneauth_required'];

    public const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /** amr values that mean the WorkSuite Cloud sign-in had a second factor. */
    public const MFA_AMR = ['otp', 'mfa', 'hwk', 'swk'];

    public const PASSWORD_OFF = 'Sign in with WorkSuite Cloud. Password sign-in is turned off for this account.';

    /** The verified id_token claims of the sign-in this request finished (read once with takeSignIn()). */
    private ?array $signedIn = null;

    /** OneAuth is set up (issuer, client id and secret): provisioning and back-channel logout work. */
    public function ready(): bool
    {
        $c = config('services.wsc_oidc', []);

        return ! empty($c['issuer']) && ! empty($c['client_id']) && ! empty($c['client_secret']);
    }

    /** The "Sign in with WorkSuite Cloud" option is offered: set up and the policy is not `local`. */
    public function configured(): bool
    {
        return $this->ready() && $this->policy() !== 'local';
    }

    /** WSC_SSO_POLICY; `local` while OneAuth is not set up; an unknown value means `oneauth_optional` (logged). */
    public function policy(): string
    {
        if (! $this->ready()) {
            return 'local';
        }
        $p = strtolower(trim((string) config('services.wsc_oidc.policy')));
        if ($p === '') {
            return 'oneauth_optional';
        }
        if (! in_array($p, self::POLICIES, true)) {
            Log::warning('WSC_SSO_POLICY has an unknown value; using oneauth_optional.', ['value' => mb_substr($p, 0, 40)]);

            return 'oneauth_optional';
        }

        return $p;
    }

    /** Issuers accepted on provisioning events and logout tokens: WSC_OIDC_ACCEPTED_ISSUERS, else both WorkSuite issuers when ours is one of them. */
    public function acceptedIssuers(): array
    {
        $own = $this->issuer();
        $raw = trim((string) config('services.wsc_oidc.accepted_issuers'));
        $list = $raw !== ''
            ? array_map(fn ($i) => rtrim(trim($i), '/'), explode(',', $raw))
            : (in_array($own, [self::ISSUER_ACCOUNT, self::ISSUER_AUTH], true) ? [self::ISSUER_ACCOUNT, self::ISSUER_AUTH] : []);

        return array_values(array_unique(array_filter([$own, ...$list])));
    }

    /**
     * Whether this user may sign in (or reset a password) without WorkSuite Cloud under the current policy.
     * SSO-ONEAUTH: under oneauth_required there is exactly ONE emergency path, WSC_SSO_BREAKGLASS (empty = off).
     * Linked users and platform staff without a link are refused; never-linked customer accounts keep local sign-in
     * (hosting-customer sign-in is the owner's decision, docs/sso-oneauth.md).
     */
    public function localSignInAllowed(User $user): bool
    {
        if ($this->policy() !== 'oneauth_required') {
            return true;
        }
        if ($this->isBreakGlass($user)) {
            return true;
        }

        return ! $user->wsc_sub && ! \App\Services\Ai\McpOAuthService::isPlatformStaff((string) $user->id);
    }

    /** The email is listed in WSC_SSO_BREAKGLASS (case-insensitive). */
    public function isBreakGlass(User $user): bool
    {
        $list = array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) config('services.wsc_oidc.breakglass'))));

        return $list !== [] && in_array(strtolower(trim((string) $user->email)), $list, true);
    }

    /** A non-WorkSuite-Cloud sign-in that only the break-glass list lets through (audited by the caller). */
    public function usesBreakGlass(User $user): bool
    {
        return $this->policy() === 'oneauth_required' && $this->isBreakGlass($user)
            && ($user->wsc_sub || \App\Services\Ai\McpOAuthService::isPlatformStaff((string) $user->id));
    }

    /** Under oneauth_required: refuses a password (or other non-OneAuth) sign-in for a linked, non-break-glass user. */
    public function guardLocalSignIn(User $user): void
    {
        if (! $this->localSignInAllowed($user)) {
            throw new ApiException('sso_required', self::PASSWORD_OFF, 403, [], ['sso_required' => true, 'sso' => [['key' => self::KEY, 'label' => self::LABEL]]]);
        }
    }

    /** APP_LOCAL_2FA=when_idp_lacks_mfa and the verified id_token of this sign-in shows a second factor. */
    public function skipsLocalSecondFactor(?array $claims): bool
    {
        return $claims !== null && strtolower(trim((string) config('services.wsc_oidc.local_2fa'))) === 'when_idp_lacks_mfa' && self::idpUsedMfa($claims);
    }

    public static function idpUsedMfa(array $claims): bool
    {
        return ($claims['acr'] ?? null) === 'urn:worksuite:acr:mfa'
            || (is_array($claims['amr'] ?? null) && array_intersect(array_map('strval', $claims['amr']), self::MFA_AMR) !== []);
    }

    /** The claims of the WorkSuite Cloud sign-in this request finished, once (null for other providers). */
    public function takeSignIn(): ?array
    {
        [$c, $this->signedIn] = [$this->signedIn, null];

        return $c;
    }

    public function redirectUri(): string
    {
        return (string) (config('services.wsc_oidc.redirect_uri')
            ?: rtrim((string) (config('platform.panel_url') ?: config('app.url')), '/').'/auth/wsc/callback');
    }

    private function issuer(): string
    {
        return rtrim((string) config('services.wsc_oidc.issuer'), '/');
    }

    private function discovery(?string $iss = null): array
    {
        $iss = rtrim($iss ?? $this->issuer(), '/');

        return Cache::remember('wsc_oidc:disco:'.md5($iss), 3600, fn () => Http::timeout(8)->acceptJson()->get($iss.'/.well-known/openid-configuration')->throw()->json());
    }

    /** Sign-in routes: refused while not set up or under WSC_SSO_POLICY=local. */
    private function guard(): void
    {
        if (! $this->configured()) {
            throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
        }
    }

    /** Server-to-server routes (provisioning, back-channel logout): work under every policy once set up. */
    private function guardReady(): void
    {
        if (! $this->ready()) {
            throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
        }
    }

    /**
     * Launcher sign-in (OIDC Core §4, third-party-initiated login): is `iss` one this panel accepts
     * (the configured issuer, or one of accepted_issuers)?
     */
    public function acceptsInitiationIssuer(string $iss): bool
    {
        $iss = rtrim(trim($iss), '/');

        return $iss !== '' && in_array($iss, $this->acceptedIssuers(), true);
    }

    /**
     * Launcher sign-in: `target_link_uri` as a same-origin path (path + query + fragment), or null when it is not
     * on the panel's own origin (the origin of the redirect URI) and must be dropped. A path that starts with a
     * single `/` is accepted too.
     */
    public function targetToNext(string $target): ?string
    {
        if ($target === '' || strlen($target) > 2048 || preg_match('/[\x00-\x20\\\\]/', $target)) {
            return null;
        }
        if (str_starts_with($target, '/')) {
            return str_starts_with($target, '//') ? null : $target;
        }
        $t = parse_url($target);
        $self = parse_url($this->redirectUri());
        if (! is_array($t) || ! is_array($self) || ! isset($t['scheme'], $t['host'], $self['scheme'], $self['host']) || isset($t['user']) || isset($t['pass'])) {
            return null;
        }
        $port = static fn (array $u): int => (int) ($u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80));
        if (strtolower($t['scheme']) !== strtolower($self['scheme']) || strtolower($t['host']) !== strtolower($self['host']) || $port($t) !== $port($self)) {
            return null;
        }

        return ($t['path'] ?? '/').(isset($t['query']) ? '?'.$t['query'] : '').(isset($t['fragment']) ? '#'.$t['fragment'] : '');
    }

    /** The authorisation URL; `silent` asks for prompt=none (the launcher's ?sso=1); `loginHint` is passed on. */
    public function start(bool $silent = false, ?string $loginHint = null): string
    {
        $this->guard();
        $d = $this->discovery();
        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);
        Cache::put("sso:state:{$state}", ['key' => self::KEY, 'verifier' => $verifier, 'nonce' => $nonce, 'iss' => $this->issuer()], now()->addMinutes(10));

        return $d['authorization_endpoint'].'?'.http_build_query(array_filter([
            'client_id' => config('services.wsc_oidc.client_id'), 'redirect_uri' => $this->redirectUri(), 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
            'prompt' => $silent ? 'none' : null,
            'login_hint' => ($h = trim((string) $loginHint)) !== '' && strlen($h) <= 254 ? $h : null,
        ]));
    }

    /** Exchanges the code for tokens, verifies the id_token and returns the matching staff user. */
    public function finish(array $st, string $code): User
    {
        $this->guard();
        $this->signedIn = null;
        // The flow's own issuer (states from before Phase B have none: the configured one).
        $iss = rtrim((string) ($st['iss'] ?? $this->issuer()), '/');
        if ($iss !== $this->issuer() && ! in_array($iss, $this->acceptedIssuers(), true)) {
            throw new ApiException('unauthenticated', 'This sign-in started under another WorkSuite Cloud address. Start again.', 401);
        }
        $d = $this->discovery($iss);
        $tok = Http::asForm()->acceptJson()->timeout(10)->post($d['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri(),
            'client_id' => config('services.wsc_oidc.client_id'), 'client_secret' => config('services.wsc_oidc.client_secret'), 'code_verifier' => $st['verifier'],
        ])->json();
        $idToken = is_array($tok) ? ($tok['id_token'] ?? null) : null;
        if (! is_string($idToken) || $idToken === '') {
            throw new ApiException('unauthenticated', 'WorkSuite Cloud did not accept the sign-in.', 401);
        }
        $claims = $this->verify($idToken, [$iss], (string) ($st['nonce'] ?? ''));
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        if ($email === '' || ! filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($claims['wsc_staff'] ?? false) !== true) {
            throw new ApiException('unauthenticated', 'WorkSuite Cloud did not vouch for a verified staff email address.', 401);
        }
        $role = (string) ($claims['wsc_app_role'] ?? '');
        if (! in_array($role, ProjectAccess::PLATFORM_ROLES, true)) {
            throw new ApiException('forbidden', "You don't have a CloudPanel role in WorkSuite Cloud ({$email}). Ask a WorkSuite Cloud administrator for access.", 403);
        }
        $orgId = $this->staffOrganizationId();
        $user = $this->upsert((string) ($claims['sub'] ?? ''), $email, (string) ($claims['name'] ?? ''), $role);
        $active = Membership::allTenants()->where('organization_id', $orgId)->where('user_id', $user->id)->where('status', 'active')->exists();
        if (! $active) {
            throw new ApiException('forbidden', "The CloudPanel account for {$email} is suspended.", 403);
        }
        $this->signedIn = $claims;

        return $user;
    }

    /** The organisation panel staff are members of: WSC_STAFF_ORGANIZATION_ID, else the oldest super admin's (else any staff member's). */
    public function staffOrganizationId(): string
    {
        $id = config('services.wsc_oidc.staff_organization_id')
            ?: Membership::allTenants()->where('role', 'super_admin')->where('status', 'active')->orderBy('created_at')->orderBy('id')->value('organization_id')
            ?: Membership::allTenants()->whereIn('role', ProjectAccess::PLATFORM_ROLES)->orderBy('created_at')->orderBy('id')->value('organization_id');
        if (! $id) {
            throw new ApiException('conflict', 'CloudPanel has no staff organisation yet (no super admin). Set WSC_STAFF_ORGANIZATION_ID.', 409);
        }

        return (string) $id;
    }

    /**
     * Links (by `wsc_sub`, else by email, case-insensitive) or creates the WorkSuite Cloud admin's panel user and
     * gives them `$role` in the staff organisation. Re-enables them only when WorkSuite Cloud disabled them.
     */
    public function upsert(string $sub, string $email, string $name, string $role): User
    {
        $email = strtolower(trim($email));
        if (! preg_match('/^staff:[A-Za-z0-9_-]{1,64}$/', $sub) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! in_array($role, ProjectAccess::PLATFORM_ROLES, true)) {
            throw new ApiException('unauthenticated', 'WorkSuite Cloud sent an incomplete staff account.', 401);
        }
        $orgId = $this->staffOrganizationId();

        return DB::transaction(function () use ($sub, $email, $name, $role, $orgId) {
            $user = User::where('wsc_sub', $sub)->lockForUpdate()->first();
            if (! $user) {
                $user = User::whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
                if ($user && $user->wsc_sub && $user->wsc_sub !== $sub) {
                    throw new ApiException('conflict', "{$email} is already linked to another WorkSuite Cloud admin.", 409);
                }
            }
            $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : Str::before($email, '@');
            if (! $user) {
                $user = User::create(['name' => $name, 'email' => $email, 'password' => Str::random(64), 'email_verified_at' => now(), 'current_organization_id' => $orgId, 'sign_in_method' => 'sso']);
            } elseif ($user->email !== $email && ! User::whereRaw('LOWER(email) = ?', [$email])->where('id', '!=', $user->id)->exists()) {
                $user->email = $email;
            }
            $user->forceFill(['wsc_sub' => $sub, 'managed_by_wsc' => true, 'name' => $name, 'current_organization_id' => $user->current_organization_id ?: $orgId]);
            $m = Membership::allTenants()->where('organization_id', $orgId)->where('user_id', $user->id)->first()
                ?? new Membership(['organization_id' => $orgId, 'user_id' => $user->id, 'status' => 'active']);
            $m->role = $role;
            $m->invite_token_hash = null;
            if ($user->wsc_disabled_at) {
                $m->status = 'active'; // only undo a WorkSuite Cloud disable, never a local suspension
                $user->wsc_disabled_at = null;
            }
            $user->save();
            $m->save();

            return $user;
        });
    }

    /** Disables a linked (or email-matched) user in the staff organisation and ends their sessions; their data stays. */
    public function disable(string $sub, string $email): void
    {
        $user = User::where('wsc_sub', $sub)->first()
            ?? ($email !== '' ? User::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->whereNull('wsc_sub')->first() : null);
        if (! $user) {
            return;
        }
        $orgId = $this->staffOrganizationId();
        $m = Membership::allTenants()->where('organization_id', $orgId)->where('user_id', $user->id)->first();
        if (! $m) {
            return;
        }
        DB::transaction(function () use ($user, $m, $sub, $orgId) {
            if ($m->status === 'active') {
                $m->forceFill(['status' => 'suspended'])->save();
                $user->wsc_disabled_at = now();
            }
            $user->forceFill(['wsc_sub' => $sub, 'managed_by_wsc' => true])->save();
            $user->tokens()->where('organization_id', $orgId)->delete();
        });
    }

    /** Verifies a provisioning JWS (iss, aud, exp, single-use jti) and applies it. */
    public function provision(string $jwt): void
    {
        $this->guardReady();
        // Signed with the account issuer whichever issuer this app signs in with (OneAuth's primary issuer).
        $claims = $this->verify($jwt, $this->acceptedIssuers(), null);
        $jti = (string) ($claims['jti'] ?? '');
        $event = (string) ($claims['event'] ?? '');
        if ($jti === '' || strlen($jti) > 200 || ! in_array($event, ['upsert', 'disable'], true) || ! is_numeric($claims['iat'] ?? null)) {
            throw new ApiException('bad_request', 'That provisioning event is incomplete.', 400);
        }
        if (! Cache::add('wsc_prov:jti:'.hash('sha256', $jti), 1, max(60, (int) $claims['exp'] - time() + 120))) {
            throw new ApiException('unauthenticated', 'That provisioning event was already used.', 401);
        }
        $sub = (string) ($claims['sub'] ?? '');
        $event === 'upsert'
            ? $this->upsert($sub, (string) ($claims['email'] ?? ''), (string) ($claims['name'] ?? ''), (string) ($claims['role'] ?? ''))
            : $this->disable($sub, (string) ($claims['email'] ?? ''));
        app(\App\Services\AuditLogger::class)->log('users.wsc_'.$event, 'users', User::where('wsc_sub', $sub)->value('id'), ['sub' => $sub, 'role' => $claims['role'] ?? null], $this->staffOrganizationId());
    }

    /**
     * Verifies an RS256 token whose `iss` is one of `$issuers` against that issuer's JWKS (from its discovery
     * document), and its aud and exp (nonce when given); returns the claims.
     */
    public function verify(string $jwt, array $issuers, ?string $nonce): array
    {
        $bad = fn () => new ApiException('unauthenticated', 'The WorkSuite Cloud sign-in could not be verified.', 401);
        $claims = $this->signed($jwt, $issuers);
        if ($claims === null) {
            throw $bad();
        }
        $aud = (array) ($claims['aud'] ?? []);
        $now = time();
        if (! in_array(config('services.wsc_oidc.client_id'), $aud, true)
            || ! is_numeric($claims['exp'] ?? null) || $claims['exp'] + 60 < $now
            || ($nonce !== null && ($nonce === '' || ! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))))) {
            throw $bad();
        }

        return $claims;
    }

    /**
     * The claims of an RS256 JWS signed by the JWKS of its `iss`, when that issuer is one of `$issuers`; else null.
     * Public so the OneAuth (customer) sign-in verifies its id_tokens the same way (OneAuthSignIn).
     */
    public function signed(string $jwt, array $issuers): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::b64($h), true);
        $claims = json_decode(self::b64($p), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? '') !== 'RS256') {
            return null;
        }
        $iss = rtrim((string) ($claims['iss'] ?? ''), '/');
        if ($iss === '' || ! in_array($iss, array_map(fn ($i) => rtrim((string) $i, '/'), $issuers), true)) {
            return null;
        }
        try {
            $key = $this->jwk((string) ($this->discovery($iss)['jwks_uri'] ?? ''), (string) ($header['kid'] ?? ''));
        } catch (\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException) {
            return null;
        }
        if (! $key || openssl_verify("{$h}.{$p}", self::b64($s), $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        return $claims;
    }

    /**
     * OIDC Back-Channel Logout 1.0: verifies a logout token (iss accepted, signature, aud, iat within 5 minutes,
     * exp, the logout event, no nonce, sub or sid, single-use jti) and ends the OneAuth-made sessions it names:
     * by `sid`, else every OneAuth-made session of the user linked to `sub`. Returns false for a bad token.
     */
    public function backchannelLogout(string $jwt): bool
    {
        if (! $this->ready() || $jwt === '' || strlen($jwt) > 16384) {
            return false;
        }
        $c = $this->signed($jwt, $this->acceptedIssuers());
        $now = time();
        if ($c === null
            || ! in_array(config('services.wsc_oidc.client_id'), (array) ($c['aud'] ?? []), true)
            || ! is_numeric($c['iat'] ?? null) || abs($now - (int) $c['iat']) > 300
            || (array_key_exists('exp', $c) && (! is_numeric($c['exp']) || $c['exp'] < $now))
            || ! is_array($c['events'] ?? null) || ! array_key_exists(self::LOGOUT_EVENT, $c['events'])
            || array_key_exists('nonce', $c)) {
            return false;
        }
        $sub = is_string($c['sub'] ?? null) ? $c['sub'] : '';
        $sid = is_string($c['sid'] ?? null) ? $c['sid'] : '';
        $jti = is_string($c['jti'] ?? null) ? $c['jti'] : '';
        if (($sub === '' && $sid === '') || $jti === '' || strlen($jti) > 200 || strlen($sid) > 255) {
            return false;
        }
        $ttl = max(600, is_numeric($c['exp'] ?? null) ? (int) $c['exp'] - $now : 0);
        if (! Cache::add('wsc_bcl:jti:'.hash('sha256', $c['iss'].'|'.$jti), 1, $ttl)) {
            return false;
        }
        $users = $sub !== '' ? User::where('wsc_sub', $sub)->pluck('id')->all() : null;
        $q = \App\Models\AccessToken::query()->where('wsc_session', true)->where('tokenable_type', (new User)->getMorphClass());
        if ($sid !== '') {
            $q->where('wsc_sid', $sid);
        }
        if ($users !== null) {
            $q->whereIn('tokenable_id', $users);
        }
        $ended = ($users === [] ? 0 : $q->delete());
        $uid = $users[0] ?? null;
        app(\App\Services\AuditLogger::class)->log('auth.wsc_backchannel_logout', 'users', $uid, ['sub' => $sub ?: null, 'by' => $sid !== '' ? 'sid' : 'sub', 'sessions_ended' => $ended, 'iss' => $c['iss']],
            $uid ? User::find($uid)?->current_organization_id : null);

        return true;
    }

    /** The RSA public key for `kid`; refetches the JWKS once when the kid is unknown (key rotation). */
    private function jwk(string $uri, string $kid): mixed
    {
        $ck = 'wsc_oidc:jwks:'.md5($uri);
        foreach ([false, true] as $fresh) {
            if ($fresh) {
                Cache::forget($ck);
            }
            $keys = Cache::remember($ck, 3600, fn () => Http::timeout(8)->acceptJson()->get($uri)->throw()->json('keys') ?? []);
            foreach ($keys as $k) {
                if (($k['kty'] ?? '') === 'RSA' && ($kid === '' || ($k['kid'] ?? '') === $kid) && ! empty($k['n']) && ! empty($k['e'])) {
                    return openssl_pkey_get_public(self::rsaPem(self::b64($k['n']), self::b64($k['e'])));
                }
            }
        }

        return null;
    }

    private static function b64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4));
    }

    private static function der(int $tag, string $body): string
    {
        $len = strlen($body);
        $l = $len < 128 ? chr($len) : (($b = ltrim(pack('N', $len), "\0")) ? chr(0x80 | strlen($b)).$b : '');

        return chr($tag).$l.$body;
    }

    private static function rsaPem(string $n, string $e): string
    {
        $int = fn ($v) => self::der(0x02, (ord($v[0] ?? "\0") > 0x7F ? "\0" : '').$v);
        $rsa = self::der(0x30, $int($n).$int($e));
        $spki = self::der(0x30, self::der(0x30, self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01").self::der(0x05, '')).self::der(0x03, "\0".$rsa));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }
}
