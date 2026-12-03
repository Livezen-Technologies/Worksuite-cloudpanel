<?php

namespace App\Devops\Ai;

use App\Models\EnterpriseDeployment;
use App\Models\EnvVar;
use App\Models\Secret;

/**
 * DEVOPS phase 1b / UAI: takes secrets out of text before it reaches a model (owner decision D4, spec §20).
 *
 * 1. Known values first: the panel knows its secrets — env vars marked secret (or named like one), stored
 *    secrets, enterprise callback secrets and its own keys — so those values are replaced exactly, by name:
 *    `[redacted:DB_PASSWORD]`. Scoped to one organisation for a customer's assistant, to everything for staff.
 * 2. Then patterns: private keys, JWTs, Authorization headers, credentials in URLs, `password=`-style pairs and the
 *    well-known key shapes (Anthropic, OpenAI, GitHub, AWS, Slack, Stripe, Google).
 *
 * Values shorter than 6 characters are not replaced by value (they would blank out ordinary words); the patterns
 * still catch them in `key=value` form.
 */
class Redactor
{
    public const MIN_VALUE = 6;

    private const SECRET_NAME = '/(PASS(WORD)?|PWD|SECRET|TOKEN|API[_-]?KEY|ACCESS[_-]?KEY|PRIVATE[_-]?KEY|CREDENTIAL|DSN|AUTH)/i';

    /** @var array<string, array<string,string>> cache: scope => value => label */
    private array $known = [];

    public function redact(string $text, ?string $organizationId = null): string
    {
        if ($text === '') {
            return $text;
        }
        foreach ($this->knownValues($organizationId) as $value => $label) {
            if (str_contains($text, $value)) {
                $text = str_replace($value, "[redacted:{$label}]", $text);
            }
        }

        return $this->patterns($text);
    }

    /** Recursively redacts every string in an array (keys are kept). */
    public function redactArray(array $data, ?string $organizationId = null): array
    {
        array_walk_recursive($data, function (&$v) use ($organizationId) {
            if (is_string($v)) {
                $v = $this->redact($v, $organizationId);
            }
        });

        return $data;
    }

    public function patterns(string $text): string
    {
        $rules = [
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(-----END [A-Z0-9 ]*PRIVATE KEY-----|$)/s' => '[redacted:private-key]',
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/' => '[redacted:jwt]',
            '/\b(Authorization|Proxy-Authorization)(\s*[:=]\s*)(Bearer|Basic|Token|Digest)?\s*[^\s"\',;]+/i' => '$1$2[redacted]',
            '/\b(Bearer)\s+[A-Za-z0-9._~+\/=-]{12,}/' => '$1 [redacted]',
            '#\b([a-z][a-z0-9+.-]*://)([^:/@\s]+):(?!\[redacted)([^@\s/]+)@#i' => '$1$2:[redacted]@',
            '/\bsk-ant-[A-Za-z0-9_-]{16,}/' => '[redacted:anthropic-key]',
            '/\bsk-(proj-)?[A-Za-z0-9_-]{20,}/' => '[redacted:api-key]',
            '/\bgh[pousr]_[A-Za-z0-9]{30,}/' => '[redacted:github-token]',
            '/\bgithub_pat_[A-Za-z0-9_]{30,}/' => '[redacted:github-token]',
            '/\b(AKIA|ASIA)[0-9A-Z]{16}\b/' => '[redacted:aws-key]',
            '/\bxox[abprs]-[A-Za-z0-9-]{10,}/' => '[redacted:slack-token]',
            '/\b(sk|rk|pk)_(live|test)_[A-Za-z0-9]{16,}/' => '[redacted:stripe-key]',
            '/\bAIza[0-9A-Za-z_-]{35}\b/' => '[redacted:google-key]',
            // key=value / key: value / "key":"value" for secret-looking names.
            '/(["\']?)\b([A-Za-z0-9_.-]*(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|credentials?)[A-Za-z0-9_.-]*)\1(\s*[:=]\s*)(["\']?)(?!\[redacted)[^\s"\',;&}]{1,}\4/i' => '$1$2$1$3$4[redacted]$4',
        ];
        foreach ($rules as $re => $to) {
            $text = (string) preg_replace($re, $to, $text);
        }

        return $text;
    }

    /** @return array<string,string> value => label, longest first */
    private function knownValues(?string $org): array
    {
        $scope = $org ?? '*';
        if (isset($this->known[$scope])) {
            return $this->known[$scope];
        }
        $out = [];
        $add = function (?string $value, string $label) use (&$out) {
            $value = (string) $value;
            if (strlen($value) >= self::MIN_VALUE && ! isset($out[$value])) {
                $out[$value] = preg_replace('/[^A-Za-z0-9_.-]/', '_', mb_substr($label, 0, 60));
            }
        };

        try {
            $env = EnvVar::allTenants()->when($org, fn ($q) => $q->where('organization_id', $org))->get(['key', 'value', 'secret']);
            foreach ($env as $e) {
                if ($e->secret || preg_match(self::SECRET_NAME, (string) $e->key)) {
                    $add($e->value, (string) $e->key);
                }
            }
            foreach (Secret::allTenants()->when($org, fn ($q) => $q->where('organization_id', $org))->get(['name', 'value']) as $s) {
                $add($s->value, (string) $s->name);
            }
            if ($org === null) {
                foreach (EnterpriseDeployment::query()->whereNotNull('callback_secret')->get(['slug', 'callback_secret']) as $d) {
                    $add($d->callback_secret, 'enterprise_callback_'.$d->slug);
                }
            }
        } catch (\Throwable $e) {
            report($e);   // an undecryptable row must not stop redaction of the rest
        }
        foreach (['app.key' => 'APP_KEY', 'platform.ai.api_key' => 'ANTHROPIC_API_KEY', 'devops.monitor_secret' => 'DEVOPS_MONITOR_SECRET',
            'database.connections.pgsql.password' => 'DB_PASSWORD', 'database.connections.mysql.password' => 'DB_PASSWORD'] as $key => $label) {
            $add(is_string(config($key)) ? config($key) : null, $label);
        }

        uksort($out, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $this->known[$scope] = $out;
    }
}
