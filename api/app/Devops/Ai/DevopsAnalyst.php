<?php

namespace App\Devops\Ai;

use App\Contracts\ChatModel;
use App\Exceptions\ApiException;
use App\Models\Alert;
use App\Models\Container;
use App\Models\DevopsCheckResult;
use App\Models\User;
use App\Services\AuditLogger;

/**
 * DEVOPS phase 1b: one model call per incident, for a probable cause and the next checks. Read only.
 *
 * - The model gets no tools: it cannot ask for anything or change anything. What it writes is stored as text for a
 *   person to read; phase 2 is where a plan is proposed, and even then a person approves typed steps.
 * - Everything sent is redacted (known secret values, then patterns) and outside text travels in the untrusted
 *   envelope, with the rule in the system prompt (prompt injection from logs, spec §20).
 * - Effort is low (owner decision D4); the monthly DevOps budget is checked first and the cost recorded after (D8).
 */
class DevopsAnalyst
{
    public function __construct(private ChatModel $model, private Redactor $redactor, private AiBudget $budget) {}

    public static function system(): string
    {
        return 'You are the site reliability analyst for WorkSuite CloudPanel, which runs Docker hosts, enterprise WorkSuite servers, '
            .'Traefik front doors, domains and backups. A deterministic check opened the incident below. Using only the evidence given, '
            .'say what most probably caused it, how sure you are, which evidence supports it, and which read-only checks a person should run next. '
            .'You cannot run commands and must not claim to have done anything. Do not propose destructive steps. '.Untrusted::RULE.' '
            .'Answer with one JSON object and nothing else: {"probable_cause": string, "confidence": "low"|"medium"|"high", '
            .'"evidence": [string], "next_checks": [string], "notes": string}.';
    }

    /** @return array{alert: Alert, analysis: array} */
    public function analyze(Alert $alert, ?User $by = null): array
    {
        if ($why = $this->budget->refusal()) {
            throw ApiException::conflict($why);
        }
        $payload = $this->evidence($alert);
        $messages = [['role' => 'user', 'content' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]];

        try {
            $r = $this->model->reply(self::system(), $messages, [], ['effort' => (string) config('devops.ai_effort_summary', 'low'), 'max_tokens' => 4000]);
        } catch (\Throwable $e) {
            report($e);
            throw ApiException::conflict('The model could not be reached. Try again in a moment.');
        }
        $usage = $this->budget->record($alert->organization_id, $by?->id, 'devops.analyze', $r, 'alert', $alert->id);

        $analysis = $r['stop_reason'] === 'refusal'
            ? ['probable_cause' => null, 'confidence' => null, 'notes' => 'The model declined to analyse this incident.']
            : self::parse((string) $r['text']);
        $analysis += ['model' => $r['model'] ?? null, 'cost_usd' => $usage->cost_usd, 'at' => now()->toIso8601ZuluString(), 'by' => $by?->email ?? 'system'];

        $ev = (array) ($alert->evidence ?? []);
        $ev['analysis'] = $analysis;
        $alert->forceFill(['evidence' => $ev])->save();
        app(AuditLogger::class)->log('devops.incident.analyze', 'Alert', $alert->id, ['check' => $alert->check_key, 'model' => $analysis['model'], 'cost_usd' => $usage->cost_usd],
            $alert->organization_id, $by?->id, $by ? null : 'system');

        return ['alert' => $alert->fresh(), 'analysis' => $analysis];
    }

    /** What the model sees: the incident, the check's latest result, and for a container its last log lines. */
    public function evidence(Alert $alert): array
    {
        $ev = (array) ($alert->evidence ?? []);
        unset($ev['analysis']);
        $row = DevopsCheckResult::allTenants()->where('alert_id', $alert->id)->first();
        $out = [
            'incident' => ['check' => $alert->check_key, 'severity' => $alert->severity, 'title' => $alert->title, 'advice' => $alert->message,
                'opened_at' => $alert->created_at?->toIso8601ZuluString(), 'last_seen_at' => $alert->last_seen_at?->toIso8601ZuluString(), 'occurrences' => (int) $alert->occurrences],
            'evidence' => Untrusted::wrap('check evidence (values seen on the fleet)', $this->redactor->redactArray($ev)),
        ];
        if ($row) {
            $out['target'] = ['type' => $row->target_type, 'name' => $row->target_name, 'last_ok_at' => $row->last_ok_at?->toIso8601ZuluString()];
        }
        if ($alert->resource_type === 'container' && $alert->resource_id && ($c = Container::allTenants()->find($alert->resource_id)) && $c->last_logs) {
            $lines = array_slice(explode("\n", rtrim((string) $c->last_logs)), -120);
            $out['container_log'] = Untrusted::wrap('last log lines of '.$c->name, explode("\n", $this->redactor->redact(implode("\n", $lines))));
        }

        return $out;
    }

    /** Lenient: the first JSON object in the text, else the text itself as the cause. */
    public static function parse(string $text): array
    {
        $j = null;
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $j = json_decode($m[0], true);
        }
        if (! is_array($j)) {
            return ['probable_cause' => mb_substr(trim($text), 0, 2000), 'confidence' => null, 'evidence' => [], 'next_checks' => [], 'notes' => 'The answer was not in the expected format.'];
        }
        $list = fn ($v) => array_values(array_map(fn ($x) => mb_substr((string) $x, 0, 500), array_slice(is_array($v) ? $v : [], 0, 10)));

        return [
            'probable_cause' => mb_substr((string) ($j['probable_cause'] ?? ''), 0, 2000),
            'confidence' => in_array($j['confidence'] ?? null, ['low', 'medium', 'high'], true) ? $j['confidence'] : null,
            'evidence' => $list($j['evidence'] ?? []),
            'next_checks' => $list($j['next_checks'] ?? []),
            'notes' => mb_substr((string) ($j['notes'] ?? ''), 0, 1000),
        ];
    }
}
