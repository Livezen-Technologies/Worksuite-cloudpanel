<?php

namespace App\Services\Launcher;

use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The launcher's per-person feed for customer sessions: WorkSuite Account `GET /api/v1/me/apps`, called server-side
 * with the session's OneAuth access token (the one OneAuthSignIn keeps for directory look-ups, encrypted on the
 * access token row), mapped to the WorkSuite UI registry shape. Customers never read the anonymous staff feed, and the
 * OneAuth token never reaches the browser. A refused token is reported (status "refused"); scopes are never widened.
 */
class WorkSuiteAppsFeed
{
    public const ME_APPS_URL = 'https://account.worksuitecloud.com/api/v1/me/apps';

    /** @return array{status: string, apps: list<array<string, mixed>>} status: ok | no_token | refused | unavailable */
    public function forUser(User $user): array
    {
        $token = $user->currentAccessToken();
        if (! $token instanceof AccessToken || ! $token->oneauth_access_token || ! $token->oneauth_token_expires_at || $token->oneauth_token_expires_at->isPast()) {
            return ['status' => 'no_token', 'apps' => []];
        }
        try {
            $res = Http::withToken((string) $token->oneauth_access_token)->acceptJson()->timeout(8)->get(self::ME_APPS_URL);
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'apps' => []];
        }
        if (in_array($res->status(), [401, 403], true)) {
            Log::warning('WorkSuite Account me/apps refused the panel session token', ['status' => $res->status()]);

            return ['status' => 'refused', 'apps' => []];
        }
        if (! $res->successful() || ! is_array($res->json())) {
            return ['status' => 'unavailable', 'apps' => []];
        }

        return ['status' => 'ok', 'apps' => self::map($res->json())];
    }

    /** `{audience, mine, available}` → registry apps: `mine` open, `available` to subscribe; https URLs only. */
    public static function map(array $j): array
    {
        $out = [];
        foreach (['mine' => 'open', 'available' => 'subscribe'] as $key => $access) {
            foreach ((array) ($j[$key] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $id = (string) ($row['id'] ?? $row['slug'] ?? $row['key'] ?? '');
                $name = (string) ($row['name'] ?? $row['title'] ?? '');
                $url = (string) ($row['url'] ?? $row['launch_url'] ?? $row['href'] ?? $row['home'] ?? '');
                if ($id === '' || $name === '' || ! str_starts_with($url, 'https://') || isset($out[$id])) {
                    continue;
                }
                $out[$id] = array_filter([
                    'id' => $id, 'name' => $name, 'url' => $url,
                    'access' => is_string($row['access'] ?? null) ? $row['access'] : $access,
                    'description' => is_string($row['description'] ?? null) ? $row['description'] : null,
                    'icon' => is_string($row['icon'] ?? null) ? $row['icon'] : null,
                    'category' => is_string($row['category'] ?? null) ? $row['category'] : null,
                    'group' => is_string($row['group'] ?? null) ? $row['group'] : null,
                ], fn ($v) => $v !== null);
            }
        }

        return array_values($out);
    }
}
