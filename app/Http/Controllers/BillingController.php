<?php

namespace App\Http\Controllers;

use App\Models\DepositApplication;
use App\Models\DiscountType;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientDeposit;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\PrintTemplate;
use App\Models\Refund;
use App\Models\ServiceItem;
use App\Models\WaiverReason;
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
        $scope = $request->string('scope')->toString();
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $rows = Invoice::with(['patient:id,mrn,first_name,middle_name,last_name',
            'patientSponsor.sponsor:id,name', 'claim:id,claim_number,status'])
            // OP invoices = registered-patient bills (the outpatient
            // pathway); anonymous counter sales carry no patient_id.
            ->when($scope === 'op', fn ($s) => $s->whereNotNull('patient_id'))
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
            ->orderByDesc('id')->limit(300)->get();

        // Anonymous buyers (counter sales, unregistered walk-ins) carry
        // their name on the source document, not a patient record.
        $buyerNames = $this->buyerNames($rows);

        $rows = $rows->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'number' => $inv->invoice_number,
                'patient' => $inv->patient?->fullName()
                    ?? $buyerNames["{$inv->source_type}:{$inv->source_id}"]
                    ?? 'Walk-in sale',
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
            'filters' => ['status' => $status, 'payer' => $payer, 'scope' => $scope,
                'q' => $q, 'from' => $from, 'to' => $to],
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

    // ---------------- OP consolidated invoice ----------------

    /** Category order for the consolidated OP invoice — the patient's
     *  whole episode billed as one document, grouped by charge source. */
    private const OP_CATEGORIES = [
        'visit' => 'Consultation & visit charges',
        'lab_order' => 'Laboratory',
        'imaging_order' => 'Radiology',
        'procedure_order' => 'Procedures',
        'prescription' => 'Prescriptions',
        'dispensation' => 'Pharmacy',
        'manual' => 'Other charges',
    ];

    /** OP invoices — patients with live bills, most recent activity
     *  first. The landing list; a row opens the consolidated invoice. */
    public function opInvoices(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'billing', pageKey: 'B9.1',
            reason: 'OP invoice register viewed');

        $patients = Invoice::whereNotNull('patient_id')
            ->where('status', '!=', 'cancelled')
            ->with('patient:id,mrn,first_name,middle_name,last_name,phone')
            ->orderByDesc('id')
            ->get(['id', 'patient_id', 'total', 'paid_total', 'status', 'created_at'])
            ->groupBy('patient_id')
            ->map(fn ($g) => [
                'patient_id' => $g->first()->patient_id,
                'name' => $g->first()->patient?->fullName(),
                'mrn' => $g->first()->patient?->mrn,
                'invoices' => $g->count(),
                'billed' => (float) $g->sum('total'),
                'due' => (float) $g->sum(fn ($i) => max(0, (float) $i->total - (float) $i->paid_total)),
                'status' => $g->every(fn ($i) => $i->status === 'paid') ? 'paid'
                    : ($g->every(fn ($i) => $i->status === 'unpaid') ? 'unpaid' : 'part_paid'),
                'last' => $g->max('created_at')?->toDateTimeString(),
            ])
            ->sortByDesc('last')->values()->all();

        return Inertia::render('Billing/OpInvoices', ['patients' => $patients]);
    }

    /** The consolidated OP invoice — every live charge for the patient
     *  folded into one document: consultation, labs, imaging, pharmacy,
     *  other. Lines keep their source invoice number + status so each
     *  charge drills back to its billing document. */
    public function opInvoice(Request $request, Patient $patient): Response
    {
        AuditLogger::record('view', null, module: 'billing', pageKey: 'B9.1',
            reason: "OP consolidated invoice viewed for {$patient->mrn}");

        $invoices = Invoice::where('patient_id', $patient->id)
            ->where('status', '!=', 'cancelled')
            ->with('items')
            ->orderBy('created_at')->get();

        $sections = collect(self::OP_CATEGORIES)
            ->map(fn ($label, $key) => [
                'key' => $key, 'label' => $label,
                'lines' => $invoices->where('source_type', $key)->flatMap(fn ($inv) =>
                    $inv->items->map(fn ($l) => [
                        'id' => $l->id,
                        'date' => $inv->created_at?->format('d/m/Y'),
                        'description' => $l->description,
                        'invoice' => $inv->invoice_number,
                        'invoice_id' => $inv->id,
                        'qty' => (float) $l->quantity,
                        'unit' => (float) $l->unit_price,
                        'total' => (float) $l->total,
                        'status' => $inv->status,
                        'unresolved' => (bool) $l->price_unresolved,
                    ]))->all(),
            ])
            ->filter(fn ($s) => $s['lines'] !== [])
            ->values()
            ->map(fn ($s) => $s + [
                'billed' => (float) $invoices->where('source_type', $s['key'])->sum('total'),
                'paid' => (float) $invoices->where('source_type', $s['key'])->sum('paid_total'),
            ])
            ->all();

        $patient->loadMissing(['gender:id,name', 'category:id,name']);

        return Inertia::render('Billing/OpInvoice', [
            'template' => PrintTemplate::forDoc('op_invoice')?->toDoc(),
            'patient' => [
                'id' => $patient->id, 'name' => $patient->fullName(),
                'mrn' => $patient->mrn, 'phone' => $patient->phone,
                'category' => $patient->category?->name,
                'gender' => $patient->gender?->name,
                'age' => $patient->ageLabel(),
            ],
            'sections' => $sections,
            'totals' => [
                'billed' => (float) $invoices->sum('total'),
                'paid' => (float) $invoices->sum('paid_total'),
                'due' => (float) $invoices->sum(fn ($i) => max(0, (float) $i->total - (float) $i->paid_total)),
                'invoices' => $invoices->count(),
            ],
        ]);
    }

    /** Anonymous-buyer invoices have no patient — the name lives on the
     *  source document (dispensation counter sale, imaging walk-in).
     *  Keyed `source_type:id` — ids collide across source tables. */
    protected function buyerNames(\Illuminate\Support\Collection $invoices): array
    {
        $anon = $invoices->whereNull('patient_id');
        $dispIds = $anon->where('source_type', 'dispensation')->pluck('source_id')->filter()->all();
        $imgIds = $anon->where('source_type', 'imaging_order')->pluck('source_id')->filter()->all();

        return array_merge(
            $dispIds
                ? \App\Models\Dispensation::whereIn('id', $dispIds)->pluck('buyer_name', 'id')
                    ->mapWithKeys(fn ($n, $id) => ["dispensation:{$id}" => $n])->all()
                : [],
            $imgIds
                ? \App\Models\ImagingOrder::whereIn('id', $imgIds)->pluck('buyer_name', 'id')
                    ->mapWithKeys(fn ($n, $id) => ["imaging_order:{$id}" => $n])->all()
                : [],
        );
    }

    // ---------------- create ----------------

    public function create(Request $request): Response
    {
        return Inertia::render('Billing/InvoiceCreate', [
            'serviceOptions' => ServiceItem::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (ServiceItem $s) => ['value' => $s->id, 'label' => "{$s->code} — {$s->name}"]),
            // A9.21 — bundle pick expands to priced header + components.
            'packageOptions' => \App\Models\Package::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn ($p) => ['value' => $p->id, 'label' => "{$p->code} — {$p->name}"]),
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
            ? PatientSponsor::with(['sponsor:id,name', 'plan:id,name'])
                ->where('patient_id', $invoice->patient_id)->current()->get()
                ->map(fn (PatientSponsor $l) => [
                    'id' => $l->id, 'sponsor' => $l->sponsor?->name,
                    'plan' => $l->plan?->name,   // A9.18 — enrolled product
                    'membership' => $l->member_no ?? $l->policy_no,
                    'primary' => (bool) $l->is_primary,
                    // A9.18/20 — member → plan → sponsor fallback chain.
                    'copay_pct' => $l->copayPct(),
                    'limit' => $l->coverageLimit(),
                ])->all()
            : [];

        // B11.1 — armed sponsor: surface the covering pre-auth (or its
        // absence) so the operator sees the gate before submitting.
        $preauth = null;
        if ($invoice->patientSponsor && $invoice->patientSponsor->sponsor?->requires_preauth) {
            $p = app(\App\Services\ClaimService::class)
                ->coveringPreauth($invoice->patientSponsor, $invoice->balanceDue());
            $preauth = [
                'required' => true,
                'number' => $preauth?->preauth_number,
                'status' => $preauth?->status,
                'remaining' => $preauth?->remainingApproved(),
                'valid_to' => $preauth?->valid_to?->toDateString(),
            ];
        }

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
                'collect_at_till' => (bool) $invoice->collect_at_till,
                'coverage' => $invoice->patientSponsor ? [
                    'id' => $invoice->patientSponsor->id,
                    'sponsor' => $invoice->patientSponsor->sponsor?->name,
                    'membership' => $invoice->patientSponsor->member_no ?? $invoice->patientSponsor->policy_no,
                    'copay_pct' => $invoice->patientSponsor->copayPct(),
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
            'preauth' => $preauth,
            'deposits' => $deposits,
            'serviceOptions' => ServiceItem::forBranch($user->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (ServiceItem $s) => ['value' => $s->id, 'label' => "{$s->code} — {$s->name}"]),
            // A9.21 — bundle pick expands to priced header + components.
            'packageOptions' => \App\Models\Package::forBranch($user->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn ($p) => ['value' => $p->id, 'label' => "{$p->code} — {$p->name}"]),
            // A9.9/A9.10 — the discount dialog draws its reason list by
            // kind; empty masters fall back to free text in the form.
            'discountReasons' => DiscountType::forBranch($user->branch_id)
                ->where('active', true)->orderBy('display_order')->orderBy('name')
                ->pluck('name'),
            'waiverReasons' => WaiverReason::forBranch($user->branch_id)
                ->where('active', true)->orderBy('display_order')->orderBy('name')
                ->pluck('name'),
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
            'package_id' => ['nullable', 'integer',
                Rule::exists('packages', 'id')->where('company_id', $request->user()->company_id)],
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
            'lines.*.package_id' => ['nullable', 'integer',
                Rule::exists('packages', 'id')->where('company_id', $user->company_id)],
            'lines.*.description' => ['nullable', 'string', 'max:200'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999'],
        ];
    }
}
