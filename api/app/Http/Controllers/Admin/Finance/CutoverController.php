<?php

namespace App\Http\Controllers\Admin\Finance;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\FinanceEvent;
use App\Models\FinanceUsageSend;
use App\Services\AuditLogger;
use App\Services\Finance\FinanceCutover;
use App\Services\Finance\FinanceEvents;
use App\Services\Finance\FinanceLinks;
use App\Services\Finance\FinanceShadowReport;
use App\Services\Finance\FinanceUsageFeed;
use App\Support\FinanceBilling;
use Illuminate\Http\Request;

/**
 * Finance → Cut-over (C9, docs/finance-cutover.md): the switch and freeze, profile links per organisation, the Finance
 * events received (with the dead letters and a retry), the usage feed and the shadow comparison. Platform staff only.
 */
class CutoverController extends Controller
{
    private function staffOnly(Request $request): void
    {
        if (! $this->seesAllTenants($request)) {
            throw ApiException::forbidden('Only platform staff can see the Finance cut-over.');
        }
    }

    public function status(Request $request, FinanceCutover $cutover)
    {
        $this->staffOnly($request);

        return $this->data($cutover->status());
    }

    public function links(Request $request, FinanceLinks $links)
    {
        $this->staffOnly($request);

        return $this->data($links->overview());
    }

    public function syncLinks(Request $request, FinanceLinks $links)
    {
        $this->staffOnly($request);
        $d = $request->validate(['organization_id' => 'nullable|uuid']);
        $counts = $links->sync($d['organization_id'] ?? null);
        app(AuditLogger::class)->log('finance.cutover.links_sync', 'finance_account_links', $d['organization_id'] ?? 'all', $counts);

        return $this->data(['counts' => $counts, 'links' => $links->overview()]);
    }

    public function events(Request $request)
    {
        $this->staffOnly($request);
        $d = $request->validate(['status' => 'nullable|in:received,applied,shadowed,ignored,recorded,failed,dead', 'type' => 'nullable|string|max:60']);
        $rows = FinanceEvent::query()->when($d['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->when($d['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->orderByDesc('id')->limit(200)->get();

        return $this->data($rows->map(fn (FinanceEvent $e) => [
            'id' => $e->id, 'event_id' => $e->event_id, 'type' => $e->type, 'source' => $e->source, 'livemode' => $e->livemode,
            'organization_id' => $e->organization_id, 'status' => $e->status, 'attempts' => $e->attempts, 'result' => $e->result, 'last_error' => $e->last_error,
            'received_at' => $e->received_at?->toIso8601ZuluString(), 'processed_at' => $e->processed_at?->toIso8601ZuluString(),
        ])->values());
    }

    /** Retry a failed event or a dead letter (a fresh attempt budget). Applied events are never re-run. */
    public function retryEvent(Request $request, int $id, FinanceEvents $events)
    {
        $this->staffOnly($request);
        $event = FinanceEvent::findOrFail($id);
        if (! in_array($event->status, ['failed', 'dead'], true)) {
            throw ApiException::conflict('Only a failed event or a dead letter can be retried.');
        }
        $event = $events->retry($event);
        app(AuditLogger::class)->log('finance.cutover.event_retry', 'finance_events', (string) $event->id, ['event' => $event->event_id, 'status' => $event->status]);

        return $this->data(['id' => $event->id, 'status' => $event->status, 'result' => $event->result, 'last_error' => $event->last_error]);
    }

    public function usage(Request $request, FinanceUsageFeed $feed)
    {
        $this->staffOnly($request);
        $problems = FinanceUsageSend::whereIn('status', ['waiting', 'rejected', 'conflict', 'late'])->orderByDesc('id')->limit(200)
            ->get(['id', 'mode', 'event_id', 'organization_id', 'metric', 'quantity', 'occurred_at', 'status', 'attempts', 'last_error', 'next_attempt_at']);

        return $this->data(['stats' => $feed->stats(), 'problems' => $problems]);
    }

    public function shadowReport(Request $request, FinanceShadowReport $report)
    {
        $this->staffOnly($request);
        $d = $request->validate(['month' => ['nullable', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'], 'offline' => 'nullable|boolean']);

        return $this->data($report->build($d['month'] ?? now()->subMonthNoOverflow()->format('Y-m'), ! ($d['offline'] ?? false)));
    }

    /** Set or lift the billing freeze (no restart; it is a finance_state row). */
    public function freeze(Request $request)
    {
        $this->staffOnly($request);
        $d = $request->validate(['frozen' => 'required|boolean', 'note' => 'nullable|string|max:300']);
        FinanceBilling::setFreeze((bool) $d['frozen'], $request->user()?->email, $d['note'] ?? null);
        app(AuditLogger::class)->log('finance.cutover.'.($d['frozen'] ? 'freeze' : 'unfreeze'), 'finance_state', 'freeze', array_filter(['note' => $d['note'] ?? null]));

        return $this->data(['mode' => FinanceBilling::mode(), 'freeze' => FinanceBilling::freeze()]);
    }
}
