<?php

namespace App\Http\Controllers;

use App\Models\DepositApplication;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientDeposit;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ServiceItem;
use App\Services\AuditLogger;
use App\Services\ChargeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B9.1 — bill / invoice creation: the billing-domain record surface.
 *  Every invoice lives here regardless of origin (manual bill, visit
 *  auto-charge, dispensation) — this is the document view: lines, payer,
 *  discounts, claim, deposit applications, and the billing verbs
 *  (add line, assign payer, request discount, prepare claim, cancel).
 *  Collection itself stays on the cashier desk (B9.3). */
class BillingController extends Controller
{
    // ---------------- index ----------------

    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString() ?: 'all';
        $payer = $request->string('payer')->toString() ?: 'all';
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $rows = Invoice::with(['patient:id,mrn,first_name,middle_name,last_name',
            'patientSponsor.sponsor:id,name', 'claim:id,invoice_id,status'])
            ->when($status !== 'all', fn ($s) => $s->where('status', $status))
            ->when($payer !== 'all', fn ($s) => $s->where('payer', $payer))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('invoice_number', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'number' => $inv->invoice_number,
                'patient' => $inv->patient?->fullName() ?? 'Walk-in sale',
                'mrn' => $inv->patient?->mrn,
                'source' => $inv->source_type ?? 'manual',
                'payer' => $inv->payer,
                'sponsor' => $inv->patientSponsor?->sponsor?->name,
                'claim' => $inv->claim?->status,
                'raised_at' => $inv->created_at?->toDateTimeString(),
                'total' => (float) $inv->total,
                'paid' => (float) $inv->paid_total,
                'due' => $inv->balanceDue(),
                'status' => $inv->status,
            ]);

        return Inertia::render('Billing/Invoices', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'payer' => $payer, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'open' => Invoice::whereIn('status', ['unpaid', 'part_paid'])->count(),
                'outstanding' => (float) Invoice::whereIn('status', ['unpaid', 'part_paid'])
                    ->where('payer', 'patient')
                    ->selectRaw('COALESCE(SUM(total - paid_total),0) as due')->value('due'),
                'sponsor_ar' => (float) Invoice::whereIn('status', ['unpaid', 'part_paid'])
                    ->where('payer', 'sponsor')
                    ->selectRaw('COALESCE(SUM(total - paid_total),0) as due')->value('due'),
                'raised_today' => (float) Invoice::whereDate('created_at', today())->sum('total'),
            ],
        ]);
    }

    // ---------------- create ----------------

    public function create(Request $request): Response
    {
        return Inertia::render('Billing/InvoiceCreate', [
            'serviceOptions' => ServiceItem::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (ServiceItem $s) => ['value' => $s->id, 'label' => "{$s->code} — {$s->name}"]),
        ]);
    }

    /** Patient picker feed — facility-scoped, minimal fields (S-13, P-6). */
    public function patientSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = strlen($q) >= 2
            ? Patient::query()->whereNull('merged_into_id')
                ->where(fn ($w) => $w
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%"))
                ->orderByDesc('registered_at')
                ->limit(10)
                ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone'])
                ->map(fn (Patient $p) => [
                    'id' => $p->id, 'mrn' => $p->mrn,
                    'first_name' => $p->first_name, 'last_name' => $p->last_name,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        return response()->json(['rows' => $rows]);
    }

    public function store(Request $request, ChargeService $charges): RedirectResponse
    {
        $data = $request->validate($this->invoiceRules($request->user()));

        try {
            $invoice = $charges->createManualInvoice($data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return to_route('billing.invoices.index', $invoice)
            ->with('success', "Invoice {$invoice->invoice_number} raised.");
    }

    // ---------------- show ----------------

    public function show(Request $request, Invoice $invoice): Response
    {
        $user = $request->user();
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);

        $invoice->load([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id,phone,patient_category_id',
            'patient.gender:id,name',
            'items' => fn ($q) => $q->orderBy('id'),
            'items.serviceItem:id,code,name',
            'payments' => fn ($q) => $q->orderByDesc('id'),
            'payments.receivedBy:id,name',
            'refunds' => fn ($q) => $q->orderByDesc('id'),
            'discounts' => fn ($q) => $q->orderByDesc('id'),
            'discounts.requestedBy:id,name', 'discounts.approvedBy:id,name',
            'claim.sponsor:id,name', 'claim.preparedBy:id,name', 'claim.submittedBy:id,name',
            'patientSponsor.sponsor:id,name',
        ]);

        AuditLogger::record('read', $invoice, new: [
            'invoice' => $invoice->invoice_number, 'patient' => $invoice->patient?->mrn,
        ], module: 'billing', pageKey: 'B9.1', user: $user);

        // B9.5 — the patient's in-force coverage feeds the payer pick.
        $coverages = $invoice->patient
            ? PatientSponsor::with('sponsor:id,name')
                ->where('patient_id', $invoice->patient_id)->current()->get()
                ->map(fn (PatientSponsor $l) => [
                    'id' => $l->id, 'sponsor' => $l->sponsor?->name,
                    'membership' => $l->member_no ?? $l->policy_no,
                    'primary' => (bool) $l->is_primary,
                ])->all()
            : [];

        // B9.11 — open deposits with money left feed the apply card.
        $deposits = $invoice->patient
            ? PatientDeposit::with('applications')->where('patient_id', $invoice->patient_id)
                ->where('status', 'posted')->get()
                ->map(fn (PatientDeposit $d) => [
                    'id' => $d->id, 'number' => $d->deposit_number,
                    'remaining' => $d->remaining(),
                    'received_at' => $d->received_at?->toDateString(),
                ])->filter(fn ($d) => $d['remaining'] > 0.004)->values()->all()
            : [];

        return Inertia::render('Billing/InvoiceShow', [
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'payer' => $invoice->payer,
                'coverage' => $invoice->patientSponsor ? [
                    'id' => $invoice->patientSponsor->id,
                    'sponsor' => $invoice->patientSponsor->sponsor?->name,
                    'membership' => $invoice->patientSponsor->member_no ?? $invoice->patientSponsor->policy_no,
                ] : null,
                'total' => (float) $invoice->total,
                'paid' => (float) $invoice->paid_total,
                'due' => $invoice->balanceDue(),
                'raised_at' => $invoice->created_at?->toDateTimeString(),
                'source' => $invoice->source_type ?? 'manual',
                'visit' => $invoice->visit?->visit_number,
                'patient' => $invoice->patient ? [
                    'id' => $invoice->patient->id,
                    'name' => $invoice->patient->fullName(),
                    'mrn' => $invoice->patient->mrn,
                    'age' => $invoice->patient->ageLabel(),
                    'sex' => $invoice->patient->gender?->name,
                ] : null,
            ],
            'items' => $invoice->items->map(fn ($i) => [
                'id' => $i->id,
                'description' => $i->description,
                'service' => $i->serviceItem?->name,
                'billing_tag' => $i->billing_tag,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'total' => (float) $i->total,
                'price_unresolved' => (bool) $i->price_unresolved,
                'source' => $i->source_type,
            ])->all(),
            'discounts' => $invoice->discounts->map(fn ($d) => [
                'id' => $d->id, 'kind' => $d->kind, 'mode' => $d->mode,
                'value' => (float) $d->value, 'amount' => (float) $d->amount,
                'reason' => $d->reason, 'status' => $d->status,
                'requested_by' => $d->requestedBy?->name,
                'requested_by_id' => $d->requested_by,
                'approved_by' => $d->approvedBy?->name,
                'decided_at' => $d->decided_at?->toDateTimeString(),
                'decision_note' => $d->decision_note,
            ])->all(),
            'claim' => $invoice->claim ? [
                'id' => $invoice->claim->id,
                'number' => $invoice->claim->claim_number,
                'status' => $invoice->claim->status,
                'amount' => (float) $invoice->claim->amount,
                'sponsor' => $invoice->claim->sponsor?->name,
                'prepared_by' => $invoice->claim->preparedBy?->name,
                'submitted_by' => $invoice->claim->submittedBy?->name,
                'submitted_at' => $invoice->claim->submitted_at?->toDateTimeString(),
                'notes' => $invoice->claim->notes,
            ] : null,
            'payments' => $invoice->payments->map(fn (Payment $p) => [
                'id' => $p->id, 'receipt' => $p->receipt_number,
                'amount' => (float) $p->amount, 'method' => $p->method,
                'reference' => $p->reference,
                'received_by' => $p->receivedBy?->name,
                'received_at' => $p->received_at?->toDateTimeString(),
                'status' => $p->status,
            ])->all(),
            'applications' => DepositApplication::with('deposit:id,deposit_number')
                ->where('invoice_id', $invoice->id)->orderByDesc('id')->get()
                ->map(fn (DepositApplication $a) => [
                    'id' => $a->id, 'deposit' => $a->deposit?->deposit_number,
                    'amount' => (float) $a->amount,
                    'applied_at' => $a->applied_at?->toDateTimeString(),
                ])->all(),
            'coverages' => $coverages,
            'deposits' => $deposits,
            'serviceOptions' => ServiceItem::forBranch($user->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (ServiceItem $s) => ['value' => $s->id, 'label' => "{$s->code} — {$s->name}"]),
        ]);
    }

    // ---------------- verbs ----------------

    /** B9.1 — add a line to an open bill (F-4 reason mandatory). */
    public function addLine(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate([
            'service_item_id' => ['nullable', 'integer',
                Rule::exists('service_items', 'id')->where('company_id', $request->user()->company_id)],
            'description' => ['nullable', 'string', 'max:200'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ]);

        try {
            $charges->addInvoiceLine($invoice, $data, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Line posted.');
    }

    /** B9.1 — void the whole bill. A bill with money on it can't die
     *  here — reverse receipts first (F-1). */
    public function cancel(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        if ((float) $invoice->paid_total > 0.005) {
            return back()->withErrors([
                'invoice' => 'Money already moved on this bill — reverse the receipts before cancelling.',
            ]);
        }

        $charges->cancelInvoice($invoice, $data['reason'], $request->user());

        return to_route('billing.invoices.index')->with('success', "Invoice {$invoice->invoice_number} cancelled.");
    }

    /** B9.5 — point the bill at the patient's sponsor coverage (or back). */
    public function assignPayer(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate([
            'payer' => ['required', Rule::in(Invoice::PAYERS)],
            'patient_sponsor_id' => [
                Rule::requiredIf(fn () => $request->input('payer') === 'sponsor'),
                'nullable', 'integer',
                Rule::exists('patient_sponsors', 'id')->where('company_id', $request->user()->company_id),
            ],
        ]);

        $link = ($data['patient_sponsor_id'] ?? null)
            ? PatientSponsor::find($data['patient_sponsor_id'])
            : null;

        try {
            $charges->assignPayer($invoice, $data['payer'], $link, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $data['payer'] === 'sponsor'
            ? 'Bill assigned to the sponsor — it will claim, not collect.'
            : 'Bill returned to the patient.');
    }

    /** The shared line validation — catalogue pick OR free-text+price. */
    protected function invoiceRules(\App\Models\User $user): array
    {
        return [
            'patient_id' => ['required', 'integer',
                Rule::exists('patients', 'id')
                    ->where('company_id', $user->company_id)
                    ->where('branch_id', $user->branch_id)
                    ->whereNull('merged_into_id')->whereNull('deleted_at')],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.service_item_id' => ['nullable', 'integer',
                Rule::exists('service_items', 'id')->where('company_id', $user->company_id)],
            'lines.*.description' => ['nullable', 'string', 'max:200'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999'],
        ];
    }
}
