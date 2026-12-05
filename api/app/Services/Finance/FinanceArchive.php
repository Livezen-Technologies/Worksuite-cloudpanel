<?php

namespace App\Services\Finance;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Services\InvoiceService;

/**
 * Decision O9 (C9): CloudPanel's own invoices are archived as PDFs and their totals exported for WorkSuite Finance's
 * importer as `kind=imported` history — not payable, not renumbered.
 *
 * Read-only on the database: every PDF is rendered fresh (InvoiceService::pdfBytes, nothing saved) into a directory,
 * next to a manifest (format cloudpanel-imported-invoices/1) and a CSV of the same totals. The manifest's summary per
 * status × currency is what the C0 census counted (12 LKR invoices: 10 open = 22,377.95, 2 paid = 16,290.53), so the
 * archive can be checked against it before anything is imported. The files carry customer names and addresses: keep
 * them on the panel host or the Finance host, never in a repository or a chat.
 */
class FinanceArchive
{
    public const FORMAT = 'cloudpanel-imported-invoices/1';

    private const OPEN = ['open', 'overdue', 'partially_paid', 'failed', 'past_due', 'uncollectible', 'unpaid'];

    public function __construct(private InvoiceService $invoices) {}

    /** @return array{dir: string, manifest: array<string, mixed>} */
    public function export(string $dir, ?string $from = null, ?string $to = null, bool $pdfs = true): array
    {
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }
        $q = Invoice::allTenants()->orderBy('created_at')->orderBy('number');
        if ($from) {
            $q->whereDate('created_at', '>=', $from);
        }
        if ($to) {
            $q->whereDate('created_at', '<=', $to);
        }
        $orgs = Organization::query()->get()->keyBy('id');
        $items = [];
        $summary = [];
        foreach ($q->get() as $inv) {
            $org = $orgs[$inv->organization_id] ?? null;
            $row = $this->row($inv, $org);
            if ($pdfs) {
                $rel = 'pdf/'.$inv->organization_id.'/'.preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $inv->number).'.pdf';
                @mkdir(dirname($dir.'/'.$rel), 0700, true);
                $bytes = $this->invoices->pdfBytes($inv);
                file_put_contents($dir.'/'.$rel, $bytes);
                $row['pdf'] = ['path' => $rel, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
            }
            $items[] = $row;
            $k = $row['sourceKind'].'|'.$row['status'].'|'.$row['currency'];
            $summary[$k] ??= ['sourceKind' => $row['sourceKind'], 'status' => $row['status'], 'currency' => $row['currency'], 'count' => 0, 'totalMinor' => 0, 'taxMinor' => 0, 'amountDueMinor' => 0];
            $summary[$k]['count']++;
            $summary[$k]['totalMinor'] += $row['totalMinor'];
            $summary[$k]['taxMinor'] += $row['taxMinor'];
            $summary[$k]['amountDueMinor'] += $row['amountDueMinor'];
        }
        ksort($summary);
        $manifest = [
            'format' => self::FORMAT, 'source' => 'cloudpanel', 'product' => (string) config('wsfinance.product'),
            'exportedAt' => now()->toIso8601ZuluString(), 'panel' => (string) (config('platform.panel_url') ?: config('app.url')),
            'issuer' => ['name' => config('billing.seller.name'), 'address' => config('billing.seller.address'), 'vatId' => config('billing.seller.vat_id'), 'taxLabel' => config('billing.tax_label')],
            'rules' => 'O9: import as kind=imported, not payable, not renumbered; open amounts are NOT opening balances (re-issue in Finance or write off, owner/accountant decision).',
            'count' => count($items), 'summary' => array_values($summary), 'invoices' => $items,
        ];
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents($dir.'/imported-totals.csv', self::csv($items));

        return ['dir' => $dir, 'manifest' => $manifest];
    }

    /** One invoice as the importer reads it. Amounts in minor units, copied (never recomputed). */
    private function row(Invoice $inv, ?Organization $org): array
    {
        $kind = $inv->kind ?? 'invoice';
        $total = (int) $inv->amount_cents;
        $refunded = (int) ($inv->refunded_cents ?? 0);
        $payments = (int) Payment::allTenants()->where('invoice_id', $inv->id)->where('status', 'succeeded')->sum('amount_cents');
        $status = (string) $inv->status;
        $paid = $status === 'paid' && $payments === 0 && $kind === 'invoice' ? $total - $refunded : $payments;
        $due = $kind === 'invoice' && in_array($status, self::OPEN, true) ? max(0, $total - $payments - $refunded) : 0;
        $profile = $org?->billingProfile;

        return [
            'sourceRef' => $inv->id, 'number' => (string) $inv->number, 'sourceKind' => $kind, 'creditFor' => $inv->credit_for_id,
            'accountRef' => $inv->organization_id, 'organization' => $org?->name, 'status' => $status,
            'currency' => strtoupper((string) $inv->currency),
            'subtotalMinor' => (int) ($inv->subtotal_cents ?? $total), 'discountMinor' => (int) ($inv->discount_cents ?? 0),
            'taxMinor' => (int) ($inv->tax_cents ?? 0), 'taxRateBp' => (int) round(((float) ($inv->tax_rate ?? 0)) * 10000),
            'totalMinor' => $total, 'amountPaidMinor' => $paid, 'amountRefundedMinor' => $refunded, 'amountDueMinor' => $due,
            'paidWithoutPaymentRecord' => $status === 'paid' && $payments === 0 && $kind === 'invoice',
            'periodStart' => $inv->period_start?->toDateString(), 'periodEnd' => $inv->period_end?->toDateString(),
            'issuedAt' => $inv->created_at?->toIso8601ZuluString(), 'dueAt' => $inv->due_at?->toIso8601ZuluString(), 'paidAt' => $inv->paid_at?->toIso8601ZuluString(),
            'providerInvoiceId' => $inv->provider_invoice_id,
            'billTo' => array_filter([
                'name' => $profile->company_name ?? $org?->name, 'email' => $profile->email ?? $org?->billing_email,
                'address' => trim(implode(', ', array_filter([$profile->address_line1 ?? null, $profile->address_line2 ?? null, $profile->city ?? null, $profile->postal_code ?? null]))) ?: null, 'country' => $profile->country ?? null, 'taxId' => $profile->tax_id ?? ($profile->vat_number ?? null),
            ], fn ($v) => $v !== null && $v !== ''),
            'lines' => array_map(fn ($l) => [
                'kind' => $l['kind'] ?? null, 'description' => (string) ($l['description'] ?? ''), 'quantity' => $l['quantity'] ?? 1, 'unit' => $l['unit'] ?? null,
                'unitMinor' => $l['unit_cents'] ?? null, 'amountMinor' => (int) ($l['amount_cents'] ?? 0),
            ], (array) ($inv->line_items ?? [])),
        ];
    }

    private static function csv(array $items): string
    {
        $h = fopen('php://temp', 'r+');
        $cols = ['number', 'sourceKind', 'accountRef', 'organization', 'status', 'currency', 'subtotalMinor', 'discountMinor', 'taxMinor', 'taxRateBp', 'totalMinor', 'amountPaidMinor', 'amountRefundedMinor', 'amountDueMinor', 'periodStart', 'periodEnd', 'issuedAt', 'dueAt', 'paidAt', 'paidWithoutPaymentRecord'];
        fputcsv($h, $cols, escape: '');
        foreach ($items as $i) {
            fputcsv($h, array_map(function ($c) use ($i) {
                $v = $i[$c] ?? '';
                $v = is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;

                return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'".$v : $v;
            }, $cols), escape: '');
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }
}
