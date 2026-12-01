<?php

namespace App\Http\Controllers\Admin;

use App\Devops\CheckResult;
use App\Devops\CheckRunner;
use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\DevopsCheckResult;
use App\Support\Lists;
use Illuminate\Http\Request;

/**
 * DEVOPS phase 1a: the AI DevOps overview, incidents and checks, for platform staff only. Read only, except
 * "run a check now", which runs the same read-only check the scheduler runs. Acknowledge, resolve and snooze
 * use the existing alert endpoints (the incidents are alerts with source = devops).
 */
class DevopsController extends Controller
{
    public function __construct(private CheckRunner $runner) {}

    private function staffOnly(Request $request): void
    {
        abort_unless($this->seesAllTenants($request), 403, 'AI DevOps is for platform administrators.');
    }

    public function overview(Request $request)
    {
        $this->staffOnly($request);
        $open = Alert::allTenants()->where('source', 'devops')->whereIn('status', ['open', 'acknowledged']);
        $results = DevopsCheckResult::allTenants();
        $labels = [];
        foreach (CheckRunner::registry() as $key => $class) {
            $c = app($class);
            $labels[] = ['key' => $key, 'label' => $c->label(), 'group' => $c->group(),
                'counts' => (clone $results)->where('check_key', $key)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
                'checked_at' => (clone $results)->where('check_key', $key)->max('checked_at')];
        }

        return $this->data([
            'enabled' => (bool) config('devops.enabled'),
            'notify' => (bool) config('devops.notify'),
            'mode' => 'recommend',
            'ai' => app(\App\Devops\Ai\AiBudget::class)->state() + ['refusal' => app(\App\Devops\Ai\AiBudget::class)->refusal(), 'model' => config('platform.ai.model'),
                'effort' => config('devops.ai_effort_summary'), 'mcp_url' => url('/api/v1/admin/devops/mcp')],
            'organization_id' => $this->runner->organizationId(),
            'incidents' => [
                'open' => (clone $open)->count(),
                'critical' => (clone $open)->whereIn('severity', ['critical', 'emergency'])->count(),
                'warning' => (clone $open)->where('severity', 'warning')->count(),
                'resolved_7d' => Alert::allTenants()->where('source', 'devops')->where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(7))->count(),
            ],
            'targets' => (clone $results)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            'checks' => $labels,
        ]);
    }

    public function incidents(Request $request)
    {
        $this->staffOnly($request);
        $q = Alert::allTenants()->where('source', 'devops');
        $status = (string) $request->query('state', 'open');
        if ($status === 'open') {
            $q->whereIn('status', ['open', 'acknowledged']);
        } elseif ($status === 'resolved') {
            $q->where('status', 'resolved');
        }
        $q->orderByRaw("case severity when 'emergency' then 0 when 'critical' then 1 when 'warning' then 2 else 3 end")->orderByDesc('last_seen_at');

        return response()->json(Lists::paginate($q, $request, ['title', 'check_key'], ['created_at', 'last_seen_at', 'severity'], ['check_key', 'severity', 'status'],
            fn (Alert $a) => $this->presentAlert($a)));
    }

    public function incident(Request $request, string $id)
    {
        $this->staffOnly($request);
        $a = Alert::allTenants()->where('source', 'devops')->findOrFail($id);
        $row = DevopsCheckResult::allTenants()->where('alert_id', $a->id)->first();

        $ev = (array) ($a->evidence ?? []);
        $analysis = $ev['analysis'] ?? null;
        unset($ev['analysis']);

        return $this->data($this->presentAlert($a) + [
            'evidence' => $ev ?: null,
            'analysis' => $analysis,
            'result' => $row ? $this->presentResult($row) : null,
        ]);
    }

    public function checks(Request $request)
    {
        $this->staffOnly($request);
        $q = DevopsCheckResult::allTenants()
            ->orderByRaw("case status when 'fail' then 0 when 'warn' then 1 when 'unknown' then 2 else 3 end")->orderBy('check_key')->orderBy('target_name');

        return response()->json(Lists::paginate($q, $request, ['target_name', 'summary', 'check_key'], ['checked_at', 'check_key'], ['check_key', 'status', 'target_type'],
            fn (DevopsCheckResult $r) => $this->presentResult($r)));
    }

    public function run(Request $request)
    {
        $this->staffOnly($request);
        $v = $request->validate(['check' => 'required|string|max:64']);
        abort_unless(isset(CheckRunner::registry()[$v['check']]), 422, 'No such check.');

        return $this->data($this->runner->run(null, $v['check']));
    }

    public function analyze(Request $request, string $id)
    {
        $this->staffOnly($request);
        $a = Alert::allTenants()->where('source', 'devops')->findOrFail($id);

        return $this->data(app(\App\Devops\Ai\DevopsAnalyst::class)->analyze($a, $request->user())['analysis']);
    }

    private function presentAlert(Alert $a): array
    {
        return [
            'id' => $a->id, 'check_key' => $a->check_key, 'title' => $a->title, 'advice' => $a->message, 'severity' => $a->severity, 'status' => $a->status,
            'resource_type' => $a->resource_type, 'resource_id' => $a->resource_id, 'occurrences' => (int) $a->occurrences,
            'opened_at' => $a->created_at?->toIso8601ZuluString(), 'last_seen_at' => $a->last_seen_at?->toIso8601ZuluString(),
            'resolved_at' => $a->resolved_at?->toIso8601ZuluString(), 'snoozed_until' => $a->snoozed_until?->toIso8601ZuluString(),
        ];
    }

    private function presentResult(DevopsCheckResult $r): array
    {
        return [
            'id' => $r->id, 'check_key' => $r->check_key, 'target_type' => $r->target_type, 'target_id' => $r->target_id, 'target_name' => $r->target_name,
            'status' => $r->status, 'summary' => $r->summary, 'advice' => $r->advice, 'evidence' => $r->evidence, 'alert_id' => $r->alert_id,
            'checked_at' => $r->checked_at?->toIso8601ZuluString(), 'last_ok_at' => $r->last_ok_at?->toIso8601ZuluString(),
            'failing' => in_array($r->status, [CheckResult::WARN, CheckResult::FAIL], true),
        ];
    }
}
