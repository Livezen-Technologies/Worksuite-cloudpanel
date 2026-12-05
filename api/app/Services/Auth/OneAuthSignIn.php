<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "Sign in with WorkSuite" through OneAuth (WorkSuite ID, issuer https://auth.worksuitecloud.com, the bare host) for
 * every panel account, behind ONEAUTH_SIGNIN_ENABLED (off by default).
 *
 * Authorization code + PKCE S256 with a one-time state and nonce. The id_token is verified against the issuer's JWKS
 * (RS256), with `iss`, `aud` (the client id), `exp`/`nbf` and the nonce. Linking:
 *  1. a OneAuth subject already linked to a panel account signs in to that account;
 *  2. otherwise an account whose e-mail equals the id_token's e-mail, and only when `email_verified` is true, is
 *     linked to the subject (an account already linked to another subject is refused);
 *  3. otherwise the sign-in is refused. No account is ever created here.
 */
class OneAuthSignIn
{
    public const KEY = 'oneauth';

    public const LABEL = 'WorkSuite account';

    /** OneAuth's directory look-up wants this scope on the caller's token (D17). */
    public const DIRECTORY_SCOPE = 'wsc_orgs';

    /** The look-up-capable access token of the sign-in this request finished (read once with takeAccessToken()). */
    private ?array $granted = null;

    public function enabled(): bool
    {
        return (bool) config('services.oneauth.enabled') && $this->issuer() !== '' && (string) config('services.oneauth.client_id') !== '';
    }

    public function issuer(): string
    {
        return rtrim((string) config('services.oneauth.issuer'), '/');
    }

    private function guard(): void
    {
        if (! $this->enabled()) {
            throw new ApiException('not_found', 'That sign-in option is not set up.', 404);
        }
    }

    private function discovery(): array
    {
        $iss = $this->issuer();

        return Cache::remember('oneauth:disco:'.md5($iss), 3600, fn () => Http::timeout(8)->acceptJson()->get($iss.'/.well-known/openid-configuration')->throw()->json());
    }

    /** The authorisation URL; state, verifier and nonce are single-use and expire after 10 minutes. */
    public function start(string $redirectUri): string
    {
        $this->guard();
        $state = Str::random(40);
        $verifier = Str::random(64);
        $nonce = Str::random(32);
        Cache::put("sso:state:{$state}", ['key' => self::KEY, 'verifier' => $verifier, 'nonce' => $nonce], now()->addMinutes(10));

        return $this->discovery()['authorization_endpoint'].'?'.http_build_query([
            'client_id' => config('services.oneauth.client_id'), 'redirect_uri' => $redirectUri, 'response_type' => 'code',
            'scope' => config('services.oneauth.scopes', 'openid email profile'), 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]);
    }

    /** Exchanges the code, verifies the id_token and returns the linked (or newly linked) existing account. */
    public function finish(array $st, string $code, string $redirectUri): User
    {
        $this->guard();
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'client_id' => config('services.oneauth.client_id'), 'code_verifier' => $st['verifier']];
        if ((string) config('services.oneauth.client_secret') !== '') {
            $form['client_secret'] = config('services.oneauth.client_secret');
        }
        $tok = Http::asForm()->acceptJson()->timeout(10)->post($this->discovery()['token_endpoint'], $form)->json();
        $claims = $this->verify((string) ($tok['id_token'] ?? ''), (string) ($st['nonce'] ?? ''));
        $user = $this->link((string) $claims['sub'], strtolower(trim((string) ($claims['email'] ?? ''))), filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $this->granted = $this->lookupToken(is_array($tok) ? $tok : []);

        return $user;
    }

    /**
     * The sign-in can call OneAuth's directory look-up: a confidential client (OneAuth refuses public ones) that asks
     * for wsc_orgs. Anything less and the panel keeps no OneAuth token at all.
     */
    public function canLookUp(): bool
    {
        return $this->enabled() && (string) config('services.oneauth.client_secret') !== ''
            && in_array(self::DIRECTORY_SCOPE, preg_split('/\s+/', (string) config('services.oneauth.scopes', '')) ?: [], true);
    }

    /**
     * The access token worth keeping from a token response: only when canLookUp(), the token looks like OneAuth's
     * opaque token, and the granted scope (when OneAuth says) still has wsc_orgs. Never logged.
     *
     * @return array{token: string, expires_at: \Illuminate\Support\Carbon}|null
     */
    private function lookupToken(array $tok): ?array
    {
        $at = $tok['access_token'] ?? null;
        if (! $this->canLookUp() || ! is_string($at) || ! preg_match('/^[A-Za-z0-9_-]{20,200}$/', $at)) {
            return null;
        }
        if (isset($tok['scope']) && ! in_array(self::DIRECTORY_SCOPE, preg_split('/\s+/', (string) $tok['scope']) ?: [], true)) {
            return null;
        }
        $ttl = is_numeric($tok['expires_in'] ?? null) ? (int) $tok['expires_in'] : 3600;

        return ['token' => $at, 'expires_at' => now()->addSeconds(max(60, min($ttl, 86400)))];
    }

    /** The token kept by finish() in this request, once; null when the sign-in may not look people up. */
    public function takeAccessToken(): ?array
    {
        [$t, $this->granted] = [$this->granted, null];

        return $t;
    }

    public function verify(string $idToken, string $nonce): array
    {
        $bad = fn () => new ApiException('unauthenticated', 'The WorkSuite sign-in could not be verified.', 401);
        $claims = $idToken === '' ? null : app(WscStaffSso::class)->signed($idToken, [$this->issuer()]);
        if ($claims === null) {
            throw $bad();
        }
        $now = time();
        if (! in_array((string) config('services.oneauth.client_id'), (array) ($claims['aud'] ?? []), true)
            || ! is_numeric($claims['exp'] ?? null) || $claims['exp'] + 60 < $now
            || (is_numeric($claims['nbf'] ?? null) && $claims['nbf'] - 60 > $now)
            || $nonce === '' || ! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw $bad();
        }

        return $claims;
    }

    /** The linking rules (class comment). */
    public function link(string $sub, string $email, bool $emailVerified): User
    {
        $linked = SsoIdentity::where('provider', self::KEY)->where('subject', $sub)->first();
        if ($linked) {
            $user = User::find($linked->user_id);
            if ($user) {
                return $user;
            }
        }
        if ($email === '' || ! $emailVerified) {
            throw new ApiException('unauthenticated', 'Your WorkSuite account has no verified e-mail address, so it cannot be linked to a panel account. Sign in with your password.', 401);
        }
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            throw new ApiException('unauthenticated', "There is no panel account for {$email}. Sign in with your password or ask for an invitation.", 401);
        }
        $identity = SsoIdentity::firstOrNew(['user_id' => $user->id, 'provider' => self::KEY]);
        if ($identity->subject && $identity->subject !== $sub) {
            throw new ApiException('forbidden', 'This panel account is linked to another WorkSuite account.', 403);
        }
        if ($identity->blocked_at) {
            throw new ApiException('forbidden', 'Signing in with your WorkSuite account is turned off for this account. Sign in with your password and turn it back on under Account > Security.', 403);
        }
        $first = ! $identity->subject;
        $identity->fill(['subject' => $sub, 'email' => $email])->save();
        if ($first) {
            app(\App\Services\AuditLogger::class)->log('auth.oneauth_linked', 'users', $user->id, ['sub' => $sub, 'by' => 'verified_email'], $user->current_organization_id, $user->id);
        }

        return $user;
    }
}
