<?php

namespace App\Services\Finance;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The panel's HTTP client for WorkSuite Finance (C9). Every path is relative to Finance's /v1 (config
 * wsfinance.api_base points at it directly or through the API Manager).
 *
 * Auth: a OneAuth client_credentials token of the panel's service client `worksuite-cloudpanel` with
 * wsc_billing.service, .service_read, .usage and .events (cached until a minute before it expires), or — through the
 * API Manager only — a static `wsk_…` console credential key.
 *
 * Answers are returned, not thrown: callers decide what a 403 PROFILE_NOT_LINKED or a 207 means. A transport failure
 * is FinanceUnavailable.
 */
class FinanceClient
{
    private const TOKEN_CACHE = 'wsfinance:token';

    public function get(string $path, array $query = []): FinanceResponse
    {
        return $this->send('GET', $path, $query, null, null);
    }

    public function post(string $path, array $body, ?string $idempotencyKey = null): FinanceResponse
    {
        return $this->send('POST', $path, [], $body, $idempotencyKey);
    }

    private function send(string $method, string $path, array $query, ?array $body, ?string $idempotencyKey, bool $retried = false): FinanceResponse
    {
        $url = rtrim((string) config('wsfinance.api_base'), '/').'/'.ltrim($path, '/');
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'WorkSuite-CloudPanel'];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $req = Http::withHeaders($headers)->withToken($this->token())->timeout((int) config('wsfinance.timeout', 15))
                ->retry(max(1, (int) config('wsfinance.retries', 2) + 1), 500, fn ($e) => $e instanceof ConnectionException, throw: false);
            /** @var Response $res */
            $res = $method === 'GET' ? $req->get($url, $query) : $req->asJson()->post($url, $body ?? []);
        } catch (ConnectionException $e) {
            throw new FinanceUnavailable('WorkSuite Finance did not answer: '.$e->getMessage());
        }
        // An expired or revoked token: fetch a new one once.
        if ($res->status() === 401 && ! $retried && config('wsfinance.auth.mode') === 'oneauth') {
            Cache::forget(self::TOKEN_CACHE);

            return $this->send($method, $path, $query, $body, $idempotencyKey, true);
        }

        return new FinanceResponse($res->status(), is_array($res->json()) ? $res->json() : [], $res->header('Idempotent-Replayed') === 'true');
    }

    /** The bearer token Finance (or the gateway) accepts. */
    public function token(): string
    {
        $auth = (array) config('wsfinance.auth');
        if (($auth['mode'] ?? 'oneauth') === 'api_key') {
            if (($auth['api_key'] ?? '') === '') {
                throw new FinanceUnavailable('FINANCE_API_KEY is not set.');
            }

            return (string) $auth['api_key'];
        }
        if (($auth['client_secret'] ?? '') === '') {
            throw new FinanceUnavailable('FINANCE_CLIENT_SECRET is not set (the panel\'s OneAuth service client).');
        }
        $cached = Cache::get(self::TOKEN_CACHE);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $form = ['grant_type' => 'client_credentials', 'scope' => (string) $auth['scopes']];
        if (($auth['resource'] ?? '') !== '') {
            $form['resource'] = (string) $auth['resource'];
        }
        try {
            $res = Http::asForm()->withBasicAuth((string) $auth['client_id'], (string) $auth['client_secret'])
                ->timeout((int) config('wsfinance.timeout', 15))->post((string) $auth['token_url'], $form);
        } catch (ConnectionException $e) {
            throw new FinanceUnavailable('OneAuth did not answer the token request: '.$e->getMessage());
        }
        $token = (string) $res->json('access_token', '');
        if (! $res->successful() || $token === '') {
            throw new FinanceUnavailable('OneAuth refused the panel\'s client credentials (HTTP '.$res->status().': '.mb_substr((string) ($res->json('error') ?? ''), 0, 80).').');
        }
        $ttl = max(30, (int) $res->json('expires_in', 300) - 60);
        Cache::put(self::TOKEN_CACHE, $token, $ttl);

        return $token;
    }
}
