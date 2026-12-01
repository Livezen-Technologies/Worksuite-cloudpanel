<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Auth\Gateway\GatewayAccessToken;
use App\Services\Auth\OneAuth\OneAuth;
use App\Services\Auth\OneAuth\OneAuthError;
use App\Services\Auth\OneAuth\OneAuthFlow;
use App\Support\RecoveryCodes;
use App\Support\SignInLock;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Sign in with WorkSuite (docs/oneauth.md): the sign-in routes under /api/v1/auth/oneauth (the browser binding cookie
 * lives on that path), back-channel logout, and the account's link under /api/v1/me/oneauth.
 */
class OneAuthController extends Controller
{
    /** What the person reads for each refusal (OneAuthError reasons). */
    private const MESSAGES = [
        'bad_state' => 'This sign-in has expired or was opened in another browser. Start again.',
        'wrong_issuer' => 'This sign-in came back from another WorkSuite address. Start again.',
        'unavailable' => 'WorkSuite sign-in is not available right now. Try again, or sign in with your password.',
        'discovery' => 'WorkSuite sign-in is not available right now. Try again, or sign in with your password.',
        'token_refused' => 'WorkSuite did not accept the sign-in. Start again.',
        'bad_signature' => 'The WorkSuite sign-in could not be verified.',
        'wrong_audience' => 'The WorkSuite sign-in could not be verified.',
        'expired' => 'The WorkSuite sign-in could not be verified.',
        'stale' => 'The WorkSuite sign-in could not be verified.',
        'bad_nonce' => 'The WorkSuite sign-in could not be verified.',
        'no_subject' => 'The WorkSuite sign-in could not be verified.',
        'email_unverified' => 'Your WorkSuite email address is not verified. Verify it in your WorkSuite account, then try again.',
        'email_mismatch' => 'That WorkSuite account uses a different email address from this CloudPanel account.',
        'no_account' => 'There is no CloudPanel account for that WorkSuite account. Sign in with your password, or ask your organisation for an invitation.',
        'linked_elsewhere' => 'This CloudPanel account is already linked to a different WorkSuite account.',
        'identity_taken' => 'That WorkSuite account is already linked to another CloudPanel account.',
        'no_access' => "You don't have access to CloudPanel with this WorkSuite account. Ask your organisation's owner for an invitation.",
    ];

    public function __construct(private OneAuth $oneauth, private OneAuthFlow $flow) {}

    private function fail(OneAuthError $e, int $status = 403): ApiException
    {
        $code = match ($e->reason) {
            'no_access' => 'oneauth_no_access',
            'bad_state', 'wrong_issuer' => 'oneauth_expired',
            'unavailable', 'discovery' => 'oneauth_unavailable',
            default => 'oneauth_refused',
        };

        return new ApiException($code, self::MESSAGES[$e->reason] ?? self::MESSAGES['token_refused'], $status, [], ['reason' => $e->reason]);
    }

    private function guardOffered(): void
    {
        if (! $this->oneauth->offered()) {
            throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
        }
    }

    /** A same-origin path inside the panel to come back to after linking, or null. */
    private static function returnTo(mixed $v): ?string
    {
        $v = is_string($v) ? $v : '';

        return preg_match('#^/(admin|app)(/[A-Za-z0-9/_-]*)?$#', $v) && strlen($v) <= 200 ? $v : null;
    }

    /** GET /auth/oneauth/start: OneAuth's authorize URL; binds the flow to this browser (cookie). */
    public function start(Request $request)
    {
        $this->guardOffered();
        $browser = $this->flow->browserFrom($request) ?: $this->flow->newBrowser();
        try {
            $url = $this->flow->start('signin', null, $browser, $request->query('prompt') === 'login' ? 'login' : null);
        } catch (OneAuthError $e) {
            throw $this->fail($e, 503);
        } catch (\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            Log::warning('Sign in with WorkSuite: discovery failed.', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            throw $this->fail(new OneAuthError('unavailable'), 503);
        }

        return $this->data(['url' => $url])->withCookie($this->flow->cookie($browser))->header('Cache-Control', 'no-store');
    }

    /**
     * POST /auth/oneauth/callback {state, code, iss?}: OneAuth's authorization response. Signs in (or asks for the
     * second step, or for the password/passkey that confirms a first link), or completes a link started from the
     * account page.
     */
    public function callback(Request $request, AuthController $auth)
    {
        $data = $request->validate(['state' => 'required|string|max:100', 'code' => 'required|string|max:2000', 'iss' => 'nullable|string|max:300']);
        $browser = $this->flow->browserFrom($request);
        try {
            $flow = $this->flow->consume($data['state'], $browser, $data['iss'] ?? null);
            if ($flow['mode'] === 'signin') {
                $this->guardOffered();
            } elseif (! $this->oneauth->ready()) {
                throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
            }
            $claims = $this->oneauth->exchange($flow['issuer'], $data['code'], $flow['verifier'], $flow['nonce']);
            $iss = rtrim((string) $claims['iss'], '/');

            if ($flow['mode'] === 'link') {
                $user = $flow['user_id'] ? User::find($flow['user_id']) : null;
                if (! $user) {
                    throw new OneAuthError('bad_state');
                }
                $this->flow->linkOwn($user, $claims, $iss);

                return $this->data(['linked' => $this->linkView($user), 'return_to' => $flow['return_to']]);
            }

            $d = $this->flow->decide($claims, $iss);
            if ($d['action'] === 'refuse') {
                throw new OneAuthError($d['reason']);
            }
            if ($d['action'] === 'pending') {
                $token = $this->flow->createPending($browser, $claims, $iss, $d['user'], $d['email']);
                throw new ApiException('oneauth_link_required', 'Confirm it is you to link your WorkSuite account to this CloudPanel account.', 409, [], [
                    'link_required' => true, 'pending' => $token, 'email' => $d['email'],
                    'mfa_required' => (bool) $d['user']->mfa_enabled, 'passkey_available' => \App\Models\Passkey::where('user_id', $d['user']->id)->exists(),
                ]);
            }

            return $this->admitAndSignIn($auth, $d['user'], $browser, [
                'sid' => is_string($claims['sid'] ?? null) ? mb_substr($claims['sid'], 0, 255) : null, 'sub' => (string) $claims['sub'],
                'org_id' => is_string($claims['org_id'] ?? null) ? $claims['org_id'] : null, 'idp_mfa' => $this->oneauth->trustsIdpMfa($claims),
            ]);
        } catch (OneAuthError $e) {
            // A signed-in person linking must not be signed out by a 401 (the SPA drops its token on 401).
            throw $this->fail($e, in_array($e->reason, ['unavailable', 'discovery'], true) ? 503 : 403);
        }
    }

    /**
     * The account's access check (OneAuthFlow::admit), then the panel's own second step unless OneAuth's MFA is
     * trusted: a 401 mfa_required with a browser-bound ticket, as for other sign-in apps.
     */
    private function admitAndSignIn(AuthController $auth, User $user, string $browser, array $ctx)
    {
        SignInLock::guard($user->email);
        $orgId = $this->flow->admit($user, $ctx['org_id']);
        $ctx['org'] = $orgId;
        if ($user->mfa_enabled && ! $ctx['idp_mfa']) {
            throw new ApiException('unauthenticated', 'Enter the code from your authenticator app, a recovery code, or use a passkey.', 401, ['otp' => ['A valid one-time code is required.']],
                ['mfa_required' => true, 'ticket' => $this->flow->ticket($browser, $user, $ctx), 'passkey_available' => \App\Models\Passkey::where('user_id', $user->id)->exists()]);
        }

        return $this->signIn($auth, $user, $ctx, $user->mfa_enabled ? 'oneauth+idp_mfa' : 'oneauth');
    }

    private function signIn(AuthController $auth, User $user, array $ctx, string $method)
    {
        $user->forceFill(['current_organization_id' => $ctx['org']])->save();
        $this->flow->touch($user);

        return $auth->completeLogin($user, $method, null, [], ['sid' => $ctx['sid'] ?? null, 'sub' => $ctx['sub']]);
    }

    /** Verifies a TOTP code, a recovery code or a passkey assertion for `$user`; returns the method suffix or throws. */
    private function secondFactor(User $user, array $data): string
    {
        if (! empty($data['passkey'])) {
            app(\App\Services\WebAuthnService::class)->authenticate($data['passkey']['challenge_id'], $data['passkey']['credential'], $user);

            return 'passkey';
        }
        if (Totp::verify((string) $user->mfa_secret, $data['otp'] ?? null)) {
            return 'totp';
        }
        if (RecoveryCodes::consume($user, $data['otp'] ?? null)) {
            return 'recovery_code';
        }
        if (! empty($data['otp'])) {
            SignInLock::fail($user->email, $user, 'two_factor');
        }

        throw new ApiException('unauthenticated', empty($data['otp']) ? 'Enter the code from your authenticator app.' : 'The two-factor code is incorrect.', 401, ['otp' => ['A valid one-time code is required.']], ['mfa_required' => true]);
    }

    private static function factorRules(): array
    {
        return ['otp' => 'nullable|string|max:40', 'passkey' => 'nullable|array', 'passkey.challenge_id' => 'required_with:passkey|string', 'passkey.credential' => 'required_with:passkey|array'];
    }

    /** POST /auth/oneauth/second-factor {ticket, otp | passkey}: the panel's own second step after OneAuth. */
    public function secondStep(Request $request, AuthController $auth)
    {
        $data = $request->validate(['ticket' => 'required|string|max:80'] + self::factorRules());
        $held = $this->flow->readTicket($data['ticket'], $this->flow->browserFrom($request));
        if (! $held) {
            throw new ApiException('oneauth_expired', 'This sign-in has expired. Start again.', 403, [], ['reason' => 'bad_state']);
        }
        SignInLock::guard($held['user']->email);
        try {
            $how = $this->secondFactor($held['user'], $data);
        } catch (ApiException $e) {
            throw new ApiException($e->errorCode, $e->getMessage(), $e->status, $e->fields, $e->extra + ['ticket' => $data['ticket']]);
        }
        $this->flow->forgetTicket($data['ticket']);

        return $this->signIn($auth, $held['user'], $held['ctx'], 'oneauth+'.$how);
    }

    /**
     * POST /auth/oneauth/confirm-link {pending, password (+ otp) | passkey}: the first Sign in with WorkSuite of an
     * unlinked account. The account's current password (with its second step when it has one) or one of its
     * passkeys, in the browser that came back from OneAuth, within 10 minutes, makes the link and signs in.
     */
    public function confirmLink(Request $request, AuthController $auth)
    {
        $this->guardOffered();
        $data = $request->validate(['pending' => 'required|string|max:100', 'password' => 'nullable|string|max:500'] + self::factorRules());
        $browser = $this->flow->browserFrom($request);
        $row = $this->flow->pending($data['pending'], $browser);
        $user = $row ? User::find($row->user_id) : null;
        if (! $row || ! $user || strtolower(trim((string) $user->email)) !== $row->email) {
            throw new ApiException('oneauth_expired', 'This link request has expired. Sign in with WorkSuite again.', 403, [], ['reason' => 'bad_state']);
        }
        SignInLock::guard($user->email);
        if (! empty($data['passkey'])) {
            app(\App\Services\WebAuthnService::class)->authenticate($data['passkey']['challenge_id'], $data['passkey']['credential'], $user);
            $how = 'passkey';
        } else {
            if (empty($data['password']) || ! Hash::check($data['password'], $user->password)) {
                SignInLock::fail($user->email, $user);
                throw new ApiException('unauthenticated', 'The password is incorrect.', 401, ['password' => ['The password is incorrect.']]);
            }
            $how = 'password';
            if ($user->mfa_enabled && ! $row->idp_mfa) {
                $how .= '+'.$this->secondFactor($user, $data);
            }
        }
        $ctx = ['sid' => $row->sid, 'sub' => $row->subject, 'org_id' => $row->org_id];
        try {
            $ctx['org'] = $this->flow->admit($user, $row->org_id);
            if (! $this->flow->spendPending($row)) {
                throw new OneAuthError('bad_state');
            }
            $this->flow->createLink($user, $row->issuer, $row->subject, $row->email, 'first_sign_in');
        } catch (OneAuthError $e) {
            throw $this->fail($e);
        }

        return $this->signIn($auth, $user, $ctx, 'oneauth+link+'.$how);
    }

    /** POST /auth/oneauth/backchannel-logout (form logout_token). 200 {} for a good token, 400 invalid_request otherwise. */
    public function backchannelLogout(Request $request)
    {
        $c = $this->oneauth->verifyLogoutToken(trim((string) $request->input('logout_token')));
        if ($c !== null) {
            $this->flow->logout($c);
        }

        return response()->json($c !== null ? (object) [] : ['error' => 'invalid_request'], $c !== null ? 200 : 400)->header('Cache-Control', 'no-store');
    }

    // ── The account's link ──────────────────────────────────────────────────

    private function linkView(User $user): ?array
    {
        $l = $this->oneauth->linkOf($user);

        return $l ? ['issuer' => $l->issuer, 'email' => $l->email_at_link, 'linked_at' => $l->linked_at?->toIso8601ZuluString(), 'last_login_at' => $l->last_login_at?->toIso8601ZuluString(), 'linked_via' => $l->linked_via] : null;
    }

    private function guardSession(Request $request): User
    {
        $user = $request->user();
        if ($user->currentAccessToken() instanceof GatewayAccessToken || \App\Support\Impersonation::staffFor($user)) {
            throw ApiException::forbidden('Link or unlink a WorkSuite account from your own signed-in session.');
        }

        return $user;
    }

    /** GET /me/oneauth: whether Sign in with WorkSuite is offered, the policy and this account's link. */
    public function show(Request $request)
    {
        $user = $request->user();
        $link = $this->linkView($user);

        return $this->data([
            'offered' => $this->oneauth->offered(), 'policy' => $this->oneauth->policy(), 'label' => OneAuth::LABEL,
            'link' => $link, 'can_unlink' => $link !== null && $this->oneauth->allowsLocal($user),
        ]);
    }

    /** POST /me/oneauth/link {return_to?}: a one-time OneAuth address that links this account when it comes back. */
    public function link(Request $request)
    {
        $this->guardOffered();
        $user = $this->guardSession($request);
        if ($this->oneauth->linkOf($user)) {
            throw ApiException::conflict('This account is already linked to a WorkSuite account. Unlink it first.');
        }
        $browser = $this->flow->browserFrom($request) ?: $this->flow->newBrowser();
        try {
            $url = $this->flow->start('link', $user, $browser, null, self::returnTo($request->input('return_to')));
        } catch (OneAuthError|\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException) {
            throw $this->fail(new OneAuthError('unavailable'), 503);
        }

        return $this->data(['url' => $url, 'expires_in' => OneAuthFlow::FLOW_TTL])->withCookie($this->flow->cookie($browser))->header('Cache-Control', 'no-store');
    }

    /** DELETE /me/oneauth: unlink. Refused under oneauth_required (the person would have no way back in), except break-glass. */
    public function unlink(Request $request)
    {
        $user = $this->guardSession($request);
        if (! $this->oneauth->allowsLocal($user)) {
            throw ApiException::forbidden('Sign in with WorkSuite is required here, so the link cannot be removed. Ask an administrator.');
        }
        if (! $this->flow->unlink($user, $user->currentAccessToken()?->id)) {
            throw new ApiException('not_found', 'This account is not linked to a WorkSuite account.', 404);
        }

        return $this->show($request);
    }
}
