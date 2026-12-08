<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The C9 switch (FINANCE_BILLING=off|shadow|on) and the cut-over state rows (finance_state).
 *
 *  - off     today's behaviour exactly: nothing here runs, every check below answers "CloudPanel bills".
 *  - shadow  CloudPanel still invoices and collects; usage is also posted to a TEST-mode Finance under shadow event ids,
 *            Finance events are recorded but not applied, links are synced read-only, the shadow report compares.
 *  - on      WorkSuite Finance bills: CloudPanel's invoice run, dunning, payment drivers and Stripe/PayPal webhooks
 *            stop; plan changes are Finance service orders; Finance events provision, restrict and suspend.
 *
 * The freeze is independent of the switch and needs no restart: a finance_state row that blocks every CloudPanel
 * billing write (409 billing_frozen) and pauses the invoice and dunning runs, for the cut-over window.
 */
class FinanceBilling
{
    public static function mode(): string
    {
        // Commerce rule: without CLOUDPANEL_LEGACY_BILLING the panel never bills itself, whatever FINANCE_BILLING says.
        if (! LegacyBilling::on()) {
            return 'on';
        }

        return (string) config('wsfinance.mode', 'on');
    }

    public static function off(): bool
    {
        return self::mode() === 'off';
    }

    public static function shadow(): bool
    {
        return self::mode() === 'shadow';
    }

    /** Finance bills (CloudPanel's own billing writes and runs are off). */
    public static function on(): bool
    {
        return self::mode() === 'on';
    }

    /** CloudPanel still owns money: off or shadow. */
    public static function localBilling(): bool
    {
        return ! self::on();
    }

    public static function state(string $key, mixed $default = null): mixed
    {
        if (! Schema::hasTable('finance_state')) {
            return $default;
        }
        $row = DB::table('finance_state')->where('key', $key)->first();

        return $row === null ? $default : (json_decode((string) $row->value, true) ?? $default);
    }

    public static function putState(string $key, mixed $value): void
    {
        $now = now();
        if (DB::table('finance_state')->where('key', $key)->exists()) {
            DB::table('finance_state')->where('key', $key)->update(['value' => json_encode($value), 'updated_at' => $now]);
        } else {
            DB::table('finance_state')->insert(['key' => $key, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public static function forgetState(string $key): void
    {
        DB::table('finance_state')->where('key', $key)->delete();
    }

    /** @return array{at: string, by: ?string, note: ?string}|null */
    public static function freeze(): ?array
    {
        $f = self::state('freeze');

        return is_array($f) ? $f : null;
    }

    public static function frozen(): bool
    {
        return self::freeze() !== null;
    }

    public static function setFreeze(bool $on, ?string $by = null, ?string $note = null): void
    {
        if ($on) {
            self::putState('freeze', ['at' => now()->toIso8601ZuluString(), 'by' => $by, 'note' => $note]);
        } else {
            self::forgetState('freeze');
        }
    }

    /** May CloudPanel write billing data right now? Throws the reason it may not. */
    public static function assertLocalWrites(): void
    {
        if (self::on()) {
            throw self::moved();
        }
        if (self::frozen()) {
            throw self::frozenError();
        }
    }

    public static function moved(): ApiException
    {
        return new ApiException('billing_moved', 'Billing for this panel is handled by WorkSuite Finance. Open it there.', 409, [], ['finance_url' => self::webUrl()]);
    }

    public static function frozenError(): ApiException
    {
        return new ApiException('billing_frozen', 'Billing is frozen while it moves to WorkSuite Finance. Try again after the change window.', 409);
    }

    public static function webUrl(string $path = '/finance'): string
    {
        return rtrim((string) config('wsfinance.web_url'), '/').$path;
    }

    /** Where the customer bills CloudPanel to a Finance profile (the link flow). */
    public static function linkUrl(string $organizationId): string
    {
        return str_replace('{ref}', rawurlencode($organizationId), (string) config('wsfinance.link_url'));
    }
}
