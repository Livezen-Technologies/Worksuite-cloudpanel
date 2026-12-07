<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OrganizationService;
use App\Support\Rbac;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function register(Request $request, OrganizationService $organizations)
    {
        app(\App\Services\Auth\CaptchaService::class)->check($request->input('captcha'), 'signup');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => ['required', 'string', Password::min(8)],
            'organization' => 'required|string|max:120',
        ]);
        [$user, $org] = DB::transaction(function () use ($data, $organizations) {
            $user = User::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => $data['password']]);
            $org = $organizations->create($data['organization'], $user);

            return [$user->fresh(), $org];
        });
        $this->audit->log('auth.register', 'users', $user->id, [], $org->id, $user->id, $user->email);
        app(\App\Services\EmailTemplateService::class)->notify('welcome', $user);
        app(AccountRecoveryController::class)->sendVerification($user);

        return \App\Support\SessionCookie::respond(['user' => $user], $this->issue($user), 201);
    }

    public function login(Request $request)
    {
        // SVC-6: the bot check comes first (not on the second step, when only the code is new).
        if (! $request->filled('otp') && ! $request->filled('passkey')) {
            app(\App\Services\Auth\CaptchaService::class)->check($request->input('captcha'), 'login');
        }
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string', 'otp' => 'nullable|string',
            'passkey' => 'nullable|array', 'passkey.challenge_id' => 'required_with:passkey|string', 'passkey.credential' => 'required_with:passkey|array']);
        \App\Support\SignInLock::guard($data['email']);
        $user = User::where('email', strtolower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            \App\Support\SignInLock::fail($data['email'], $user);
            throw new ApiException('unauthenticated', 'The email or password is incorrect.', 401);
        }
        $this->guardRequiredSso($user);
        // SSO Phase B: under WSC_SSO_POLICY=oneauth_required linked staff sign in with WorkSuite Cloud only.
        app(\App\Services\Auth\WscStaffSso::class)->guardLocalSignIn($user);
        // Second factor: TOTP code or a passkey assertion for this user (UACC-002).
        if (! empty($data['passkey'])) {
            app(\App\Services\WebAuthnService::class)->authenticate($data['passkey']['challenge_id'], $data['passkey']['credential'], $user);
        } elseif ($user->mfa_enabled && ! Totp::verify((string) $user->mfa_secret, $data['otp'] ?? null)) {
            // MFA-REC: a one-time recovery code stands in for a lost authenticator.
            if (! \App\Support\RecoveryCodes::consume($user, $data['otp'] ?? null)) {
                if (! empty($data['otp'])) {
                    \App\Support\SignInLock::fail($user->email, $user, 'two_factor');
                }
                throw new ApiException('unauthenticated', empty($data['otp']) ? 'Enter the code from your authenticator app, a recovery code, or use a passkey.' : 'The two-factor code is incorrect.', 401, ['otp' => ['A valid one-time code is required.']],
                    ['mfa_required' => true, 'passkey_available' => \App\Models\Passkey::where('user_id', $user->id)->exists()]);
            }

            return $this->completeLogin($user, 'password+recovery_code');
        }

        return $this->completeLogin($user, ! empty($data['passkey']) ? 'password+passkey' : ($user->mfa_enabled ? 'password+totp' : 'password'));
    }

    /**
     * SSO-POL: an organisation can require its members to sign in with a sign-in app. Owners and super admins
     * keep their password so a broken provider never locks everyone out; the rule waits until an app is set up.
     */
    private function guardRequiredSso(User $user): void
    {
        $org = $user->currentOrganization ?? $user->memberships()->where('status', 'active')->accepted()->first()?->organization;
        if (! $org?->setting('security.require_sso') || in_array($user->roleName(), ['owner', 'super_admin'], true)) {
            return;
        }
        $apps = app(\App\Services\Auth\SsoService::class)->enabled();
        if (! $apps) {
            return;
        }
        $names = implode(' or ', array_column($apps, 'label'));
        throw new ApiException('sso_required', "Your organisation signs in with {$names}. Use that button below instead of your password.", 403, [], ['sso_required' => true, 'sso' => $apps]);
    }

    /** SVC-6/7: what the sign-in page offers (captcha, sign-in apps). Public. */
    public function config()
    {
        return $this->data(['captcha' => app(\App\Services\Auth\CaptchaService::class)->publicConfig(), 'sso' => app(\App\Services\Auth\SsoService::class)->enabled(),
            'wsc_policy' => app(\App\Services\Auth\WscStaffSso::class)->policy(), 'version' => config('platform.version')]);
    }

    /** SVC-7: the provider's authorisation URL. */
    public function ssoStart(Request $request, string $provider)
    {
        // Staff SSO: ?prompt=none tries a silent WorkSuite Cloud sign-in (the launcher's ?sso=1).
        return $this->data(['url' => app(\App\Services\Auth\SsoService::class)->start($provider, $request->query('prompt') === 'none')]);
    }

    /**
     * Launcher sign-in (OIDC Core §4, third-party-initiated login): GET /api/v1/auth/wsc/start, the browser route
     * that is staff-panel's initiate_login_uri. `?iss=&target_link_uri=&login_hint=` start the normal (never silent)
     * WorkSuite Cloud sign-in with a 302; OneAuth comes back to the SPA's /auth/wsc/callback as for the button.
     * `iss` must be an accepted issuer (else /login?wsc=bad_issuer and nothing starts); `target_link_uri` must be on
     * the panel's own origin (else dropped) and reaches the SPA in the short-lived `wsc_next` cookie. Without `iss`
     * it starts the same flow as the "Sign in with WorkSuite Cloud" button. Refused as before while WorkSuite Cloud
     * is not set up or under WSC_SSO_POLICY=local.
     */
    public function wscStart(Request $request)
    {
        $wsc = app(\App\Services\Auth\WscStaffSso::class);
        if (! $wsc->configured()) {
            throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
        }
        $silent = $request->query('prompt') === 'none';
        $next = null;
        $iss = (string) $request->query('iss', '');
        if ($iss !== '') {
            if (! $wsc->acceptsInitiationIssuer($iss)) {
                return redirect('/login?wsc=bad_issuer', 302)->header('Cache-Control', 'no-store');
            }
            $silent = false;
            $target = (string) $request->query('target_link_uri', '');
            if ($target !== '') {
                $next = $wsc->targetToNext($target);
                if ($next === null) {
                    \Illuminate\Support\Facades\Log::warning('Launcher sign-in: dropped a target_link_uri that is not on the panel origin.');
                }
            }
        }
        try {
            $url = $wsc->start($silent, (string) $request->query('login_hint', ''));
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Launcher sign-in: WorkSuite Cloud could not be reached.', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return redirect('/login?wsc=unavailable', 302)->header('Cache-Control', 'no-store');
        }
        $res = redirect()->away($url, 302)->header('Cache-Control', 'no-store');
        if ($next !== null) {
            $res->withCookie(cookie('wsc_next', $next, 10, '/', null, str_starts_with($wsc->redirectUri(), 'https://'), false, false, 'lax'));
        }

        return $res;
    }

    /**
     * Staff SSO part 2: a signed provisioning event from WorkSuite Cloud (compact JWS, application/jwt).
     * `upsert` links or creates the staff user with their role; `disable` suspends them and ends their sessions.
     */
    public function wscProvision(Request $request)
    {
        if (strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/jwt') {
            throw new ApiException('bad_request', 'Send the event as application/jwt.', 415);
        }
        $jwt = trim((string) $request->getContent());
        if ($jwt === '' || strlen($jwt) > 16384 || substr_count($jwt, '.') !== 2) {
            throw new ApiException('bad_request', 'That provisioning event is not a compact JWS.', 400);
        }
        app(\App\Services\Auth\WscStaffSso::class)->provision($jwt);

        return response()->noContent();
    }

    /**
     * SSO Phase B: OIDC Back-Channel Logout from OneAuth (form field logout_token; no cookies, no CSRF).
     * 200 for a good token even when no session matched, 400 invalid_request for a bad one.
     */
    public function wscBackchannelLogout(Request $request)
    {
        $ok = app(\App\Services\Auth\WscStaffSso::class)->backchannelLogout(trim((string) $request->input('logout_token')));

        return response()->json($ok ? (object) [] : ['error' => 'invalid_request'], $ok ? 200 : 400)->header('Cache-Control', 'no-store');
    }

    /**
     * SVC-7: finishes a provider sign-in. Accounts with two-factor still need their code:
     * the first call returns mfa_required with a one-time ticket, the second sends ticket + otp.
     */
    public function ssoFinish(Request $request)
    {
        $data = $request->validate(['state' => 'required_without:ticket|string|max:100', 'code' => 'required_without:ticket|string|max:2000', 'ticket' => 'nullable|string|max:80', 'otp' => 'nullable|string|max:20']);
        $wscSso = app(\App\Services\Auth\WscStaffSso::class);
        if (! empty($data['ticket'])) {
            // The ticket holds the user and, for a WorkSuite Cloud sign-in, its session context (older tickets: the user id only).
            $held = \Illuminate\Support\Facades\Cache::get('sso:ticket:'.$data['ticket']);
            $user = User::find(is_array($held) ? ($held['user'] ?? null) : $held);
            $wsc = is_array($held) ? ($held['wsc'] ?? null) : null;
            $oa = is_array($held) && is_string($held['oa'] ?? null) ? rescue(fn () => json_decode(\Illuminate\Support\Facades\Crypt::decryptString($held['oa']), true), null, false) : null;
            $oneauth = is_array($oa) && is_string($oa['token'] ?? null) && is_int($oa['expires_at'] ?? null)
                ? ['token' => $oa['token'], 'expires_at' => \Illuminate\Support\Carbon::createFromTimestamp($oa['expires_at'])] : null;
            if (! $user) {
                throw ApiException::validation(['ticket' => ['This sign-in has expired. Start again.']]);
            }
        } else {
            $wscSso->takeSignIn();
            app(\App\Services\Auth\OneAuthSignIn::class)->takeAccessToken();
            $user = app(\App\Services\Auth\SsoService::class)->finish($data['state'], $data['code']);
            $claims = $wscSso->takeSignIn();
            // D17: the person's own OneAuth token for the invite wizard's look-up, when the sign-in may make one.
            $oneauth = app(\App\Services\Auth\OneAuthSignIn::class)->takeAccessToken();
            $wsc = $claims === null ? null : ['sid' => is_string($claims['sid'] ?? null) ? mb_substr($claims['sid'], 0, 255) : null, 'idp_mfa' => $wscSso->skipsLocalSecondFactor($claims)];
        }
        if ($wsc === null) {
            $wscSso->guardLocalSignIn($user); // another sign-in app is not WorkSuite Cloud
        }
        \App\Support\SignInLock::guard($user->email);
        // SSO Phase B, APP_LOCAL_2FA=when_idp_lacks_mfa: the WorkSuite Cloud sign-in already had a second factor.
        $skip = $user->mfa_enabled && ($wsc['idp_mfa'] ?? false) === true;
        $viaRecovery = false;
        if ($user->mfa_enabled && ! $skip && ! Totp::verify((string) $user->mfa_secret, $data['otp'] ?? null)
            && ! ($viaRecovery = \App\Support\RecoveryCodes::consume($user, $data['otp'] ?? null))) {
            if (! empty($data['otp'])) {
                \App\Support\SignInLock::fail($user->email, $user, 'two_factor');
            }
            $ticket = $data['ticket'] ?? \Illuminate\Support\Str::random(40);
            $held = $wsc === null && $oneauth === null ? $user->id : ['user' => $user->id, 'wsc' => $wsc]
                + ($oneauth !== null ? ['oa' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['token' => $oneauth['token'], 'expires_at' => $oneauth['expires_at']->getTimestamp()]))] : []);
            \Illuminate\Support\Facades\Cache::put('sso:ticket:'.$ticket, $held, now()->addMinutes(5));
            throw new ApiException('unauthenticated', empty($data['otp']) ? 'Enter the code from your authenticator app.' : 'The two-factor code is incorrect.', 401, ['otp' => ['A valid one-time code is required.']], ['mfa_required' => true, 'ticket' => $ticket]);
        }
        if (! empty($data['ticket'])) {
            \Illuminate\Support\Facades\Cache::forget('sso:ticket:'.$data['ticket']);
        }
        $meta = $wsc !== null && $user->mfa_enabled && strtolower(trim((string) config('services.wsc_oidc.local_2fa'))) === 'when_idp_lacks_mfa'
            ? ['local_2fa' => $skip ? 'skipped_idp_mfa' : 'asked'] : [];

        return $this->completeLogin($user, $viaRecovery ? 'sso+recovery_code' : 'sso', $wsc, $meta, is_array($oneauth) ? $oneauth : null);
    }

    /** Issues the session token after a successful sign-in (password(+2FA) or passkey). */
    public function completeLogin(User $user, string $method, ?array $wsc = null, array $meta = [], ?array $oneauth = null)
    {
        \App\Support\SignInLock::clear($user->email);
        if (! $user->current_organization_id || ! $user->membership()) {
            $user->current_organization_id = $user->memberships()->where('status', 'active')->accepted()->value('organization_id');
        }
        $user->forceFill(['last_login_at' => now()])->save();
        // EML: a sign-in from an address this user has not signed in from before.
        $ip = request()->ip();
        $seen = \App\Models\AuditLog::where('user_id', $user->id)->where('action', 'auth.login');
        if ($ip && (clone $seen)->exists() && ! (clone $seen)->where('ip', $ip)->exists()) {
            app(\App\Services\EmailTemplateService::class)->notify('new_sign_in', $user, [
                'ip' => $ip, 'location' => 'Unknown', 'device' => \Illuminate\Support\Str::limit((string) request()->userAgent(), 120) ?: 'Unknown', 'time' => now()->toDayDateTimeString().' UTC',
            ]);
        }
        // SSO-ONEAUTH: the one emergency path (WSC_SSO_BREAKGLASS under oneauth_required) is audited on every use.
        if ($wsc === null && app(\App\Services\Auth\WscStaffSso::class)->usesBreakGlass($user)) {
            $meta['breakglass'] = true;
            $this->audit->log('auth.breakglass_used', 'users', $user->id, ['method' => $method], $user->current_organization_id, $user->id, $user->email);
        }
        $this->audit->log('auth.login', 'users', $user->id, ['method' => $method] + $meta, $user->current_organization_id, $user->id, $user->email);

        return \App\Support\SessionCookie::respond(['user' => $user], $this->issue($user, $wsc, $oneauth));
    }

    public function logout(Request $request)
    {
        if ($staff = \App\Support\Impersonation::staffFor($request->user())) {
            $this->audit->log('customer.impersonate_end', 'organizations', $request->user()->current_organization_id, ['as' => $request->user()->email, 'by' => $staff->email], $request->user()->current_organization_id, $staff->id, $staff->email);
        }
        $request->user()->currentAccessToken()?->delete();
        if (\App\Support\SessionCookie::enabled() && $request->cookies->has(\App\Support\SessionCookie::NAME)) {
            return $this->endCookieSession($request, $staff);
        }

        return response()->noContent();
    }

    /**
     * SSO-ONEAUTH (BFF): signs the cookie session out. Ending a support session (CUS-3) puts the staff member's own
     * session back from the httpOnly `panel_staff_session` cookie, when it is still theirs and still valid.
     */
    private function endCookieSession(Request $request, ?User $staff)
    {
        $C = \App\Support\SessionCookie::class;
        $held = (string) $request->cookies->get($C::STAFF, '');
        $back = $held !== '' && $staff ? \Laravel\Sanctum\PersonalAccessToken::findToken($held) : null;
        $ok = $back && $back->tokenable_id === $staff->id && (! $back->expires_at || $back->expires_at->isFuture());
        $res = $ok ? $this->data(['restored' => true]) : response()->noContent();
        if ($ok) {
            return $res->withCookie($C::make($C::NAME, $held, 43200))->withCookie($C::forget($C::STAFF));
        }

        return $res->withCookie($C::forget($C::NAME))->withCookie($C::forget($C::STAFF))->withCookie($C::forget($C::HINT));
    }

    public function me(Request $request, Rbac $rbac)
    {
        $user = $request->user();
        $role = $user->roleName();

        return $this->data([
            'user' => $user->toArray() + ['mfa_recovery_codes_left' => $user->mfa_enabled ? \App\Support\RecoveryCodes::remaining($user) : null],
            'organization' => $user->currentOrganization,
            'role' => $role,
            'permissions' => array_keys($user->effectivePermissions()),
            'impersonated_by' => ($staff = \App\Support\Impersonation::staffFor($user)) ? ['name' => $staff->name, 'email' => $staff->email, 'expires_at' => $user->currentAccessToken()?->expires_at?->toIso8601ZuluString()] : null,
            'mfa_setup_required' => (bool) ($user->currentOrganization?->setting('security.require_mfa')) && ! $user->hasSecondFactor(),
            'organizations' => $user->memberships()->accepted()->with('organization:id,name,slug')->get()->map(fn ($m) => ['id' => $m->organization_id, 'name' => $m->organization?->name, 'role' => $m->role]),
        ]);
    }

    public function mfaEnable(Request $request)
    {
        $user = $request->user();
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled' => false])->save();
        $issuer = rawurlencode(config('app.name'));

        return $this->data(['secret' => $secret, 'otpauth_url' => "otpauth://totp/{$issuer}:".rawurlencode($user->email)."?secret={$secret}&issuer={$issuer}&digits=6&period=30"]);
    }

    public function mfaConfirm(Request $request)
    {
        $data = $request->validate(['otp' => 'required|string']);
        $user = $request->user();
        if (! $user->mfa_secret || ! Totp::verify($user->mfa_secret, $data['otp'])) {
            throw ApiException::validation(['otp' => ['The code is incorrect. Check the time on your device and try again.']]);
        }
        $user->forceFill(['mfa_enabled' => true])->save();

        // Shown once: the person saves them somewhere safe.
        return $this->data(['mfa_enabled' => true, 'recovery_codes' => \App\Support\RecoveryCodes::generate($user)]);
    }

    /** SSO-ID: the sign-in apps this person can use, with last use and whether they turned one off. */
    public function signInApps(Request $request)
    {
        return $this->data(app(\App\Services\Auth\SsoService::class)->forUser($request->user()));
    }

    public function updateSignInApp(Request $request, string $provider)
    {
        $data = $request->validate(['blocked' => 'required|boolean']);
        $user = $request->user();
        app(\App\Services\Auth\SsoService::class)->setBlocked($user, $provider, $data['blocked']);
        $this->audit->log($data['blocked'] ? 'auth.sign_in_app_blocked' : 'auth.sign_in_app_allowed', 'users', $user->id, ['provider' => $provider], $user->current_organization_id, $user->id, $user->email);

        return $this->data(app(\App\Services\Auth\SsoService::class)->forUser($user));
    }

    /** MFA-REC: a fresh set of recovery codes; the old ones stop working. Needs a current code. */
    public function mfaRecoveryCodes(Request $request)
    {
        $data = $request->validate(['otp' => 'required|string']);
        $user = $request->user();
        if (! $user->mfa_enabled || ! Totp::verify((string) $user->mfa_secret, $data['otp'])) {
            throw ApiException::validation(['otp' => ['The code is incorrect.']]);
        }
        $this->audit->log('auth.recovery_codes_regenerated', 'users', $user->id, [], $user->current_organization_id, $user->id, $user->email);

        return $this->data(['recovery_codes' => \App\Support\RecoveryCodes::generate($user)]);
    }

    public function mfaDisable(Request $request)
    {
        $data = $request->validate(['otp' => 'required|string']);
        $user = $request->user();
        if (! $user->mfa_enabled || ! Totp::verify((string) $user->mfa_secret, $data['otp'])) {
            throw ApiException::validation(['otp' => ['The code is incorrect.']]);
        }
        $user->forceFill(['mfa_enabled' => false, 'mfa_secret' => null, 'mfa_recovery_codes' => null])->save();
        app(\App\Services\EmailTemplateService::class)->notify('two_factor_disabled', $user, ['time' => now()->toDayDateTimeString().' UTC']);

        return $this->data(['mfa_enabled' => false]);
    }

    /**
     * `$wsc` (a WorkSuite Cloud sign-in) marks the session and keeps its `sid` for back-channel logout.
     * `$oneauth` (a "WorkSuite account" sign-in that may look people up, D17) keeps the person's OneAuth access token
     * on this session only, encrypted, never shown; it goes when the session goes.
     */
    private function issue(User $user, ?array $wsc = null, ?array $oneauth = null): string
    {
        $token = $user->createToken('session', ['*'], now()->addDays(30));
        $token->accessToken->forceFill(['organization_id' => $user->current_organization_id]
            + ($wsc !== null ? ['wsc_session' => true, 'wsc_sid' => $wsc['sid'] ?? null] : [])
            + (is_string($oneauth['token'] ?? null) && ($oneauth['expires_at'] ?? null) instanceof \DateTimeInterface
                ? ['oneauth_access_token' => $oneauth['token'], 'oneauth_token_expires_at' => $oneauth['expires_at']] : []))->save();

        return $token->plainTextToken;
    }
}
