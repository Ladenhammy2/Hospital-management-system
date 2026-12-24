<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\AuditLogger;
use App\Services\ProcurementService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B12.3 — Finance module Accounts Payable & Supplier Payments register. */
class FinanceSupplierPaymentController extends Controller
{
    public function __construct(private readonly ProcurementService $procurementService) {}

    /** GET /finance/supplier-payments — payment register + open AP worklist. */
    public function index(Request $request): Response
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $status = $request->query('status');

        $paymentsQuery = SupplierPayment::query()
            ->where('company_id', $companyId)
            ->with(['invoice.supplier:id,name', 'paidBy:id,name', 'bankAccount:id,name,bank_name'])
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('paid_at', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        $payments = $paymentsQuery->paginate(25)->withQueryString()->through(fn (SupplierPayment $p) => [
            'id' => $p->id,
            'payment_number' => $p->payment_number,
            'invoice_id' => $p->supplier_invoice_id,
            'invoice_number' => $p->invoice?->sinv_number,
            'supplier_name' => $p->invoice?->supplier?->name,
            'amount' => (float) $p->amount,
            'method' => $p->method,
            'bank_account' => $p->bankAccount?->name,
            'reference' => $p->reference,
            'status' => $p->status,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'paid_by' => $p->paidBy?->name,
            'is_payer' => (int) $p->paid_by === (int) Auth::id(),
        ]);

        // Open AP invoices ready for payment
        $openInvoices = SupplierInvoice::query()
            ->where('company_id', $companyId)
            ->where('status', 'matched')
            ->with('supplier:id,name')
            ->get()
            ->filter(fn (SupplierInvoice $i) => $i->balanceDue() > 0.005)
            ->map(fn (SupplierInvoice $i) => [
                'id' => $i->id,
                'number' => $i->sinv_number,
                'supplier_name' => $i->supplier?->name,
                'invoice_date' => $i->invoice_date?->toDateString(),
                'invoice_total' => (float) $i->total,
                'paid_total' => (float) $i->paid_total,
                'balance_due' => round($i->balanceDue(), 2),
            ])
            ->values();

        $bankAccounts = BankAccount::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'bank_name', 'account_number'])
            ->map(fn ($b) => [
                'id' => $b->id,
                'label' => "{$b->name} ({$b->bank_name} - {$b->account_number})",
            ]);

        $stats = [
            'total_paid' => (float) (clone $paymentsQuery)->where('status', 'posted')->sum('amount'),
            'open_ap_total' => (float) $openInvoices->sum('balance_due'),
            'open_invoices_count' => $openInvoices->count(),
        ];

        return Inertia::render('Finance/SupplierPayments/Index', [
            'payments' => $payments,
            'openInvoices' => $openInvoices,
            'bankAccounts' => $bankAccounts,
            'methods' => SupplierPayment::METHODS,
            'referenceRequired' => SupplierPayment::REFERENCE_REQUIRED,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
            ],
            'stats' => $stats,
        ]);
    }

    /** POST /finance/supplier-payments — disburse payment against open AP invoice. */
    public function store(Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $data = $request->validate([
            'supplier_invoice_id' => ['required', 'integer', Rule::exists('supplier_invoices', 'id')->where('company_id', $companyId)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'string', Rule::in(SupplierPayment::METHODS)],
            'bank_account_id' => ['nullable', 'integer', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::requiredIf(fn () => in_array($request->input('method'), SupplierPayment::REFERENCE_REQUIRED, true)),
            ],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ]);

        if (in_array($data['method'], ['bank', 'cheque'], true) && empty($data['bank_account_id'])) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'Select a bank account when paying via bank transfer or cheque.',
            ]);
        }

        $inv = SupplierInvoice::findOrFail($data['supplier_invoice_id']);

        $payment = $this->procurementService->payInvoice(
            $inv,
            (float) $data['amount'],
            $data['method'],
            $data['reference'] ?? null,
            $data['client_ref'] ?? null,
            $request->user(),
            ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null
        );

        return redirect()->route('finance.supplier-payments.index')
            ->with('success', "Payment {$payment->payment_number} of {$payment->amount} posted against invoice {$inv->sinv_number}.");
    }

    /** POST /finance/supplier-payments/{payment}/reverse — reverse posted payment (F-1, Z-4). */
    public function reverse(SupplierPayment $payment, Request $request): RedirectResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;
        abort_if($payment->company_id !== $companyId, 404);

        $data = $request->validate([
            'reason' => 'required|string|min:3|max:300',
        ]);

        $this->procurementService->reverseSupplierPayment($payment, $data['reason'], $request->user());

        return redirect()->route('finance.supplier-payments.index')
            ->with('success', "Supplier payment {$payment->payment_number} reversed.");
    }

    /** GET /finance/supplier-payments-export — streamed CSV. */
    public function export(Request $request): StreamedResponse
    {
        $companyId = TenantContext::companyId() ?? Auth::user()->company_id;

        $from = $request->query('from');
        $to = $request->query('to');
        $status = $request->query('status');

        $query = SupplierPayment::query()
            ->where('company_id', $companyId)
            ->with(['invoice.supplier:id,name', 'paidBy:id,name'])
            ->when($from, fn ($q) => $q->whereDate('paid_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('paid_at', '<=', $to))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('paid_at')
            ->orderBy('id');

        AuditLogger::record('export', null,
            new: ['module' => 'finance', 'from' => $from, 'to' => $to],
            module: 'finance', pageKey: 'B12.3', reason: 'Supplier payments CSV export'
        );

        $filename = 'supplier_payments_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Payment Number', 'Invoice Number', 'Supplier', 'Amount', 'Method', 'Reference', 'Status', 'Paid Date', 'Paid By']);

            $query->chunk(200, function ($payments) use ($handle) {
                foreach ($payments as $p) {
                    fputcsv($handle, [
                        $p->payment_number,
                        $p->invoice?->sinv_number,
                        $p->invoice?->supplier?->name,
                        (float) $p->amount,
                        $p->method,
                        $p->reference,
                        $p->status,
                        $p->paid_at?->toDateString(),
                        $p->paidBy?->name,
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
