<?php

namespace App\Services\Auth\OneAuth;

use App\Models\Membership;
use App\Models\OneAuthIdentityLink;
use App\Models\User;
use App\Services\Auth\OidcTokens;
use App\Services\Auth\WscStaffSso;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sign in with WorkSuite (docs/oneauth.md): the settings, the policy and the OpenID Connect half (authorize URL with
 * PKCE S256, the code exchange as a confidential client, id_token and logout_token checks). The application half
 * (browser binding, flows, links, sessions) is OneAuthFlow. Mirrors WorkSuite core's CloudTrust / CloudOidc.
 *
 * Nothing trusts userinfo: every decision is taken on the verified id_token (RS256 against the issuer's JWKS; iss,
 * aud and azp, exp, iat, nonce, sub). `https://account.worksuitecloud.com/oauth` and `https://auth.worksuitecloud.com`
 * are one OneAuth: links are stored under the canonical (account) issuer, so a link made under either counts for both.
 *
 * This is a separate OneAuth client from the staff audience (WscStaffSso, `staff-panel`), which keeps its own
 * settings (WSC_*), provisioning and launcher sign-in unchanged.
 */
class OneAuth
{
    public const KEY = 'oneauth';

    public const LABEL = 'WorkSuite';

    public const POLICIES = WscStaffSso::POLICIES;

    public const LOGOUT_EVENT = WscStaffSso::LOGOUT_EVENT;

    /** Clock leeway (seconds) and the oldest `iat` a sign-in id_token may carry. */
    public const LEEWAY = 60;

    public const MAX_AGE = 600;

    public function __construct(private OidcTokens $tokens) {}

    private function cfg(string $key): mixed
    {
        return config('services.oneauth.'.$key);
    }

    /** Issuer, client id and secret are set: back-channel logout works, and the button can be offered. */
    public function ready(): bool
    {
        return $this->issuer() !== '' && (string) $this->cfg('client_id') !== '' && (string) $this->cfg('client_secret') !== '';
    }

    /** The button is offered: ready and the policy in effect is not `local`. */
    public function offered(): bool
    {
        return $this->ready() && $this->policy() !== 'local';
    }

    /** ONEAUTH_POLICY as set; an unknown value is `local` (logged). */
    public function configuredPolicy(): string
    {
        $p = strtolower(trim((string) $this->cfg('policy')));
        if ($p === '') {
            return 'local';
        }
        if (! in_array($p, self::POLICIES, true)) {
            Log::warning('ONEAUTH_POLICY has an unknown value; using local.', ['value' => mb_substr($p, 0, 40)]);

            return 'local';
        }

        return $p;
    }

    /**
     * The policy in effect: `local` while not set up; `oneauth_required` without a usable break-glass account behaves
     * as `oneauth_preferred`, so nobody is locked out when OneAuth cannot be reached (WorkSuite core's rule).
     */
    public function policy(): string
    {
        if (! $this->ready()) {
            return 'local';
        }
        $p = $this->configuredPolicy();

        return $p === 'oneauth_required' && ! $this->breakGlassUsable() ? 'oneauth_preferred' : $p;
    }

    /** @return list<string> the break-glass addresses, lower-cased */
    public function breakGlass(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower((string) $this->cfg('breakglass'))) ?: [] as $e) {
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
                $out[] = $e;
            }
        }

        return array_values(array_unique($out));
    }

    /** Whether at least one break-glass address belongs to a user with an active membership. */
    public function breakGlassUsable(): bool
    {
        $list = $this->breakGlass();
        if ($list === []) {
            return false;
        }
        $ids = User::whereRaw('LOWER(email) IN ('.implode(',', array_fill(0, count($list), '?')).')', $list)->pluck('id');

        return $ids->isNotEmpty() && Membership::allTenants()->whereIn('user_id', $ids)->where('status', 'active')->exists();
    }

    public function isBreakGlass(User $user): bool
    {
        return in_array(strtolower(trim((string) $user->email)), $this->breakGlass(), true);
    }

    /** Whether a password or passkey (or another sign-in app) may sign this person in: only oneauth_required refuses. */
    public function allowsLocal(User $user): bool
    {
        return $this->policy() !== 'oneauth_required' || $this->isBreakGlass($user);
    }

    /** OneAuth's own second factor counts as the panel's: the setting is on and the id_token's `amr` has `mfa`. */
    public function trustsIdpMfa(array $claims): bool
    {
        return (bool) $this->cfg('trust_idp_mfa') && is_array($claims['amr'] ?? null) && in_array('mfa', array_map('strval', $claims['amr']), true);
    }

    public function issuer(): string
    {
        return rtrim(trim((string) $this->cfg('issuer')), '/');
    }

    /** Issuers whose tokens are accepted: the configured one, plus ONEAUTH_ACCEPTED_ISSUERS (default: both WorkSuite issuers). */
    public function acceptedIssuers(): array
    {
        $own = $this->issuer();
        $raw = trim((string) $this->cfg('accepted_issuers'));
        $list = $raw !== ''
            ? array_map(fn ($i) => rtrim(trim($i), '/'), explode(',', $raw))
            : (in_array($own, [WscStaffSso::ISSUER_ACCOUNT, WscStaffSso::ISSUER_AUTH], true) ? [WscStaffSso::ISSUER_ACCOUNT, WscStaffSso::ISSUER_AUTH] : []);

        return array_values(array_unique(array_filter([$own, ...$list])));
    }

    /** The issuer a link is stored under: both WorkSuite addresses are one identity (the account issuer). */
    public function canonical(string $iss): string
    {
        $iss = rtrim($iss, '/');
        $ws = [WscStaffSso::ISSUER_ACCOUNT, WscStaffSso::ISSUER_AUTH];

        return in_array($iss, $ws, true) && array_intersect($ws, $this->acceptedIssuers()) === $ws ? WscStaffSso::ISSUER_ACCOUNT : $iss;
    }

    /** @return list<string> the canonical issuers whose links count here */
    public function linkIssuers(): array
    {
        return array_values(array_unique(array_map(fn ($i) => $this->canonical($i), $this->acceptedIssuers())));
    }

    /**
     * The panel user linked to a OneAuth subject (under any issuer that counts here), or null. Used by the API gateway
     * for `sub_type: user`: nobody is created or linked by this lookup.
     */
    public function userForSubject(string $sub): ?User
    {
        if ($sub === '' || strlen($sub) > 190) {
            return null;
        }
        $uid = OneAuthIdentityLink::where('subject', $sub)->whereIn('issuer', $this->linkIssuers())->orderBy('linked_at')->value('user_id');

        return $uid ? User::find($uid) : null;
    }

    public function linkOf(User $user): ?OneAuthIdentityLink
    {
        return OneAuthIdentityLink::where('user_id', $user->id)->first();
    }

    public function redirectUri(): string
    {
        return (string) ($this->cfg('redirect_uri') ?: rtrim((string) (config('platform.panel_url') ?: config('app.url')), '/').'/auth/oneauth/callback');
    }

    public function secureCookies(): bool
    {
        return str_starts_with($this->redirectUri(), 'https://');
    }

    // ── Protocol ────────────────────────────────────────────────────────────

    public function authorizeUrl(string $state, string $nonce, string $verifier, ?string $prompt = null): string
    {
        $d = $this->tokens->discovery($this->issuer());
        $endpoint = (string) ($d['authorization_endpoint'] ?? '');
        if (! str_starts_with($endpoint, 'https://') && ! app()->environment('local', 'testing')) {
            throw new OneAuthError('discovery');
        }

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query(array_filter([
            'client_id' => $this->cfg('client_id'), 'redirect_uri' => $this->redirectUri(), 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => OidcTokens::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
            'prompt' => in_array($prompt, ['login', 'select_account'], true) ? $prompt : null,
        ]));
    }

    /** Exchanges the code (client_secret_basic) at the flow issuer's token endpoint and returns the verified id_token claims. */
    public function exchange(string $flowIssuer, string $code, string $verifier, string $nonce): array
    {
        $d = $this->tokens->discovery($flowIssuer);
        try {
            $tok = Http::asForm()->acceptJson()->timeout(10)
                ->withBasicAuth(rawurlencode((string) $this->cfg('client_id')), rawurlencode((string) $this->cfg('client_secret')))
                ->post((string) ($d['token_endpoint'] ?? ''), [
                    'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri(), 'code_verifier' => $verifier,
                ])->json();
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new OneAuthError('unavailable');
        }
        $idToken = is_array($tok) ? ($tok['id_token'] ?? null) : null;
        if (! is_string($idToken) || $idToken === '' || strlen($idToken) > 16384) {
            throw new OneAuthError('token_refused');
        }

        return $this->verifyIdToken($idToken, $flowIssuer, $nonce);
    }

    /** RS256 against the issuer's JWKS; iss = the flow's issuer, aud (and azp), exp, iat, nonce, sub. */
    public function verifyIdToken(string $jwt, string $issuer, string $nonce): array
    {
        $c = $this->tokens->signed($jwt, [$issuer]);
        if ($c === null) {
            throw new OneAuthError('bad_signature');
        }
        $now = time();
        $clientId = (string) $this->cfg('client_id');
        $aud = (array) ($c['aud'] ?? []);
        if (! in_array($clientId, $aud, true) || (count($aud) > 1 && ($c['azp'] ?? null) !== $clientId)) {
            throw new OneAuthError('wrong_audience');
        }
        if (! is_numeric($c['exp'] ?? null) || (int) $c['exp'] + self::LEEWAY < $now) {
            throw new OneAuthError('expired');
        }
        if (! is_numeric($c['iat'] ?? null) || (int) $c['iat'] > $now + self::LEEWAY || (int) $c['iat'] < $now - self::MAX_AGE - self::LEEWAY) {
            throw new OneAuthError('stale');
        }
        if ($nonce === '' || ! hash_equals($nonce, (string) ($c['nonce'] ?? ''))) {
            throw new OneAuthError('bad_nonce');
        }
        if (! is_string($c['sub'] ?? null) || $c['sub'] === '' || strlen($c['sub']) > 190) {
            throw new OneAuthError('no_subject');
        }

        return $c;
    }

    /**
     * OIDC Back-Channel Logout 1.0: the logout token's claims when it is good (an accepted iss, signature, aud,
     * iat within 5 minutes, exp, the logout event, no nonce, sub or sid, a jti not seen before); else null.
     */
    public function verifyLogoutToken(string $jwt): ?array
    {
        if (! $this->ready() || $jwt === '' || strlen($jwt) > 16384) {
            return null;
        }
        $c = $this->tokens->signed($jwt, $this->acceptedIssuers());
        $now = time();
        if ($c === null
            || ! in_array((string) $this->cfg('client_id'), (array) ($c['aud'] ?? []), true)
            || ! is_numeric($c['iat'] ?? null) || abs($now - (int) $c['iat']) > 300
            || (array_key_exists('exp', $c) && (! is_numeric($c['exp']) || $c['exp'] < $now))
            || ! is_array($c['events'] ?? null) || ! array_key_exists(self::LOGOUT_EVENT, $c['events'])
            || array_key_exists('nonce', $c)) {
            return null;
        }
        $sub = is_string($c['sub'] ?? null) ? $c['sub'] : '';
        $sid = is_string($c['sid'] ?? null) ? $c['sid'] : '';
        $jti = is_string($c['jti'] ?? null) ? $c['jti'] : '';
        if (($sub === '' && $sid === '') || $jti === '' || strlen($jti) > 200 || strlen($sid) > 255 || strlen($sub) > 190) {
            return null;
        }
        $ttl = max(600, is_numeric($c['exp'] ?? null) ? (int) $c['exp'] - $now : 0);
        if (! Cache::add('oneauth_bcl:jti:'.hash('sha256', $c['iss'].'|'.$jti), 1, $ttl)) {
            return null;
        }

        return ['iss' => (string) $c['iss'], 'sub' => $sub, 'sid' => $sid];
    }
}
