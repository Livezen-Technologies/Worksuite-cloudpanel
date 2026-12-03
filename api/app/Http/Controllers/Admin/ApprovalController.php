<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\ApprovalAction;
use App\Models\ApprovalType;
use App\Services\ApprovalCenter;
use App\Support\Lists;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Approval Center (docs/attention-approvals/PLAN.md): requests are the existing `approvals` rows; decisions go through
 * ApprovalCenter, which hands SSH access to SshAccessService and parked actions to ApprovalService.
 */
class ApprovalController extends Controller
{
    public function __construct(private ApprovalCenter $center) {}

    public function overview(Request $request)
    {
        $user = $request->user();

        return $this->data([
            'counters' => $this->center->counters($user),
            'pending' => $this->center->visible($user, Approval::query())->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->with(['requester', 'decider'])->orderByRaw("case priority when 'urgent' then 0 else 1 end")->latest()->limit(10)->get()
                ->map(fn ($a) => $this->center->present($a, $user))->values(),
            'can' => ['configure' => $user->hasPermission('approvals.configure'), 'decide' => $user->hasPermission('approvals.decide') || $user->hasPermission('ssh.approve')],
        ]);
    }

    public function index(Request $request)
    {
        $request->validate(['status' => 'nullable|in:pending,approved,rejected,cancelled,expired,history,all', 'type' => 'nullable|string|max:60']);
        $user = $request->user();
        $query = $this->center->visible($user, Approval::query())->with(['requester', 'decider']);
        $now = now();

        return response()->json(Lists::paginate($query, $request, ['title', 'action', 'subject_name', 'summary'], ['created_at', 'decided_at', 'priority'], [
            'type' => 'approval_type', 'requested_by', 'priority',
            'status' => fn ($q, $v) => match ($v) {
                'pending' => $q->where('status', 'pending')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
                'expired' => $q->where(fn ($w) => $w->where('status', 'expired')->orWhere(fn ($x) => $x->where('status', 'pending')->where('expires_at', '<=', $now))),
                'history' => $q->whereIn('status', ['approved', 'rejected', 'cancelled', 'expired']),
                'all' => $q,
                default => $q->where('status', $v),
            },
        ], fn (Approval $a) => $this->center->present($a, $user)));
    }

    public function show(Request $request, string $id)
    {
        $user = $request->user();
        $a = $this->center->visible($user, Approval::query())->with(['requester', 'decider'])->findOrFail($id);
        $history = ApprovalAction::where('approval_id', $a->id)->orderBy('id')->get()
            ->map(fn ($x) => ['id' => $x->id, 'action' => $x->action, 'actor' => $x->actor, 'notes' => $x->notes, 'created_at' => $x->created_at?->toIso8601ZuluString()]);

        return $this->data($this->center->present($a, $user) + ['history' => $history]);
    }

    public function approve(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'nullable|string|max:2000'])['notes'] ?? null;

        return $this->data($this->center->present($this->center->approve($this->find($request, $id), $request->user(), $notes)->load(['requester', 'decider']), $request->user()));
    }

    public function reject(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'required|string|min:3|max:2000'], ['notes.required' => 'Say why the request is rejected.'])['notes'];

        return $this->data($this->center->present($this->center->reject($this->find($request, $id), $request->user(), $notes)->load(['requester', 'decider']), $request->user()));
    }

    public function cancel(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'nullable|string|max:2000'])['notes'] ?? null;

        return $this->data($this->center->present($this->center->cancel($this->find($request, $id), $request->user(), $notes)->load(['requester', 'decider']), $request->user()));
    }

    public function comment(Request $request, string $id)
    {
        $notes = $request->validate(['notes' => 'required|string|min:1|max:2000'])['notes'];
        $this->center->comment($this->find($request, $id), $request->user(), $notes);

        return $this->data(['ok' => true], 201);
    }

    private function find(Request $request, string $id): Approval
    {
        return $this->center->visible($request->user(), Approval::query())->findOrFail($id);
    }

    // ---------------------------------------------------------------- types (settings)

    public function types(Request $request)
    {
        $types = $this->center->types();
        $roles = \App\Models\Role::orderBy('name')->get(['name', 'label'])->map(fn ($r) => ['id' => $r->name, 'label' => $r->label ?? $r->name])->values();

        return $this->data([
            'types' => $types->values()->map(fn (ApprovalType $t) => $t->toArray() + [
                'wired' => ! empty(ApprovalCenter::TYPES[$t->key][3] ?? []),
                'category_label' => ApprovalCenter::CATEGORY_LABELS[$t->category] ?? $t->category,
            ])->sortBy([['category', 'asc'], ['name', 'asc']])->values(),
            'roles' => $roles,
            'modes' => ApprovalCenter::MODES,
        ]);
    }

    public function updateType(Request $request, string $id)
    {
        $type = ApprovalType::findOrFail($id);
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(ApprovalCenter::MODES)],
            'exempt_roles' => 'sometimes|array|max:20', 'exempt_roles.*' => 'string|exists:roles,name',
            'ttl_hours' => 'sometimes|integer|min:1|max:720',
            'enabled' => 'sometimes|boolean',
        ]);
        $before = $type->only(array_keys($data));
        $type->update($data);
        app(\App\Services\AuditLogger::class)->log('approval.type_updated', 'approval_type', $type->id, ['key' => $type->key, 'before' => $before, 'after' => $data]);

        return $this->data($type->fresh());
    }
}
