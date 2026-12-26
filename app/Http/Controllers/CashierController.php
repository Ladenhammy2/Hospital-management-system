<?php

namespace App\Http\Controllers;

use App\Models\Dispensation;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PrintTemplate;
use App\Models\Refund;
use App\Models\RefundReason;
use App\Services\AuditLogger;
use App\Services\CashierShiftService;
use App\Services\ChargeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B9.3 — Payment Collection / Receipts. The cashier surface for the
 *  invoice core dispensing seeds (I-4): find an open invoice → record
 *  payment (cash|mobile|card|bank, external reference where the method
 *  needs one) → printed receipt. All writes go through ChargeService
 *  (K-4) — locking, overpay/cancelled guards, RCP sequence, status
 *  roll and audit live there. Tenant scopes resolve every invoice and
 *  payment in the actor's branch automatically (S-2); the permission
 *  middleware logs denials (U-2). F-6 (B9.8) shift binding is strict:
 *  collect/refund reject when the actor holds no open cashier shift. */
class CashierController extends Controller
{
    // ---------------- worklist ----------------

    public function index(Request $request): Response
    {
        $user = $request->user();
        $status = $request->string('status')->toString() ?: 'open';
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $query = Invoice::with(['patient:id,mrn,first_name,middle_name,last_name,dob,gender_id', 'patient.gender:id,name'])
            // B9.12 — sponsor-papered bills settle through claims on the
            // Later Billing desk, never at the till (ChargeService);
            // a patient still holding CURRENT coverage is hidden even
            // before papering, until billing releases the bill to the
            // till (collect_at_till).
            ->tillVisible()
            ->when($status === 'open', fn ($s) => $s->whereIn('status', ['unpaid', 'part_paid']))
            ->when(in_array($status, Invoice::STATUSES, true), fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('invoice_number', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(200);

        $invoices = $query->get();
        $buyerNames = $this->buyerNames($invoices);

        $rows = $invoices->map(fn (Invoice $inv) => [
            'id' => $inv->id,
            'number' => $inv->invoice_number,
            'patient' => $inv->patient?->fullName()
                ?? $buyerNames["{$inv->source_type}:{$inv->source_id}"]
                ?? 'Walk-in sale',
            'mrn' => $inv->patient?->mrn,
            'source' => $inv->source_type ?? 'manual',
            'raised_at' => $inv->created_at?->toDateTimeString(),
            'total' => (float) $inv->total,
            'paid' => (float) $inv->paid_total,
            'due' => $inv->balanceDue(),
            'status' => $inv->status,
        ]);

        return Inertia::render('Payments/Index', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'open' => Invoice::tillVisible()
                    ->whereIn('status', ['unpaid', 'part_paid'])->count(),
                'outstanding' => (float) Invoice::tillVisible()
                    ->whereIn('status', ['unpaid', 'part_paid'])
                    ->selectRaw('COALESCE(SUM(total - paid_total),0) as due')->value('due'),
                'today' => (float) Payment::where('status', 'posted')
                    ->whereDate('received_at', today())->sum('amount'),
            ],
        ]);
    }

    // ---------------- invoice detail ----------------

    public function show(Request $request, Invoice $invoice, ChargeService $charges,
        CashierShiftService $shifts): Response
    {
        $user = $request->user();
        $invoice->load([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id,phone',
            'patient.gender:id,name',
            'items' => fn ($q) => $q->orderBy('id'),
            'payments' => fn ($q) => $q->orderByDesc('id'),
            'payments.receivedBy:id,name',
            'refunds' => fn ($q) => $q->orderByDesc('id'),
            'refunds.refundedBy:id,name',
        ]);

        // U-2 — a cashier reading a patient's bill is a patient-record read.
        AuditLogger::record('read', $invoice, new: [
            'invoice' => $invoice->invoice_number, 'patient' => $invoice->patient?->mrn,
        ], module: 'billing', pageKey: 'B9.3', user: $user);

        $source = null;
        if ($invoice->source_type === 'dispensation' && $invoice->source_id) {
            $source = Dispensation::whereKey($invoice->source_id)
                ->value('dispensation_number');
        } elseif ($invoice->source_type === 'imaging_order' && $invoice->source_id) {
            $source = "Imaging order #{$invoice->source_id}";
        } elseif ($invoice->source_type === 'procedure_order' && $invoice->source_id) {
            $source = "Procedure order #{$invoice->source_id}";
        }

        return Inertia::render('Payments/Show', [
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'payer' => $invoice->payer,
                'total' => (float) $invoice->total,
                'paid' => (float) $invoice->paid_total,
                'due' => $invoice->balanceDue(),
                // B9.7 — money held above the bill (returns credit).
                'refundable' => $charges->refundableBalance($invoice),
                'raised_at' => $invoice->created_at?->toDateTimeString(),
                'source' => $invoice->source_type ?? 'manual',
                'source_number' => $source,
                'patient' => $invoice->patient ? [
                    'name' => $invoice->patient->fullName(),
                    'mrn' => $invoice->patient->mrn,
                    'age' => $invoice->patient->ageLabel(),
                    'sex' => $invoice->patient->gender?->name,
                ] : null,
            ],
            'items' => $invoice->items->map(fn ($i) => [
                'id' => $i->id,
                'description' => $i->description,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'total' => (float) $i->total,
                'price_unresolved' => (bool) $i->price_unresolved,
            ])->all(),
            'payments' => $invoice->payments->map(fn (Payment $p) => [
                'id' => $p->id,
                'receipt' => $p->receipt_number,
                'amount' => (float) $p->amount,
                'method' => $p->method,
                'reference' => $p->reference,
                'received_by' => $p->receivedBy?->name,
                'received_at' => $p->received_at?->toDateTimeString(),
                'status' => $p->status,
                'reversed_reason' => $p->reversed_reason,
                // Z-4 convenience flag — the service enforces it too.
                'can_reverse' => $p->status === 'posted' && (int) $p->received_by !== (int) $user->id,
            ])->all(),
            'refunds' => $invoice->refunds->map(fn (Refund $r) => [
                'id' => $r->id,
                'number' => $r->refund_number,
                'amount' => (float) $r->amount,
                'method' => $r->method,
                'reference' => $r->reference,
                'reason' => $r->reason,
                'refunded_by' => $r->refundedBy?->name,
                'refunded_at' => $r->refunded_at?->toDateTimeString(),
                'status' => $r->status,
                'reversed_reason' => $r->reversed_reason,
                // Z-4 convenience flag — the service enforces it too.
                'can_reverse' => $r->status === 'posted' && (int) $r->refunded_by !== (int) $user->id,
            ])->all(),
            // A9.6 — method list + reference flags come from the
            // per-company settings (unconfigured = built-in defaults).
            'paymentMethods' => Payment::methodOptions($user->company_id),
            'referenceRequired' => Payment::referenceRequired($user->company_id),
            // A9.16 — the refund dialog draws its reason list; an empty
            // master falls back to free text in the form.
            'refundReasons' => RefundReason::forBranch($user->branch_id)
                ->where('active', true)->orderBy('display_order')->orderBy('name')
                ->pluck('name'),
            // V-13 — gateway requests raised on this invoice + whether
            // the channel is configured at all.
            'gateway' => [
                'enabled' => \App\Services\PaymentGateway::config($user->company_id)['enabled'],
                'requests' => \App\Models\PaymentRequest::where('invoice_id', $invoice->id)
                    ->orderByDesc('id')->get()
                    ->map(fn ($r) => [
                        'id' => $r->id, 'ref' => $r->provider_ref,
                        'amount' => (float) $r->amount, 'status' => $r->status,
                        'phone' => $r->payer_phone,
                        'initiated_at' => $r->initiated_at?->toDateTimeString(),
                        'last_error' => $r->last_error,
                    ])->all(),
            ],
            // F-6 — collection only runs inside an open shift.
            'openShift' => fn () => $shifts->openShiftFor($user)
                ?->only('id', 'shift_number', 'counter', 'opened_at'),
        ]);
    }

    // ---------------- collect ----------------

    public function collect(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        $cid = $request->user()->company_id;
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(Payment::enabledMethods($cid))],
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::requiredIf(fn () => in_array($request->input('method'), Payment::referenceRequired($cid), true)),
            ],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ], [
            'reference.required' => 'A transaction reference is required for this payment method.',
        ]);

        $payment = $charges->recordPayment(
            $invoice, (float) $data['amount'], $data['method'], $request->user(),
            $data['reference'] ?? null, $data['client_ref'] ?? null
        );

        // Land on the receipt — it is the confirmation (RCP number,
        // F-9 print counting) and carries a back-to-invoice link.
        return to_route('payments.receipt', $payment)
            ->with('success', "Payment {$payment->receipt_number} recorded.");
    }

    // ---------------- V-13 — outbound gateway request ----------------

    /** Push a payment request at the provider — settlement lands via
     *  the callback, never here. */
    public function requestGateway(Request $request, Invoice $invoice, \App\Services\PaymentGateway $gateway): RedirectResponse
    {
        $data = $request->validate([
            'payer_phone' => ['nullable', 'string', 'max:30'],
        ]);

        $req = $gateway->initiate($invoice, $data['payer_phone'] ?? null, $request->user());

        return back()->with($req->status === 'failed' ? 'error' : 'success',
            $req->status === 'failed'
                ? "Gateway request {$req->provider_ref} failed — {$req->last_error}"
                : "Payment request {$req->provider_ref} sent — awaiting the provider's callback.");
    }

    // ---------------- reversal (F-1) ----------------

    public function reverse(Request $request, Payment $payment, ChargeService $charges): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        $charges->reversePayment($payment, $data['reason'], $request->user());

        return back()->with('success', "Receipt {$payment->receipt_number} reversed.");
    }

    // ---------------- B9.7 — refunds ----------------

    /** Pay out the invoice's credit balance to the patient. */
    public function refund(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        $cid = $request->user()->company_id;
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(Payment::enabledMethods($cid))],
            'reference' => [
                'nullable', 'string', 'max:60',
                Rule::requiredIf(fn () => in_array($request->input('method'), Payment::referenceRequired($cid), true)),
            ],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'client_ref' => ['nullable', 'string', 'max:64'],
        ], [
            'reference.required' => 'A transaction reference is required for this refund method.',
        ]);

        $refund = $charges->issueRefund(
            $invoice, (float) $data['amount'], $data['method'], $data['reason'], $request->user(),
            $data['reference'] ?? null, $data['client_ref'] ?? null
        );

        // Land on the voucher — same F-9 confirmation as the receipt.
        return to_route('refunds.receipt', $refund)
            ->with('success', "Refund {$refund->refund_number} issued.");
    }

    public function reverseRefund(Request $request, Refund $refund, ChargeService $charges): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        $charges->reverseRefund($refund, $data['reason'], $request->user());

        return back()->with('success', "Refund {$refund->refund_number} reversed.");
    }

    /** The refund voucher — F-9 counted, reprints render COPY. */
    public function refundReceipt(Request $request, Refund $refund): Response
    {
        $refund->load([
            'invoice:id,invoice_number,patient_id,total,paid_total,status,created_at',
            'invoice.patient:id,mrn,first_name,middle_name,last_name',
            'refundedBy:id,name',
        ]);

        $refund->increment('printed_count');
        AuditLogger::record('print', $refund, new: [
            'refund' => $refund->refund_number,
            'copy' => $refund->printed_count > 1,
        ], module: 'billing', pageKey: 'B9.7', user: $request->user(),
            reason: "Refund voucher {$refund->refund_number} printed");

        return Inertia::render('Payments/RefundReceipt', [
            'copy' => $refund->printed_count > 1,
            'template' => PrintTemplate::forDoc('refund_receipt')?->toDoc(),
            'refund' => [
                'number' => $refund->refund_number,
                'status' => $refund->status,
                'invoice_id' => $refund->invoice->id,
                'invoice' => $refund->invoice->invoice_number,
                'patient' => $refund->invoice->patient?->fullName() ?? 'Walk-in sale',
                'mrn' => $refund->invoice->patient?->mrn,
                'amount' => (float) $refund->amount,
                'method' => $refund->method,
                'reference' => $refund->reference,
                'reason' => $refund->reason,
                'refunded_by' => $refund->refundedBy?->name,
                'refunded_at' => $refund->refunded_at?->toDateTimeString(),
                'reversed_reason' => $refund->reversed_reason,
            ],
        ]);
    }

    // ---------------- receipt (F-9) ----------------

    public function receipt(Request $request, Payment $payment): Response
    {
        $payment->load([
            'invoice:id,invoice_number,patient_id,total,paid_total,status,created_at',
            'invoice.patient:id,mrn,first_name,middle_name,last_name',
            'invoice.items' => fn ($q) => $q->orderBy('id'),
            'receivedBy:id,name',
        ]);

        // F-9 — count every print; reprints render as COPY.
        $payment->increment('printed_count');
        AuditLogger::record('print', $payment, new: [
            'receipt' => $payment->receipt_number,
            'copy' => $payment->fresh()->printed_count > 1,
        ], module: 'billing', pageKey: 'B9.3', user: $request->user());

        return Inertia::render('Payments/Receipt', [
            'copy' => $payment->printed_count > 1,
            'template' => PrintTemplate::forDoc('payment_receipt')?->toDoc(),
            'receipt' => [
                'number' => $payment->receipt_number,
                'invoice_id' => $payment->invoice->id,
                'invoice' => $payment->invoice->invoice_number,
                'patient' => $payment->invoice->patient?->fullName() ?? 'Walk-in sale',
                'mrn' => $payment->invoice->patient?->mrn,
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'received_by' => $payment->receivedBy?->name,
                'received_at' => $payment->received_at?->toDateTimeString(),
                'invoice_total' => (float) $payment->invoice->total,
                'invoice_paid' => (float) $payment->invoice->paid_total,
                'invoice_status' => $payment->invoice->status,
            ],
            'items' => $payment->invoice->items->map(fn ($i) => [
                'description' => $i->description,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'total' => (float) $i->total,
            ])->all(),
        ]);
    }

    /** Anonymous-buyer invoices have no patient — the buyer name lives
     *  on the source document (B8.3 dispensation, B7.6 imaging order,
     *  B4.7 procedure order).
     *  Keyed `source_type:id` — ids collide across source tables. */
    protected function buyerNames(\Illuminate\Support\Collection $invoices): array
    {
        $anon = $invoices->whereNull('patient_id');
        $dispIds = $anon->where('source_type', 'dispensation')->pluck('source_id')->filter()->all();
        $imgIds = $anon->where('source_type', 'imaging_order')->pluck('source_id')->filter()->all();
        $procIds = $anon->where('source_type', 'procedure_order')->pluck('source_id')->filter()->all();

        return array_merge(
            $dispIds
                ? Dispensation::whereIn('id', $dispIds)->pluck('buyer_name', 'id')
                    ->mapWithKeys(fn ($n, $id) => ["dispensation:{$id}" => $n])->all()
                : [],
            $imgIds
                ? \App\Models\ImagingOrder::whereIn('id', $imgIds)->pluck('buyer_name', 'id')
                    ->mapWithKeys(fn ($n, $id) => ["imaging_order:{$id}" => $n])->all()
                : [],
            $procIds
                ? \App\Models\ProcedureOrder::whereIn('id', $procIds)->pluck('buyer_name', 'id')
                    ->mapWithKeys(fn ($n, $id) => ["procedure_order:{$id}" => $n])->all()
                : [],
        );
    }
}
