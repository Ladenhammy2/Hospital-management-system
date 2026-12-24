<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Models\Invoice;
use App\Models\PatientDeposit;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\AuditLogger;
use App\Services\RevenueReportService;
use App\Support\ReportRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B9.9 / B9.10 — the billing reports. Both DERIVE from the ledger
 *  (F-10 — nothing is ever a typed balance): daily collection reads
 *  posted payments/refunds/deposits by shift and method; debtors read
 *  open invoice balances bucketed by age. CSV export under the page's
 *  export cap. */
class BillingReportController extends Controller
{
    use StreamsCsv;

    /** B9.9 — daily collection: one cashier-day reconciled. */
    public function dailyCollection(Request $request): Response|StreamedResponse
    {
        $from = $request->date('from')?->toDateString() ?? today()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;

        $payments = Payment::with(['invoice:id,invoice_number,patient_id',
            'invoice.patient:id,mrn,first_name,middle_name,last_name',
            'receivedBy:id,name', 'shift:id,shift_number,counter'])
            ->where('status', 'posted')
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to)
            ->orderBy('received_at')->get();
        $refunds = Refund::with(['invoice:id,invoice_number',
            'refundedBy:id,name', 'shift:id,shift_number'])
            ->where('status', 'posted')
            ->whereDate('refunded_at', '>=', $from)
            ->whereDate('refunded_at', '<=', $to)
            ->orderBy('refunded_at')->get();
        $deposits = PatientDeposit::with(['patient:id,mrn,first_name,middle_name,last_name',
            'receiver:id,name', 'shift:id,shift_number'])
            ->where('status', 'posted')
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to)
            ->orderBy('received_at')->get();

        $byMethod = $payments->groupBy('method')
            ->map(fn ($g, $m) => ['method' => $m, 'count' => $g->count(), 'total' => (float) $g->sum('amount')])
            ->sortBy('method')->values()->all();
        $byCashier = $payments->groupBy('received_by')
            ->map(fn ($g) => [
                'cashier' => $g->first()->receivedBy?->name,
                'shift' => $g->first()->shift?->shift_number,
                'receipts' => $g->count(),
                'total' => (float) $g->sum('amount'),
            ])->sortBy('cashier')->values()->all();
        $rows = $payments->map(fn (Payment $p) => [
            'receipt' => $p->receipt_number,
            'invoice' => $p->invoice?->invoice_number,
            'patient' => $p->invoice?->patient?->fullName() ?? 'Walk-in sale',
            'amount' => (float) $p->amount,
            'method' => $p->method,
            'reference' => $p->reference,
            'cashier' => $p->receivedBy?->name,
            'shift' => $p->shift?->shift_number,
            'at' => $p->received_at?->toDateTimeString(),
        ])->all();
        $refundRows = $refunds->map(fn (Refund $r) => [
            'voucher' => $r->refund_number,
            'invoice' => $r->invoice?->invoice_number,
            'amount' => (float) $r->amount,
            'method' => $r->method,
            'cashier' => $r->refundedBy?->name,
            'shift' => $r->shift?->shift_number,
            'reason' => $r->reason,
            'at' => $r->refunded_at?->toDateTimeString(),
        ])->all();
        $depositRows = $deposits->map(fn (PatientDeposit $d) => [
            'number' => $d->deposit_number,
            'patient' => $d->patient?->fullName(),
            'amount' => (float) $d->amount,
            'method' => $d->method,
            'cashier' => $d->receiver?->name,
            'shift' => $d->shift?->shift_number,
            'at' => $d->received_at?->toDateTimeString(),
        ])->all();

        $stats = [
            'collected' => (float) $payments->sum('amount'),
            'receipts' => $payments->count(),
            'refunded' => (float) $refunds->sum('amount'),
            'deposits_taken' => (float) $deposits->sum('amount'),
            'net' => round((float) $payments->sum('amount') - (float) $refunds->sum('amount'), 2),
        ];

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'billing', pageKey: 'B9.9',
                reason: "Collection CSV exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("collection-{$from}_to_{$to}.csv", [
                ['receipt', 'invoice', 'patient', 'amount', 'method', 'reference', 'cashier', 'shift', 'time'],
                ...array_map(fn ($r) => [
                    $r['receipt'], $r['invoice'], $r['patient'], $r['amount'],
                    $r['method'], $r['reference'], $r['cashier'], $r['shift'], $r['at'],
                ], $rows),
            ]);
        }

        AuditLogger::record('view', null, module: 'billing', pageKey: 'B9.9',
            reason: "Collection viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Billing/DailyCollection', [
            'filters' => ['from' => $from, 'to' => $to],
            'rows' => $rows,
            'refunds' => $refundRows,
            'deposits' => $depositRows,
            'byMethod' => $byMethod,
            'byCashier' => $byCashier,
            'stats' => $stats,
        ]);
    }

    /** The -export route lands here under B9.9.export. */
    public function dailyCollectionExport(Request $request): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->dailyCollection($request);
    }

    /** B9.10 — outstanding / debtors: open balances aged by raised date. */
    public function debtors(Request $request): Response|StreamedResponse
    {
        $from = $request->date('from')?->toDateString();
        $asOf = $request->date('to')?->toDateString() ?? today()->toDateString();

        $invoices = Invoice::with(['patient:id,mrn,first_name,middle_name,last_name,phone',
            'patientSponsor.sponsor:id,name'])
            ->whereIn('status', ['unpaid', 'part_paid'])
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->whereDate('created_at', '<=', $asOf)
            ->whereRaw('(total - paid_total) > 0.004')
            ->orderBy('created_at')->get();

        $rows = $invoices->map(function (Invoice $inv) use ($asOf) {
            $age = max(0, $inv->created_at->startOfDay()->diffInDays(\Carbon\Carbon::parse($asOf)));
            $bucket = $age <= 30 ? '0-30' : ($age <= 60 ? '31-60' : ($age <= 90 ? '61-90' : '90+'));

            return [
                'id' => $inv->id,
                'number' => $inv->invoice_number,
                'patient' => $inv->patient?->fullName() ?? 'Walk-in sale',
                'mrn' => $inv->patient?->mrn,
                'phone' => $inv->patient?->phone,
                'payer' => $inv->payer,
                'sponsor' => $inv->patientSponsor?->sponsor?->name,
                'raised_at' => $inv->created_at?->toDateString(),
                'age_days' => $age,
                'bucket' => $bucket,
                'total' => (float) $inv->total,
                'paid' => (float) $inv->paid_total,
                'due' => $inv->balanceDue(),
            ];
        });

        $buckets = collect(['0-30', '31-60', '61-90', '90+'])
            ->mapWithKeys(fn ($b) => [$b => [
                'count' => $rows->where('bucket', $b)->count(),
                'due' => round((float) $rows->where('bucket', $b)->sum('due'), 2),
            ]])->all();
        $stats = [
            'invoices' => $rows->count(),
            'outstanding' => round((float) $rows->sum('due'), 2),
            'patient' => round((float) $rows->where('payer', 'patient')->sum('due'), 2),
            'sponsor' => round((float) $rows->where('payer', 'sponsor')->sum('due'), 2),
            'buckets' => $buckets,
        ];

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'billing', pageKey: 'B9.10',
                reason: "Debtors CSV exported as of {$asOf}", user: $request->user());

            return $this->streamCsv("debtors-{$asOf}.csv", [
                ['invoice', 'patient', 'mrn', 'payer', 'sponsor', 'raised', 'age_days', 'bucket', 'total', 'paid', 'due'],
                ...$rows->map(fn ($r) => [
                    $r['number'], $r['patient'], $r['mrn'], $r['payer'], $r['sponsor'],
                    $r['raised_at'], $r['age_days'], $r['bucket'], $r['total'], $r['paid'], $r['due'],
                ])->all(),
            ]);
        }

        AuditLogger::record('view', null, module: 'billing', pageKey: 'B9.10',
            reason: "Debtors list viewed as of {$asOf}", user: $request->user());

        return Inertia::render('Billing/Debtors', [
            'as_of' => $asOf,
            'filters' => ['from' => $from, 'to' => $asOf],
            'rows' => $rows->all(),
            'stats' => $stats,
        ]);
    }

    /** The -export route lands here under B9.10.export. */
    public function debtorsExport(Request $request): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->debtors($request);
    }

    /** B14.5 — consolidated revenue: the accrual rollup B9.9 (cash) and
     *  B9.10 (aging) don't give — billed by service line and payer,
     *  collections, discounts, and the window's open balance. */
    public function revenue(Request $request, RevenueReportService $svc): Response|StreamedResponse
    {
        [$from, $to] = ReportRange::resolve($request->input('from'), $request->input('to'));
        $report = $svc->report($from, $to);

        if ($request->boolean('export')) {
            AuditLogger::record('export', null, module: 'reporting', pageKey: 'B14.5',
                reason: "Revenue report exported for {$from}–{$to}", user: $request->user());

            return $this->streamCsv("revenue-{$from}_to_{$to}.csv", $svc->exportRows($report));
        }

        AuditLogger::record('view', null, module: 'reporting', pageKey: 'B14.5',
            reason: "Revenue report viewed for {$from}–{$to}", user: $request->user());

        return Inertia::render('Reports/Revenue', [
            'filters' => ['from' => $from, 'to' => $to],
            'report' => $report,
        ]);
    }

    /** The -export route lands here under B14.5.export. */
    public function revenueExport(Request $request, RevenueReportService $svc): Response|StreamedResponse
    {
        $request->merge(['export' => true]);

        return $this->revenue($request, $svc);
    }
}
