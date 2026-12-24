<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Models\InvoiceItem;
use App\Models\Payment;

/** B14.5 — Revenue consolidation: the accrual lens the hub didn't
 *  have. B9.9 is cash (receipts by shift/method), B9.10/B12.2 are
 *  aging (open balances) — this report answers "what was billed, on
 *  which service line, and who pays."
 *
 *  Basis: `invoice_items` on non-cancelled `invoices` whose
 *  `invoices.created_at` falls in the window. `invoice_discount`
 *  lines are already negative (F-1 — the bill is never edited down),
 *  so raw `total` sums are net-of-discount; gross adds them back.
 *  `*_credit` lines are likewise negative. Payer is invoice-level
 *  (patient | sponsor) with the sponsor named via `patient_sponsors`. */
class RevenueReportService
{
    /** invoice_items.source_type → the revenue service line. `manual`,
     *  `service_item`, null — registration/consult/till charges — all
     *  land in "Services & other"; discount contra lines are their own
     *  negative bucket so the leakage stays visible in the matrix. */
    private function serviceLine(?string $sourceType): string
    {
        $st = (string) $sourceType;

        return match (true) {
            $st === 'invoice_discount' => 'Discounts & waivers',
            str_starts_with($st, 'lab_order') => 'Laboratory',
            str_starts_with($st, 'imaging_order') => 'Radiology',
            str_starts_with($st, 'procedure_order') => 'Procedures',
            in_array($st, ['dispensation_item', 'prescription_item'], true) => 'Pharmacy',
            default => 'Services & other',
        };
    }

    public function report(string $from, string $to): array
    {
        $items = InvoiceItem::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.status', '!=', 'cancelled')
            ->whereNull('invoices.deleted_at')
            ->whereBetween('invoices.created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->leftJoin('patient_sponsors', 'patient_sponsors.id', '=', 'invoices.patient_sponsor_id')
            ->leftJoin('sponsors', 'sponsors.id', '=', 'patient_sponsors.sponsor_id')
            ->get([
                'invoice_items.id', 'invoice_items.invoice_id', 'invoice_items.total',
                'invoice_items.source_type', 'invoices.created_at as raised_at',
                'invoices.payer', 'sponsors.name as sponsor_name',
            ]);

        // Collections in-window — the B9.9 lens at summary level: posted
        // receipts only; reversed rows self-exclude by status.
        $payments = Payment::query()
            ->where('status', 'posted')
            ->whereBetween('received_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->get(['id', 'amount', 'method']);

        // Outstanding on the window's own invoices — full-book aging
        // stays with B9.10/B12.2.
        $outstanding = Invoice::query()
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->get(['total', 'paid_total'])
            ->sum(fn ($i) => (float) $i->total - (float) $i->paid_total);

        $discounts = InvoiceDiscount::with('invoice:id,invoice_number')
            ->where('status', 'approved')
            ->whereBetween('decided_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->orderByDesc('decided_at')
            ->get(['id', 'invoice_id', 'kind', 'reason', 'amount', 'decided_at']);

        $discountLines = $items->where('source_type', 'invoice_discount');
        $chargeLines = $items->where('source_type', '!=', 'invoice_discount');
        $gross = (float) $chargeLines->sum('total');
        $discountTotal = abs((float) $discountLines->sum('total'));
        $net = $gross - $discountTotal;
        $sponsorBilled = (float) $chargeLines->where('payer', 'sponsor')->sum('total');

        $byLine = $items->groupBy(fn ($i) => $this->serviceLine($i->source_type))
            ->map(fn ($g, $line) => [
                'line' => $line,
                'billed' => (float) $g->sum('total'),
                'share' => $net > 0 ? round((float) $g->sum('total') / $net * 100, 1) : 0.0,
            ])->sortByDesc('billed')->values()->all();

        $byPayer = $chargeLines->groupBy('payer')
            ->map(fn ($g, $p) => [
                'payer' => $p === 'sponsor' ? 'Sponsor' : 'Patient',
                'billed' => (float) $g->sum('total'),
                'share' => $net > 0 ? round((float) $g->sum('total') / $net * 100, 1) : 0.0,
            ])->sortByDesc('billed')->values()->all();

        $bySponsor = $chargeLines->where('payer', 'sponsor')
            ->groupBy(fn ($i) => $i->sponsor_name ?? 'Unnamed sponsor')
            ->map(fn ($g, $name) => ['sponsor' => $name, 'billed' => (float) $g->sum('total')])
            ->sortByDesc('billed')->values()->all();

        $byDay = $items->groupBy(fn ($i) => \Carbon\Carbon::parse($i->raised_at)->toDateString())
            ->map(fn ($g, $d) => ['date' => $d, 'net' => (float) $g->sum('total')])
            ->sortBy('date')->values()->all();

        $byMethod = $payments->groupBy('method')
            ->map(fn ($g, $m) => ['method' => $m, 'receipts' => $g->count(), 'total' => (float) $g->sum('amount')])
            ->sortByDesc('total')->values()->all();

        $discountRows = $discounts->map(fn ($d) => [
            'kind' => $d->kind,
            'invoice' => $d->invoice?->invoice_number ?? '—',
            'reason' => $d->reason,
            'amount' => (float) $d->amount,
            'decided_at' => $d->decided_at?->toDateString(),
        ])->all();

        return [
            'summary' => [
                'gross' => $gross,
                'discounts' => $discountTotal,
                'net' => $net,
                'collected' => (float) $payments->sum('amount'),
                'outstanding' => (float) $outstanding,
                'sponsor_pct' => $gross > 0 ? round($sponsorBilled / $gross * 100, 1) : 0.0,
                'invoices' => $items->pluck('invoice_id')->unique()->count(),
            ],
            'byLine' => $byLine,
            'byPayer' => $byPayer,
            'bySponsor' => $bySponsor,
            'byDay' => $byDay,
            'collections' => $byMethod,
            'discounts' => $discountRows,
        ];
    }

    public function exportRows(array $r): array
    {
        $rows = [
            ['REVENUE SUMMARY', 'gross', 'discounts', 'net', 'collected', 'outstanding', 'sponsor_%', 'invoices'],
            ['', $r['summary']['gross'], $r['summary']['discounts'], $r['summary']['net'],
                $r['summary']['collected'], $r['summary']['outstanding'], $r['summary']['sponsor_pct'],
                $r['summary']['invoices']],
            [],
            ['BY SERVICE LINE', 'line', 'billed', 'share_%'],
        ];
        foreach ($r['byLine'] as $l) {
            $rows[] = ['', $l['line'], $l['billed'], $l['share']];
        }
        $rows[] = [];
        $rows[] = ['BY PAYER', 'payer', 'billed', 'share_%'];
        foreach ($r['byPayer'] as $p) {
            $rows[] = ['', $p['payer'], $p['billed'], $p['share']];
        }
        $rows[] = [];
        $rows[] = ['BY SPONSOR', 'sponsor', 'billed'];
        foreach ($r['bySponsor'] as $s) {
            $rows[] = ['', $s['sponsor'], $s['billed']];
        }
        $rows[] = [];
        $rows[] = ['BY DAY', 'date', 'net_billed'];
        foreach ($r['byDay'] as $d) {
            $rows[] = ['', $d['date'], $d['net']];
        }
        $rows[] = [];
        $rows[] = ['COLLECTIONS BY METHOD', 'method', 'receipts', 'total'];
        foreach ($r['collections'] as $m) {
            $rows[] = ['', $m['method'], $m['receipts'], $m['total']];
        }
        $rows[] = [];
        $rows[] = ['DISCOUNTS & WAIVERS', 'kind', 'invoice', 'reason', 'amount', 'decided_at'];
        foreach ($r['discounts'] as $d) {
            $rows[] = ['', $d['kind'], $d['invoice'], $d['reason'], $d['amount'], $d['decided_at']];
        }

        return $rows;
    }
}
