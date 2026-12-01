<?php

namespace App\Devops\Ai;

use App\Models\AiUsage;
use App\Models\NotificationChannel;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Cache;

/**
 * DEVOPS phase 1b: records each model call's cost and keeps DevOps inside its monthly budget (owner decision D8:
 * $150 a month, a notice at 80%, analysis stops at 100%; the checks never stop). Prices per million tokens come from
 * config('platform.ai.prices'); a model without a price is recorded at zero and said so in the log.
 */
class AiBudget
{
    public function __construct(private NotificationService $notifications) {}

    public function record(string $organizationId, ?string $userId, string $feature, array $reply, ?string $subjectType = null, ?string $subjectId = null): AiUsage
    {
        $usage = (array) ($reply['usage'] ?? []);
        $model = (string) ($reply['model'] ?? config('platform.ai.model'));
        $in = (int) ($usage['input_tokens'] ?? 0);
        $out = (int) ($usage['output_tokens'] ?? 0);
        $cache = (int) ($usage['cache_read_input_tokens'] ?? 0);
        $row = AiUsage::allTenants()->create([
            'organization_id' => $organizationId, 'user_id' => $userId, 'feature' => mb_substr($feature, 0, 40), 'model' => mb_substr($model, 0, 80),
            'input_tokens' => $in, 'output_tokens' => $out, 'cache_read_tokens' => $cache, 'cost_usd' => self::cost($model, $in, $out, $cache),
            'subject_type' => $subjectType, 'subject_id' => $subjectId ? mb_substr($subjectId, 0, 64) : null,
        ]);
        if (str_starts_with($feature, 'devops.')) {
            $this->notice($organizationId);
        }

        return $row;
    }

    public static function cost(string $model, int $in, int $out, int $cacheRead = 0): float
    {
        $prices = (array) (config('platform.ai.prices')[$model] ?? []);
        if (! $prices) {
            return 0.0;
        }
        [$pin, $pout] = [(float) ($prices['input'] ?? 0), (float) ($prices['output'] ?? 0)];
        $pcache = (float) ($prices['cache_read'] ?? $pin * 0.1);

        return round(($in * $pin + $out * $pout + $cacheRead * $pcache) / 1_000_000, 6);
    }

    public function limit(): float
    {
        return (float) config('devops.ai_budget_usd', 150);
    }

    public function spentThisMonth(): float
    {
        return round((float) AiUsage::allTenants()->where('feature', 'like', 'devops.%')->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd'), 4);
    }

    /** Null when DevOps may call a model now, or why not. */
    public function refusal(): ?string
    {
        $limit = $this->limit();
        if ($limit <= 0) {
            return 'The DevOps AI budget is 0: analysis is off (DEVOPS_AI_BUDGET_USD).';
        }
        if (! config('platform.ai.api_key') && config('platform.ai.driver') !== 'fake') {
            return 'No AI provider is set up (ANTHROPIC_API_KEY).';
        }
        $spent = $this->spentThisMonth();

        return $spent >= $limit
            ? sprintf('This month\'s DevOps AI budget is used up ($%.2f of $%.2f). Checks keep running; analysis resumes next month or when the budget is raised.', $spent, $limit)
            : null;
    }

    /** @return array{limit: float, spent: float, pct: float, month: string} */
    public function state(): array
    {
        $limit = $this->limit();
        $spent = $this->spentThisMonth();

        return ['limit' => $limit, 'spent' => $spent, 'pct' => $limit > 0 ? round($spent / $limit * 100, 1) : 0.0, 'month' => now()->format('Y-m')];
    }

    private function notice(string $organizationId): void
    {
        $s = $this->state();
        if ($s['pct'] < (float) config('devops.ai_budget_notice_pct', 80) || ! Cache::add('devops-ai-budget-notice-'.$s['month'], 1, now()->endOfMonth())) {
            return;
        }
        app(AuditLogger::class)->log('devops.ai.budget_notice', 'organization', $organizationId, $s, $organizationId, null, 'system');
        $title = sprintf('DevOps AI has used %.0f%% of this month\'s budget', $s['pct']);
        $body = sprintf('$%.2f of $%.2f spent in %s. Analysis stops at 100%%; the checks keep running.', $s['spent'], $s['limit'], $s['month']);
        foreach (NotificationChannel::allTenants()->where('organization_id', $organizationId)->where('enabled', true)->get() as $channel) {
            rescue(fn () => $this->notifications->send($channel, $title, $body, ['source' => 'devops']));
        }
    }
}
