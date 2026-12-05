<?php

namespace App\Services\Finance;

use App\Models\FinanceUsageSend;
use App\Models\UsageRecord;
use App\Support\FinanceBilling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The CloudPanel usage feed (C9 sender of the C8 contract, ws_finance MIGRATION-INTEGRATION "CloudPanel usage feed").
 *
 * CloudPanel keeps metering (InvoiceService::meter writes one usage_records row per running customer app per hour:
 * `app_hours.<size>`, and `replica_hours.<size>` for copies beyond the first). Each row is posted once to
 * POST /v1/usage/records as {eventId, accountRef = organisation UUID, metric, quantity, occurredAt = the metered hour,
 * dimension = app=<id>}. The event id is the row's own UUID with a per-mode prefix and is kept forever
 * (finance_usage_sends), so a resend after a timeout is a replay and a shadow record can never stand in for a live one.
 *
 * Finance's answers per record: created / replayed → sent; PROFILE_NOT_LINKED, LINK_NOT_VERIFIED, PROFILE_ARCHIVED →
 * waiting (retried every FINANCE_USAGE_WAIT_RETRY_HOURS until the late window passes, then late); USAGE_TOO_LATE →
 * late; USAGE_EVENT_CONFLICT → conflict (a sent row changed — never edit one, send a correcting row); anything else →
 * rejected (e.g. METER_UNKNOWN until staff add the meter alias; `finance:cutover usage --requeue=rejected`).
 *
 * shadow posts only to a Finance whose checkout mode is test (GET /v1/service/whoami → livemode false, ws_finance
 * 0.13.1+); a live answer halts the shadow feed at once (finance_state shadow_halt) so a shadow cycle never bills.
 */
class FinanceUsageFeed
{
    private const WAIT_CODES = ['PROFILE_NOT_LINKED', 'LINK_NOT_VERIFIED', 'PROFILE_ARCHIVED'];

    public function __construct(private FinanceClient $finance) {}

    /** The feed's mode for the current switch: shadow | live | null (off). */
    public static function currentMode(): ?string
    {
        return match (FinanceBilling::mode()) {
            'shadow' => 'shadow',
            'on' => 'live',
            default => null,
        };
    }

    public static function eventId(string $usageRecordId, string $mode): string
    {
        return (string) config($mode === 'shadow' ? 'wsfinance.usage.shadow_event_prefix' : 'wsfinance.usage.event_prefix').$usageRecordId;
    }

    /** CloudPanel's metric as Finance should see it (the empty size suffix mapped if the owner chose a size). */
    public static function metric(string $metric): string
    {
        $empty = (string) config('wsfinance.usage.empty_size');
        if ($empty !== '' && str_ends_with($metric, '.') && substr_count($metric, '.') === 1) {
            return $metric.$empty;
        }

        return $metric;
    }

    public static function quantity(float|int|string $q): string
    {
        $s = rtrim(rtrim(number_format((float) $q, 6, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /** The first usage row the feed takes in $mode. */
    public function start(string $mode): Carbon
    {
        if (($s = (string) config('wsfinance.usage.start')) !== '') {
            return Carbon::parse($s)->utc();
        }
        $key = 'usage_start_'.$mode;
        $at = FinanceBilling::state($key);
        if (! is_string($at)) {
            $at = now()->utc()->startOfHour()->toIso8601ZuluString();
            FinanceBilling::putState($key, $at);
        }

        return Carbon::parse($at)->utc();
    }

    /** Queue every new metered row for $mode. Returns how many were queued (and how many were already too late). */
    public function collect(string $mode): array
    {
        $prefixes = (array) config('wsfinance.usage.metrics');
        $late = now()->utc()->subHours((int) config('wsfinance.usage.late_window_hours', 72));
        $queued = $tooLate = 0;
        $start = $this->start($mode);
        $query = fn () => UsageRecord::allTenants()->where('created_at', '>=', $start)
            ->where(function ($w) use ($prefixes) {
                foreach ($prefixes as $p) {
                    // `_` in a prefix matches any one character; harmless for these metric names (no ESCAPE in SQLite).
                    $w->orWhere('metric', 'like', $p.'%');
                }
            })
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('finance_usage_sends')->whereColumn('finance_usage_sends.usage_record_id', 'usage_records.id')->where('finance_usage_sends.mode', $mode))
            ->orderBy('created_at')->orderBy('id');
        // No offset paging: every queued row drops out of the query, so the next page is simply the first 1000 again.
        for ($guard = 0; $guard < 1000; $guard++) {
            $rows = $query()->limit(1000)->get();
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $r) {
                $at = Carbon::parse($r->created_at)->utc()->startOfHour();
                $isLate = $at->lt($late);
                FinanceUsageSend::create([
                    'usage_record_id' => $r->id, 'mode' => $mode, 'event_id' => self::eventId($r->id, $mode), 'organization_id' => $r->organization_id,
                    'metric' => self::metric((string) $r->metric), 'quantity' => self::quantity($r->quantity), 'occurred_at' => $at,
                    'dimension' => $r->application_id ? 'app='.$r->application_id : null,
                    'status' => $isLate ? 'late' : 'pending', 'last_error' => $isLate ? 'Older than the late window when queued.' : null,
                ]);
                $isLate ? $tooLate++ : $queued++;
            }
        }

        return ['queued' => $queued, 'late' => $tooLate];
    }

    /** Post due rows of $mode in batches. Returns counts per outcome (+ halted / error). */
    public function push(string $mode, int $maxBatches = 20): array
    {
        $counts = ['sent' => 0, 'replayed' => 0, 'waiting' => 0, 'late' => 0, 'conflict' => 0, 'rejected' => 0, 'batches' => 0, 'halted' => null, 'error' => null];
        if ($mode === 'shadow') {
            if ($halt = FinanceBilling::state('shadow_halt')) {
                $counts['halted'] = (string) ($halt['reason'] ?? 'halted');

                return $counts;
            }
            if (($why = $this->shadowRefusal()) !== null) {
                $this->haltShadow($why);
                $counts['halted'] = $why;

                return $counts;
            }
        }
        $lateBefore = now()->utc()->subHours((int) config('wsfinance.usage.late_window_hours', 72));
        // Rows that waited too long for a link are late now: reported, never sent.
        FinanceUsageSend::where('mode', $mode)->whereIn('status', ['pending', 'waiting'])->where('occurred_at', '<', $lateBefore)
            ->update(['status' => 'late', 'last_error' => 'The late window passed before Finance accepted it.', 'updated_at' => now()]);

        for ($b = 0; $b < $maxBatches; $b++) {
            $due = FinanceUsageSend::where('mode', $mode)
                ->where(fn ($w) => $w->where('status', 'pending')->orWhere(fn ($x) => $x->where('status', 'waiting')->where('next_attempt_at', '<=', now())))
                ->orderBy('occurred_at')->orderBy('id')->limit((int) config('wsfinance.usage.batch', 500))->get();
            if ($due->isEmpty()) {
                break;
            }
            $records = $due->map(fn (FinanceUsageSend $s) => [
                'eventId' => $s->event_id, 'accountRef' => $s->organization_id, 'metric' => $s->metric, 'quantity' => $s->quantity,
                'occurredAt' => $s->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ] + ($s->dimension ? ['dimension' => $s->dimension] : []))->values()->all();
            try {
                $res = $this->finance->post('/usage/records', ['records' => $records]);
            } catch (FinanceUnavailable $e) {
                $counts['error'] = $e->getMessage();
                FinanceUsageSend::whereIn('id', $due->pluck('id'))->increment('attempts');
                break;
            }
            $counts['batches']++;
            if (! in_array($res->status, [200, 207], true)) {
                // The whole batch was refused (USAGE_OFF, FEATURE_OFF, 401…): nothing stored, try again next run.
                $counts['error'] = $res->summary();
                FinanceUsageSend::whereIn('id', $due->pluck('id'))->update(['attempts' => DB::raw('attempts + 1'), 'last_error' => mb_substr($res->summary(), 0, 300), 'updated_at' => now()]);
                break;
            }
            $results = (array) ($res->body['results'] ?? []);
            foreach ($due->values() as $i => $send) {
                $r = (array) ($results[$i] ?? []);
                if (($r['eventId'] ?? $send->event_id) !== $send->event_id) {
                    $r = collect($results)->firstWhere('eventId', $send->event_id) ?? [];
                }
                $outcome = $this->settle($send, $r, $lateBefore);
                $counts[$outcome]++;
                if ($mode === 'shadow' && in_array($outcome, ['sent', 'replayed'], true) && (($r['record']['livemode'] ?? false) === true)) {
                    $this->haltShadow('Finance stored a shadow record in LIVE mode ('.$send->event_id.'). Shadow posting stopped.');
                    $counts['halted'] = 'live record';

                    return $counts;
                }
            }
        }
        FinanceBilling::putState('usage_pushed_at_'.$mode, now()->toIso8601ZuluString());

        return $counts;
    }

    /** Record one record's answer. Returns the outcome key. */
    private function settle(FinanceUsageSend $send, array $r, Carbon $lateBefore): string
    {
        $send->attempts++;
        $result = (string) ($r['result'] ?? '');
        if ($result === 'created' || $result === 'replayed') {
            $send->fill(['status' => $result === 'created' ? 'sent' : 'replayed', 'finance_record_id' => $r['record']['id'] ?? null, 'sent_at' => now(), 'last_error' => null, 'next_attempt_at' => null])->save();

            return $result === 'created' ? 'sent' : 'replayed';
        }
        $code = (string) ($r['error']['code'] ?? 'NO_RESULT');
        $msg = mb_substr($code.': '.(string) ($r['error']['message'] ?? 'Finance gave no result for this record.'), 0, 300);
        $status = match (true) {
            in_array($code, self::WAIT_CODES, true) => $send->occurred_at->lt($lateBefore) ? 'late' : 'waiting',
            $code === 'USAGE_TOO_LATE' => 'late',
            $code === 'USAGE_EVENT_CONFLICT' => 'conflict',
            $code === 'NO_RESULT' => 'pending',
            default => 'rejected',
        };
        $send->fill(['status' => $status, 'last_error' => $msg,
            'next_attempt_at' => $status === 'waiting' ? now()->addHours((int) config('wsfinance.usage.wait_retry_hours', 24)) : null])->save();

        return $status === 'pending' ? 'rejected' : $status;
    }

    /** Why shadow must not post now (Finance live, or it does not say), or null when it may. */
    private function shadowRefusal(): ?string
    {
        try {
            $who = $this->finance->get('/service/whoami');
        } catch (FinanceUnavailable) {
            return null;   // unreachable: the push below fails the same way and is retried next run
        }
        if (! $who->ok()) {
            return null;
        }
        $live = $who->body['livemode'] ?? null;
        if ($live === false) {
            return null;
        }

        return $live === true
            ? 'Finance is in live mode. Shadow usage is only posted to a test-mode Finance (point FINANCE_API_BASE at one).'
            : 'Finance does not report its mode (GET /v1/service/whoami has no livemode: needs ws_finance 0.13.1+). Shadow usage was not posted.';
    }

    private function haltShadow(string $reason): void
    {
        FinanceBilling::putState('shadow_halt', ['reason' => $reason, 'at' => now()->toIso8601ZuluString()]);
        report(new \RuntimeException('Finance shadow usage feed halted: '.$reason));
    }

    /** Counts per mode × status, for status and verify. */
    public function stats(): array
    {
        return FinanceUsageSend::query()->select('mode', 'status', DB::raw('COUNT(*) as n'))->groupBy('mode', 'status')->get()
            ->groupBy('mode')->map(fn ($g) => $g->pluck('n', 'status')->map(fn ($n) => (int) $n))->toArray();
    }

    /** Put rows of a status back in the queue (after staff fixed a meter alias or a link). */
    public function requeue(string $mode, string $status): int
    {
        if (! in_array($status, ['rejected', 'waiting'], true)) {
            throw new \InvalidArgumentException('Only rejected or waiting rows can be requeued (a conflict needs a correcting row, not a resend).');
        }

        return FinanceUsageSend::where('mode', $mode)->where('status', $status)->update(['status' => 'pending', 'next_attempt_at' => null, 'updated_at' => now()]);
    }
}
