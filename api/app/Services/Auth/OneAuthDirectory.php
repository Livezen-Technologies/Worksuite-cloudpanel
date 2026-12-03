<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\AccessToken;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The invite wizard's Identity step (docs/iam/PLAN.md D17, D25): is this exact address an account in this
 * organization's WorkSuite (OneAuth) directory?
 *
 * Least privilege: the panel calls OneAuth's `POST /api/v1/directory/lookup` with the signed-in admin's **own**
 * OneAuth access token, kept (encrypted) on the panel session their "WorkSuite account" sign-in made, and sends the
 * organization's OneAuth id as `tenant_id` (D25). The panel holds no service credential, so it can never look up
 * more than the person could look up themselves; OneAuth checks they are an active owner or admin of that
 * organization, rate-limits, delays and audits on its side too.
 *
 * Every state where that cannot happen answers `available: false` with a reason and a message, and the wizard keeps
 * the plain "invite by e-mail" path. The address is never logged: the audit entry keeps an HMAC.
 */
class OneAuthDirectory
{
    private const WINDOW = 600;

    public function __construct(private OneAuthSignIn $signIn, private AuditLogger $audit) {}

    /** Why the look-up can't run for this person and organization right now, or null when it can. */
    public function unavailable(User $user, ?Organization $org): ?array
    {
        $token = $user->currentAccessToken();

        return match (true) {
            ! config('services.oneauth.directory_lookup') => self::no('off', 'Looking people up in WorkSuite is switched off on this panel.'),
            ! $this->signIn->canLookUp() => self::no('not_configured', 'This panel’s WorkSuite sign-in is not set up to look people up yet.'),
            ! $org || ! $org->oneauth_org_id => self::no('no_org_link', 'This organisation is not linked to a WorkSuite organisation yet. Platform support can link it.'),
            ! $token instanceof AccessToken || ! $token->oneauth_access_token || ! $token->oneauth_token_expires_at || $token->oneauth_token_expires_at->isPast()
                => self::no('signin_required', 'Sign in with your WorkSuite account to look people up.'),
            default => null,
        };
    }

    public function status(User $user, ?Organization $org): array
    {
        return $this->unavailable($user, $org) ?? ['available' => true];
    }

    /**
     * One exact-address look-up. Already a member or invited here → said at once, without asking OneAuth.
     *
     * @return array{available: bool, reason?: string, message?: string, match?: bool, user?: array{name: string}|null, existing?: string|null}
     */
    public function lookup(User $user, ?Organization $org, string $email): array
    {
        $email = strtolower(trim($email));
        $this->budget($user, $org);

        $existing = Membership::query()->whereHas('user', fn ($q) => $q->whereRaw('LOWER(email) = ?', [$email]))->first();
        if ($existing) {
            $state = $existing->invite_token_hash ? 'invited' : 'member';
            $this->record($email, $state, $org);

            return ['available' => true, 'match' => false, 'user' => null, 'existing' => $state];
        }
        if ($no = $this->unavailable($user, $org)) {
            return $no;
        }

        /** @var AccessToken $session */
        $session = $user->currentAccessToken();
        try {
            $res = Http::withToken((string) $session->oneauth_access_token)->acceptJson()->timeout(8)
                ->post((string) config('services.oneauth.directory_url'), ['email' => $email, 'tenant_id' => (string) $org->oneauth_org_id]);
        } catch (ConnectionException) {
            $this->record($email, 'error', $org);

            return self::no('unreachable', 'WorkSuite could not be reached. You can still invite by e-mail.');
        }

        $status = $res->status();
        if ($status === 200 && is_bool($res->json('match'))) {
            $match = $res->json('match') === true;
            $this->record($email, $match ? 'match' : 'no_match', $org);

            return ['available' => true, 'match' => $match, 'user' => $match ? ['name' => mb_substr((string) $res->json('user.name'), 0, 120)] : null, 'existing' => null];
        }
        if ($status === 429) {
            $wait = max(1, min(600, (int) ($res->header('Retry-After') ?: 60)));
            $this->record($email, 'rate_limited', $org);
            throw new ApiException('rate_limited', 'WorkSuite has had too many look-ups from you or this organisation. Try again in '.self::minutes($wait).', or invite by e-mail.', 429, [], ['retry_after' => $wait]);
        }
        if ($status === 401) {
            // The OneAuth session behind this token has ended: drop it so the next try asks for a fresh sign-in.
            $session->forceFill(['oneauth_access_token' => null, 'oneauth_token_expires_at' => null])->save();
            $this->record($email, 'signin_expired', $org);

            return self::no('signin_expired', 'Your WorkSuite sign-in has ended. Sign out and sign in again with your WorkSuite account to look people up.');
        }
        if ($status === 403) {
            $code = (string) $res->json('error.code', $res->json('code', ''));
            $this->record($email, 'forbidden', $org, ['code' => mb_substr($code, 0, 40)]);

            return $code === 'NOT_TENANT_ADMIN'
                ? self::no('not_admin', 'Your WorkSuite account is not an owner or admin of the WorkSuite organisation linked to this one, so it cannot look people up there.')
                : self::no('not_allowed', 'WorkSuite does not let this panel sign-in look people up. Platform support needs to check the panel’s WorkSuite app.');
        }
        $this->record($email, $status === 404 ? 'off_upstream' : 'error', $org, ['status' => $status]);

        return $status === 404
            ? self::no('off', 'Looking people up is switched off in WorkSuite.')
            : self::no('unreachable', 'WorkSuite could not answer the look-up. You can still invite by e-mail.');
    }

    /** The panel's own limits (per person, per organisation), below OneAuth's, so people see a panel answer first. */
    private function budget(User $user, ?Organization $org): void
    {
        $keys = ['oneauth-dir:u:'.$user->id => max(1, (int) config('services.oneauth.directory_per_user', 20))];
        if ($org) {
            $keys['oneauth-dir:o:'.$org->id] = max(1, (int) config('services.oneauth.directory_per_org', 100));
        }
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max(1, RateLimiter::availableIn($key));
                throw new ApiException('rate_limited', 'Too many look-ups. Try again in '.self::minutes($wait).', or invite by e-mail.', 429, [], ['retry_after' => $wait]);
            }
        }
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, self::WINDOW);
        }
    }

    /** The address as the audit log keeps it: an HMAC, so two look-ups can be compared without the log holding it. */
    public static function emailRef(string $email): string
    {
        return substr(hash_hmac('sha256', 'directory:'.strtolower(trim($email)), (string) config('app.key')), 0, 32);
    }

    private function record(string $email, string $result, ?Organization $org, array $extra = []): void
    {
        $this->audit->log('users.directory_lookup', 'users', null, ['email_ref' => self::emailRef($email), 'result' => $result, 'tenant_id' => $org?->oneauth_org_id] + $extra);
    }

    private static function no(string $reason, string $message): array
    {
        return ['available' => false, 'reason' => $reason, 'message' => $message.($reason === 'unreachable' ? '' : ' You can still invite by e-mail.')];
    }

    private static function minutes(int $seconds): string
    {
        return $seconds < 90 ? "{$seconds} seconds" : ((int) ceil($seconds / 60)).' minutes';
    }
}
