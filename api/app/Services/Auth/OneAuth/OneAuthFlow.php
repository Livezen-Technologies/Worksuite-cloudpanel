<?php

namespace App\Services\Auth\OneAuth;

use App\Models\AccessToken;
use App\Models\Membership;
use App\Models\OneAuthIdentityLink;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\OidcTokens;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The application half of Sign in with WorkSuite (docs/oneauth.md), after WorkSuite core's CloudFlow.
 *
 * THE BROWSER BINDING. Panel sessions are bearer tokens, so the flow lives in an HttpOnly, SameSite=Lax cookie
 * (`cp_oneauth`, path /api/v1/auth/oneauth) holding a random value whose hash is on every flow, pending link and
 * second-factor ticket. A state, pending token or ticket taken from one browser is useless in another.
 *
 * THE STATE. Only its SHA-256 is stored; the nonce and the PKCE verifier are HMACs of the state under the app key, so
 * the table holds nothing that could be presented. Ten minutes, single use (an atomic `used_at`).
 *
 * THE LINKING RULES (never a silent merge, nobody created):
 *   - (issuer, subject) linked                       → that user (then the access and second-factor checks)
 *   - not linked; verified email of exactly one unlinked user → pending link, NOT signed in: the person confirms
 *     with that account's current password (and code) or passkey once, in this browser, within 10 minutes
 *   - email unverified, no such user, user linked to another identity → refused
 *   - signed in and "Link WorkSuite account"         → linked when OneAuth's verified email is the account's own
 */
class OneAuthFlow
{
    public const COOKIE = 'cp_oneauth';

    public const COOKIE_PATH = '/api/v1/auth/oneauth';

    public const FLOW_TTL = 600;

    public const PENDING_TTL = 600;

    public const TICKET_TTL = 300;

    public function __construct(private OneAuth $oneauth, private AuditLogger $audit) {}

    // ── The browser binding ─────────────────────────────────────────────────

    public function browserFrom(Request $request): string
    {
        $v = (string) $request->cookies->get(self::COOKIE, '');

        return preg_match('/^[A-Za-z0-9_-]{32,64}$/', $v) ? $v : '';
    }

    public function newBrowser(): string
    {
        return OidcTokens::b64url(random_bytes(32));
    }

    public function cookie(string $browser): Cookie
    {
        return Cookie::create(self::COOKIE, $browser, now()->addHour(), self::COOKIE_PATH, null, $this->oneauth->secureCookies(), true, false, Cookie::SAMESITE_LAX);
    }

    private static function hash(string $v): string
    {
        return hash('sha256', $v);
    }

    /** [nonce, PKCE verifier] for a state: HMACs under the app key, never stored. */
    private function secrets(string $state): array
    {
        $key = (string) config('app.key');

        return [
            OidcTokens::b64url(hash_hmac('sha256', 'oneauth-nonce|'.$state, $key, true)),
            OidcTokens::b64url(hash_hmac('sha256', 'oneauth-pkce|'.$state, $key, true)), // 43 characters (RFC 7636)
        ];
    }

    // ── The started flow ────────────────────────────────────────────────────

    /** Stores a new flow (`signin` or `link`) and returns OneAuth's authorize URL. */
    public function start(string $mode, ?User $user, string $browser, ?string $prompt = null, ?string $returnTo = null): string
    {
        $state = OidcTokens::b64url(random_bytes(32));
        [$nonce, $verifier] = $this->secrets($state);
        // The URL first: a discovery failure leaves no row behind.
        $url = $this->oneauth->authorizeUrl($state, $nonce, $verifier, $mode === 'link' ? 'login' : $prompt);
        DB::table('oneauth_flows')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('oneauth_flows')->insert([
            'id' => (string) Str::uuid(), 'state_hash' => self::hash($state), 'browser_hash' => self::hash($browser),
            'issuer' => $this->oneauth->issuer(), 'mode' => $mode === 'link' ? 'link' : 'signin', 'user_id' => $mode === 'link' ? $user?->id : null,
            'return_to' => $returnTo, 'expires_at' => now()->addSeconds(self::FLOW_TTL), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $url;
    }

    /**
     * The flow this callback belongs to, spent so it is never used twice, with its nonce and verifier.
     *
     * @return array{id:string, issuer:string, mode:string, user_id:?string, return_to:?string, nonce:string, verifier:string}
     */
    public function consume(string $state, string $browser, ?string $iss): array
    {
        if ($state === '' || $browser === '' || strlen($state) > 100) {
            throw new OneAuthError('bad_state');
        }
        $row = DB::table('oneauth_flows')->where('state_hash', self::hash($state))->first();
        if (! $row || $row->used_at !== null || now()->greaterThan($row->expires_at) || ! hash_equals((string) $row->browser_hash, self::hash($browser))) {
            throw new OneAuthError('bad_state');
        }
        // RFC 9207: when the authorization response names its issuer, it is the flow's.
        if ($iss !== null && $iss !== '' && rtrim($iss, '/') !== rtrim((string) $row->issuer, '/')) {
            throw new OneAuthError('wrong_issuer');
        }
        if (DB::table('oneauth_flows')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]) !== 1) {
            throw new OneAuthError('bad_state');
        }
        if (! in_array(rtrim((string) $row->issuer, '/'), $this->oneauth->acceptedIssuers(), true)) {
            throw new OneAuthError('wrong_issuer'); // started under an issuer that is no longer accepted
        }
        [$nonce, $verifier] = $this->secrets($state);

        return ['id' => $row->id, 'issuer' => (string) $row->issuer, 'mode' => (string) $row->mode, 'user_id' => $row->user_id, 'return_to' => $row->return_to, 'nonce' => $nonce, 'verifier' => $verifier];
    }

    // ── Linking decisions ───────────────────────────────────────────────────

    public function linkedUser(string $iss, string $sub): ?User
    {
        $uid = OneAuthIdentityLink::where('issuer', $this->oneauth->canonical($iss))->where('subject', $sub)->value('user_id');

        return $uid ? User::find($uid) : null;
    }

    private static function verified(array $c): bool
    {
        return ($c['email_verified'] ?? null) === true || ($c['email_verified'] ?? null) === 'true';
    }

    /**
     * What a sign-in callback does with verified claims.
     *
     * @return array{action:'signin', user:User}|array{action:'pending', user:User, email:string}|array{action:'refuse', reason:string}
     */
    public function decide(array $c, string $iss): array
    {
        if ($user = $this->linkedUser($iss, (string) $c['sub'])) {
            return ['action' => 'signin', 'user' => $user];
        }
        $email = strtolower(trim((string) ($c['email'] ?? '')));
        if (! self::verified($c) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['action' => 'refuse', 'reason' => 'email_unverified'];
        }
        $matches = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        if ($matches->count() !== 1 || $matches[0]->wsc_disabled_at) {
            return ['action' => 'refuse', 'reason' => 'no_account'];
        }
        if (OneAuthIdentityLink::where('user_id', $matches[0]->id)->exists()) {
            return ['action' => 'refuse', 'reason' => 'linked_elsewhere'];
        }

        return ['action' => 'pending', 'user' => $matches[0], 'email' => $email];
    }

    /** Link mode: the signed-in person's own account, when OneAuth's verified email is the account's. */
    public function linkOwn(User $user, array $c, string $iss): void
    {
        if (! self::verified($c)) {
            throw new OneAuthError('email_unverified');
        }
        if (strtolower(trim((string) ($c['email'] ?? ''))) !== strtolower(trim((string) $user->email))) {
            throw new OneAuthError('email_mismatch');
        }
        $this->createLink($user, $iss, (string) $c['sub'], (string) $c['email'], 'own');
    }

    /** One link per identity and per user, both ways (the unique indexes back the checks up under races). */
    public function createLink(User $user, string $iss, string $sub, string $email, string $how): OneAuthIdentityLink
    {
        $issuer = $this->oneauth->canonical($iss);
        try {
            $link = DB::transaction(function () use ($user, $issuer, $sub, $email, $how) {
                $bySub = OneAuthIdentityLink::where('issuer', $issuer)->where('subject', $sub)->lockForUpdate()->first();
                if ($bySub) {
                    return $bySub->user_id === $user->id ? $bySub : throw new OneAuthError('identity_taken');
                }
                if (OneAuthIdentityLink::where('user_id', $user->id)->lockForUpdate()->exists()) {
                    throw new OneAuthError('linked_elsewhere');
                }

                return OneAuthIdentityLink::create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => $sub, 'email_at_link' => strtolower(trim($email)) ?: null, 'linked_via' => $how, 'linked_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new OneAuthError('identity_taken');
        }
        if ($link->wasRecentlyCreated) {
            $this->audit->log('auth.oneauth_linked', 'users', $user->id, ['issuer' => $issuer, 'subject' => $sub, 'how' => $how], $user->current_organization_id, $user->id, $user->email);
        }

        return $link;
    }

    /** Removes the person's link and ends the other sessions opened through it; the current session stays. */
    public function unlink(User $user, ?string $keepTokenId = null): bool
    {
        $link = OneAuthIdentityLink::where('user_id', $user->id)->first();
        if (! $link) {
            return false;
        }
        $link->delete();
        AccessToken::query()->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->where('oneauth_session', true)
            ->when($keepTokenId, fn ($q) => $q->where('id', '!=', $keepTokenId))->delete();
        $this->audit->log('auth.oneauth_unlinked', 'users', $user->id, ['issuer' => $link->issuer, 'subject' => $link->subject], $user->current_organization_id, $user->id, $user->email);

        return true;
    }

    // ── The pending link (first sign-in) ────────────────────────────────────

    /** Remembers a verified identity for this browser; returns the one-time token the SPA sends back with the proof. */
    public function createPending(string $browser, array $c, string $iss, User $user, string $email): string
    {
        $token = OidcTokens::b64url(random_bytes(32));
        DB::table('oneauth_pending_links')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('oneauth_pending_links')->where('browser_hash', self::hash($browser))->delete(); // one per browser
        DB::table('oneauth_pending_links')->insert([
            'id' => (string) Str::uuid(), 'token_hash' => self::hash($token), 'browser_hash' => self::hash($browser),
            'issuer' => $iss, 'subject' => (string) $c['sub'], 'email' => $email,
            'org_id' => is_string($c['org_id'] ?? null) ? mb_substr($c['org_id'], 0, 64) : null,
            'sid' => is_string($c['sid'] ?? null) ? mb_substr($c['sid'], 0, 255) : null,
            'idp_mfa' => $this->oneauth->trustsIdpMfa($c), 'user_id' => $user->id,
            'expires_at' => now()->addSeconds(self::PENDING_TTL), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $token;
    }

    /** The open pending link for this token in this browser (not yet spent), or null. */
    public function pending(string $token, string $browser): ?object
    {
        if ($token === '' || $browser === '' || strlen($token) > 100) {
            return null;
        }
        $row = DB::table('oneauth_pending_links')->where('token_hash', self::hash($token))->first();
        if (! $row || $row->used_at !== null || now()->greaterThan($row->expires_at) || ! hash_equals((string) $row->browser_hash, self::hash($browser))) {
            return null;
        }

        return $row;
    }

    public function spendPending(object $row): bool
    {
        return DB::table('oneauth_pending_links')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]) === 1;
    }

    // ── Second-factor tickets ───────────────────────────────────────────────

    /** A 5-minute ticket for the second step, bound to this browser; holds the session context. */
    public function ticket(string $browser, User $user, array $ctx): string
    {
        $t = Str::random(40);
        Cache::put('oneauth:ticket:'.self::hash($t), ['user' => $user->id, 'browser' => self::hash($browser), 'ctx' => $ctx], now()->addSeconds(self::TICKET_TTL));

        return $t;
    }

    /** @return array{user:User, ctx:array}|null */
    public function readTicket(string $ticket, string $browser): ?array
    {
        $held = $ticket !== '' && $browser !== '' ? Cache::get('oneauth:ticket:'.self::hash($ticket)) : null;
        if (! is_array($held) || ! hash_equals((string) $held['browser'], self::hash($browser)) || ! ($user = User::find($held['user']))) {
            return null;
        }

        return ['user' => $user, 'ctx' => (array) $held['ctx']];
    }

    public function forgetTicket(string $ticket): void
    {
        Cache::forget('oneauth:ticket:'.self::hash($ticket));
    }

    // ── Access ──────────────────────────────────────────────────────────────

    /** Platform staff: an active membership whose role is a platform role. */
    public function staffMembership(User $user): ?Membership
    {
        $platform = DB::table('roles')->where('scope', 'platform')->pluck('name')->all();

        return Membership::allTenants()->where('user_id', $user->id)->where('status', 'active')->whereIn('role', $platform)->orderBy('created_at')->first();
    }

    /**
     * Which organisation this OneAuth sign-in opens, or OneAuthError('no_access'). Staff: their staff membership,
     * whatever `org_id` says (staff are never created here). Customers: the panel organisation mapped to the
     * id_token's `org_id` (organizations.oneauth_org_id), where they are a member; an open invitation there is
     * accepted by this sign-in. No `org_id`, an unmapped one, or no membership: no access.
     */
    public function admit(User $user, ?string $orgId): string
    {
        if ($user->wsc_disabled_at) {
            throw new OneAuthError('no_access');
        }
        if ($staff = $this->staffMembership($user)) {
            $current = $user->current_organization_id && $user->membership() ? $user->current_organization_id : $staff->organization_id;

            return (string) $current;
        }
        $org = $orgId !== null && $orgId !== '' ? Organization::where('oneauth_org_id', $orgId)->first() : null;
        $m = $org ? Membership::allTenants()->where('organization_id', $org->id)->where('user_id', $user->id)->first() : null;
        if (! $m || ! in_array($m->status, ['active', 'invited'], true)) {
            throw new OneAuthError('no_access');
        }
        if ($m->status === 'invited') {
            $m->forceFill(['status' => 'active', 'invite_token_hash' => null])->save();
            $this->audit->log('members.invite_accepted', 'memberships', $m->id, ['via' => 'oneauth'], $org->id, $user->id, $user->email);
        }

        return (string) $org->id;
    }

    public function touch(User $user): void
    {
        OneAuthIdentityLink::where('user_id', $user->id)->update(['last_login_at' => now()]);
    }

    // ── Back-channel logout ─────────────────────────────────────────────────

    /** Ends the sessions a verified logout token names: by sid (and subject when sent), else every OneAuth session of the subject. */
    public function logout(array $c): int
    {
        $q = AccessToken::query()->where('oneauth_session', true);
        if ($c['sid'] !== '') {
            $q->where('oneauth_sid', $c['sid']);
        }
        if ($c['sub'] !== '') {
            $q->where('oneauth_subject', $c['sub']);
        }
        $uids = (clone $q)->pluck('tokenable_id')->unique()->values();
        $ended = $q->delete();
        $uid = $uids->first();
        $this->audit->log('auth.oneauth_backchannel_logout', 'users', $uid, ['sub' => $c['sub'] ?: null, 'by' => $c['sid'] !== '' ? 'sid' : 'sub', 'sessions_ended' => $ended, 'iss' => $c['iss']],
            $uid ? User::find($uid)?->current_organization_id : null);

        return $ended;
    }
}
