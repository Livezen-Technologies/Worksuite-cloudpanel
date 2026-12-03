<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\AttentionCase;
use App\Models\AttentionCaseActivity;
use App\Models\AttentionRule;
use App\Models\Membership;
use App\Services\ApprovalCenter;
use App\Services\AttentionService;
use App\Support\Lists;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Attention Center (docs/attention-approvals/PLAN.md): dashboard, cases, rules, activity and settings. */
class AttentionController extends Controller
{
    public function __construct(private AttentionService $attention) {}

    /** GET /attention/counters: the header and sidebar counters (Attention and Approvals), whatever the viewer may see. */
    public function counters(Request $request)
    {
        $user = $request->user();
        $out = [];
        if ($user->hasPermission('attention.view')) {
            $c = $this->attention->counters($user);
            $out['attention'] = ['open' => $c['open'], 'critical' => $c['critical'], 'overdue' => $c['overdue'], 'assigned_to_me' => $c['assigned_to_me'], 'by_category' => $c['by_category']];
        }
        if ($user->hasPermission('approvals.view') || $user->hasPermission('approvals.decide')) {
            $out['approvals'] = app(ApprovalCenter::class)->counters($user);
        }

        return $this->data($out);
    }

    public function overview(Request $request)
    {
        $user = $request->user();

        return $this->data([
            'counters' => $this->attention->counters($user),
            'categories' => AttentionService::CATEGORIES,
            'can' => ['manage' => $user->hasPermission('attention.manage'), 'rules' => $user->hasPermission('attention.rules')],
        ]);
    }

    public function index(Request $request)
    {
        $request->validate([
            'view' => 'nullable|in:all,open,critical,assigned,mine,unassigned,resolved,overdue,suppressed',
            'category' => ['nullable', Rule::in(array_keys(AttentionService::CATEGORIES))],
            'priority' => ['nullable', Rule::in(AttentionService::PRIORITIES)],
        ]);
        $user = $request->user();
        $view = $request->query('view', 'open');
        $open = fn ($q) => $q->whereIn('status', AttentionCase::OPEN);
        $query = AttentionCase::query()->with(['assignee', 'rule'])
            ->when($request->query('category'), fn ($q, $v) => $q->where('category', $v));
        match ($view) {
            'all' => null,
            'critical' => $open($query)->where('priority', 'critical')->where('suppressed', false),
            'assigned' => $open($query)->whereNotNull('assigned_to'),
            'mine' => $open($query)->where('assigned_to', $user->id),
            'unassigned' => $open($query)->whereNull('assigned_to')->where('suppressed', false),
            'resolved' => $query->where('status', 'resolved'),
            'overdue' => $open($query)->whereNotNull('due_at')->where('due_at', '<', now())->where('suppressed', false),
            'suppressed' => $open($query)->where('suppressed', true),
            default => $open($query)->where('suppressed', false),
        };
        if ($request->query('sort') === null) {
            $query->orderByRaw("case priority when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")->orderByDesc('last_seen_at');
        }

        return response()->json(Lists::paginate($query, $request, ['title', 'subject_name', 'rule_key'], ['created_at', 'last_seen_at', 'due_at', 'number'],
            ['priority', 'status', 'assigned_to', 'rule_key'], fn (AttentionCase $c) => $this->attention->present($c)));
    }

    public function show(string $id)
    {
        $case = AttentionCase::with(['assignee', 'rule'])->findOrFail($id);
        $alerts = Alert::where('attention_case_id', $case->id)->latest()->limit(50)->get()
            ->map(fn (Alert $a) => ['id' => $a->id, 'title' => $a->title, 'message' => $a->message, 'severity' => $a->severity, 'status' => $a->status,
                'source' => $a->source ?? ($a->alert_rule_id ? 'rule' : 'monitor'), 'opened_at' => $a->created_at?->toIso8601ZuluString(),
                'resolved_at' => $a->resolved_at?->toIso8601ZuluString()]);
        $activity = AttentionCaseActivity::where('attention_case_id', $case->id)->orderBy('id')->get()
            ->map(fn ($x) => ['id' => $x->id, 'event' => $x->event, 'actor' => $x->actor, 'notes' => $x->notes, 'meta' => $x->meta, 'created_at' => $x->created_at?->toIso8601ZuluString()]);

        // A container case shows what the agent last reported about the exit (code, restart policy, OOM kill), so
        // "exited 0 as a one-shot" and "a service that crashed" read differently. Null for other subjects.
        $container = $case->subject_type === 'container' && $case->subject_id && \Illuminate\Support\Str::isUuid($case->subject_id)
            ? \App\Models\Container::find($case->subject_id) : null;
        $facts = $container ? \App\Support\ContainerExit::facts($container) + ['verdict' => \App\Support\ContainerExit::classify($container)['label']] : null;

        return $this->data($this->attention->present($case) + ['alerts' => $alerts, 'activity' => $activity, 'container_facts' => $facts]);
    }

    public function acknowledge(Request $request, string $id)
    {
        return $this->data($this->attention->present($this->attention->acknowledge(AttentionCase::findOrFail($id), $request->user())->load(['assignee', 'rule'])));
    }

    public function assign(Request $request, string $id)
    {
        $data = $request->validate(['user_id' => 'nullable|uuid']);

        return $this->data($this->attention->present($this->attention->assign(AttentionCase::findOrFail($id), $request->user(), $data['user_id'] ?? null)->load(['assignee', 'rule'])));
    }

    public function priority(Request $request, string $id)
    {
        $data = $request->validate(['priority' => ['required', Rule::in(AttentionService::PRIORITIES)]]);

        return $this->data($this->attention->present($this->attention->setPriority(AttentionCase::findOrFail($id), $request->user(), $data['priority'])->load(['assignee', 'rule'])));
    }

    public function comment(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'required|string|min:1|max:4000'])['notes'];
        $this->attention->comment(AttentionCase::findOrFail($id), $request->user(), $notes);

        return $this->data(['ok' => true], 201);
    }

    public function resolve(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'required|string|min:3|max:4000'], ['notes.required' => 'Say what was done; it stays in the case history.'])['notes'];

        return $this->data($this->attention->present($this->attention->resolve(AttentionCase::findOrFail($id), $request->user(), $notes)->load(['assignee', 'rule'])));
    }

    /** GET /attention/people: who a case can be assigned to (members with attention.manage). */
    public function people(Request $request)
    {
        $rbac = app(\App\Support\Rbac::class);

        return $this->data(Membership::where('status', 'active')->accepted()->with('user:id,name,email')->get()
            ->filter(fn ($m) => $m->user && ($g = $rbac->effectiveGrant($m->organization_id, $m->user_id, $m->role, 'attention.manage')) && $g['constraint'] !== 'read')
            ->map(fn ($m) => ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'role' => $m->role])->sortBy('name')->values());
    }

    public function activity(Request $request)
    {
        $perPage = max(1, min(200, (int) $request->query('per_page', 50)));
        $page = AttentionCaseActivity::query()->with('case:id,number,title,priority,category')
            ->when($request->query('event'), fn ($q, $v) => $q->where('event', $v))
            ->orderByDesc('id')->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'data' => collect($page->items())->map(fn ($x) => ['id' => $x->id, 'event' => $x->event, 'actor' => $x->actor, 'notes' => $x->notes,
                'case' => $x->case ? ['id' => $x->case->id, 'reference' => 'CASE-'.str_pad((string) $x->case->number, 4, '0', STR_PAD_LEFT), 'title' => $x->case->title,
                    'priority' => $x->case->priority, 'category' => $x->case->category] : null,
                'created_at' => $x->created_at?->toIso8601ZuluString()])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    // ---------------------------------------------------------------- rules and settings

    public function rules()
    {
        return $this->data($this->attention->rules()->values()->map(fn (AttentionRule $r) => $r->toArray() + [
            'category_label' => AttentionService::CATEGORIES[$r->category] ?? $r->category,
            'open_cases' => AttentionCase::where('attention_rule_id', $r->id)->whereIn('status', AttentionCase::OPEN)->count(),
        ])->sortBy([['category', 'asc'], ['name', 'asc']])->values());
    }

    public function updateRule(Request $request, string $id)
    {
        $rule = AttentionRule::findOrFail($id);
        $data = $request->validate([
            'priority' => ['sometimes', Rule::in(AttentionService::PRIORITIES)],
            'threshold' => 'sometimes|nullable|numeric|min:0|max:100000',
            'critical_threshold' => 'sometimes|nullable|numeric|min:0|max:100000',
            'duration_minutes' => 'sometimes|integer|min:0|max:1440',
            'cooldown_minutes' => 'sometimes|integer|min:0|max:10080',
            'auto_resolve' => 'sometimes|boolean',
            'enabled' => 'sometimes|boolean',
        ]);
        if ($rule->operator === null) {
            unset($data['threshold'], $data['critical_threshold']);   // rules without a threshold keep none
        }
        if (in_array($rule->unit, ['%'], true) && isset($data['threshold']) && $data['threshold'] > 100) {
            throw \App\Exceptions\ApiException::validation(['threshold' => ['A percentage is at most 100.']]);
        }
        $before = $rule->only(array_keys($data));
        $rule->update($data);
        $this->attention->writeThreshold($rule);
        app(\App\Services\AuditLogger::class)->log('attention.rule_updated', 'attention_rule', $rule->id, ['key' => $rule->key, 'before' => $before, 'after' => $data]);

        return $this->data($rule->fresh());
    }

    public function settings(Request $request)
    {
        return $this->data(['sla' => $this->attention->sla(), 'defaults' => AttentionService::DEFAULT_SLA]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'sla' => 'required|array',
            'sla.critical' => 'required|integer|min:5|max:43200', 'sla.high' => 'required|integer|min:5|max:43200',
            'sla.medium' => 'required|integer|min:5|max:43200', 'sla.low' => 'required|integer|min:5|max:43200',
        ]);
        $org = app(\App\Support\Tenant::class)->organization();
        $settings = $org->settings ?? [];
        $settings['attention']['sla'] = array_map('intval', $data['sla']);
        $org->update(['settings' => $settings]);
        app(\App\Services\AuditLogger::class)->log('attention.settings_updated', 'organization', $org->id, ['sla' => $settings['attention']['sla']]);

        return $this->data(['sla' => $this->attention->sla($org->fresh())]);
    }
}
