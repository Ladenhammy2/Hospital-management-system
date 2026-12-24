<?php

namespace App\Services;

use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Models\PatientDeposit;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use Illuminate\Support\Carbon;

/** B12.2 — Accounts Receivable and Accounts Payable aging report service.
 *  F-10: All balances and aging brackets are strictly derived from ledger documents. */
class ArApReportService
{
    public function aging(int $companyId, ?string $asOf = null, ?int $branchId = null): array
    {
        $asOfDate = $asOf ? Carbon::parse($asOf)->toDateString() : now()->toDateString();
        $asOfCarbon = Carbon::parse($asOfDate)->startOfDay();

        // 1. Patient AR — open invoices
        $patientInvoices = Invoice::query()
            ->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('status', ['unpaid', 'part_paid'])
            ->whereDate('created_at', '<=', $asOfDate)
            ->whereRaw('(total - paid_total) > 0.004')
            ->with('patient:id,mrn,first_name,middle_name,last_name,phone')
            ->orderBy('created_at')
            ->get();

        $patientRows = $patientInvoices->map(function (Invoice $inv) use ($asOfCarbon) {
            $age = max(0, (int) $inv->created_at->startOfDay()->diffInDays($asOfCarbon));
            $bucket = $age <= 30 ? 'current' : ($age <= 60 ? '31_60' : ($age <= 90 ? '61_90' : '90_plus'));
            $due = round((float) $inv->total - (float) $inv->paid_total, 2);

            return [
                'id' => $inv->id,
                'number' => $inv->invoice_number,
                'debtor' => $inv->patient ? $inv->patient->full_name : 'Walk-in Customer',
                'mrn' => $inv->patient?->mrn,
                'phone' => $inv->patient?->phone,
                'date' => $inv->created_at?->toDateString(),
                'total' => (float) $inv->total,
                'paid' => (float) $inv->paid_total,
                'due' => $due,
                'age_days' => $age,
                'bucket' => $bucket,
            ];
        })->values();

        $patientBuckets = [
            'current' => (float) $patientRows->where('bucket', 'current')->sum('due'),
            '31_60' => (float) $patientRows->where('bucket', '31_60')->sum('due'),
            '61_90' => (float) $patientRows->where('bucket', '61_90')->sum('due'),
            '90_plus' => (float) $patientRows->where('bucket', '90_plus')->sum('due'),
            'total' => (float) $patientRows->sum('due'),
        ];

        // 2. Insurer AR — submitted claims awaiting settlement
        $claims = InsuranceClaim::query()
            ->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('status', ['submitted', 'queried', 'part_paid'])
            ->whereDate('created_at', '<=', $asOfDate)
            ->with('sponsor:id,name')
            ->orderBy('created_at')
            ->get();

        $insurerRows = $claims->map(function (InsuranceClaim $c) use ($asOfCarbon) {
            $age = max(0, (int) $c->created_at->startOfDay()->diffInDays($asOfCarbon));
            $bucket = $age <= 30 ? 'current' : ($age <= 60 ? '31_60' : ($age <= 90 ? '61_90' : '90_plus'));
            $claimed = (float) $c->claimed_amount;
            $remitted = (float) $c->amountPaid();
            $due = max(0.0, round($claimed - $remitted, 2));

            return [
                'id' => $c->id,
                'number' => $c->claim_number,
                'debtor' => $c->sponsor?->name ?? 'Unknown Insurer',
                'date' => $c->created_at?->toDateString(),
                'total' => $claimed,
                'paid' => $remitted,
                'due' => $due,
                'age_days' => $age,
                'bucket' => $bucket,
            ];
        })->filter(fn ($r) => $r['due'] > 0.005)->values();

        $insurerBuckets = [
            'current' => (float) $insurerRows->where('bucket', 'current')->sum('due'),
            '31_60' => (float) $insurerRows->where('bucket', '31_60')->sum('due'),
            '61_90' => (float) $insurerRows->where('bucket', '61_90')->sum('due'),
            '90_plus' => (float) $insurerRows->where('bucket', '90_plus')->sum('due'),
            'total' => (float) $insurerRows->sum('due'),
        ];

        // 3. Supplier AP — matched invoices awaiting payment
        $supplierInvoices = SupplierInvoice::query()
            ->where('company_id', $companyId)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('status', 'matched')
            ->whereDate('invoice_date', '<=', $asOfDate)
            ->with('supplier:id,name')
            ->orderBy('invoice_date')
            ->get();

        $supplierRows = $supplierInvoices->map(function (SupplierInvoice $sinv) use ($asOfCarbon) {
            $date = $sinv->invoice_date ?? $sinv->created_at;
            $age = max(0, (int) $date->startOfDay()->diffInDays($asOfCarbon));
            $bucket = $age <= 30 ? 'current' : ($age <= 60 ? '31_60' : ($age <= 90 ? '61_90' : '90_plus'));
            $due = round($sinv->balanceDue(), 2);

            return [
                'id' => $sinv->id,
                'number' => $sinv->sinv_number,
                'creditor' => $sinv->supplier?->name ?? 'Unknown Supplier',
                'date' => $date?->toDateString(),
                'total' => (float) $sinv->total,
                'paid' => (float) $sinv->paid_total,
                'due' => $due,
                'age_days' => $age,
                'bucket' => $bucket,
            ];
        })->filter(fn ($r) => $r['due'] > 0.005)->values();

        $supplierBuckets = [
            'current' => (float) $supplierRows->where('bucket', 'current')->sum('due'),
            '31_60' => (float) $supplierRows->where('bucket', '31_60')->sum('due'),
            '61_90' => (float) $supplierRows->where('bucket', '61_90')->sum('due'),
            '90_plus' => (float) $supplierRows->where('bucket', '90_plus')->sum('due'),
            'total' => (float) $supplierRows->sum('due'),
        ];

        // Memo: Open deposits held
        $openDepositsTotal = (float) PatientDeposit::query()
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->get()
            ->sum(fn (PatientDeposit $d) => $d->remaining());

        // Memo: Unsettled supplier return credits
        $openCreditsTotal = (float) SupplierReturn::query()
            ->where('company_id', $companyId)
            ->where('status', 'dispatched')
            ->get()
            ->sum(fn (SupplierReturn $r) => $r->creditOpen());

        $totalAr = round($patientBuckets['total'] + $insurerBuckets['total'], 2);
        $totalAp = round($supplierBuckets['total'], 2);

        return [
            'as_of' => $asOfDate,
            'summary' => [
                'patient_ar' => $patientBuckets['total'],
                'insurer_ar' => $insurerBuckets['total'],
                'total_ar' => $totalAr,
                'total_ap' => $totalAp,
                'net_working_capital' => round($totalAr - $totalAp, 2),
                'open_deposits_memo' => round($openDepositsTotal, 2),
                'supplier_credits_memo' => round($openCreditsTotal, 2),
            ],
            'patient_ar' => [
                'buckets' => $patientBuckets,
                'rows' => $patientRows,
            ],
            'insurer_ar' => [
                'buckets' => $insurerBuckets,
                'rows' => $insurerRows,
            ],
            'supplier_ap' => [
                'buckets' => $supplierBuckets,
                'rows' => $supplierRows,
            ],
        ];
    }
}
