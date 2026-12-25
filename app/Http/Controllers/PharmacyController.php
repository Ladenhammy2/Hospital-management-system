<?php

namespace App\Http\Controllers;

use App\Models\AdministrationRoute;
use App\Models\DepartmentIndentItem;
use App\Models\Dispensation;
use App\Models\DispensationItem;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Frequency;
use App\Models\Gender;
use App\Models\GrnItem;
use App\Models\Patient;
use App\Models\PharmacyBatch;
use App\Models\PharmacyStockMovement;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\StockAdjustmentReason;
use App\Models\StockBin;
use App\Models\StockReturnReason;
use App\Models\StockTransferLeg;
use App\Models\Store;
use App\Models\StoreDrugLevel;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ChargeService;
use App\Services\DispensingService;
use App\Services\PharmacyStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B8 — Pharmacy (Dispensing) HTTP layer. Every route is behind a
 *  `permission:B8.x,*` middleware; all tenant data resolves inside the
 *  actor's own branch (S-2/S-4/S-7) and every mutation is audited
 *  (U-1/U-2) by the services. The stock ledger and dispense machinery
 *  live in PharmacyStockService / DispensingService / ChargeService
 *  (K-4) so UI, API and jobs share the same rules. */
class PharmacyController extends Controller
{
    /** The pharmacy store the ACTOR is assigned to (I-9 strict) —
     *  403 when a store exists but the user isn't assigned, 409 when
     *  the branch has none at all. Resolved server-side only. */
    protected function store(Request $request): Store
    {
        $user = $request->user();
        $store = Store::pharmacyForUser($user);
        abort_if(! $store && Store::pharmacyForBranch($user->branch_id), 403,
            'You are not assigned to a pharmacy store (I-9) — ask an administrator to grant access.');
        abort_unless($store, 409, 'No active pharmacy store configured for this branch (A2.8).');

        return $store;
    }

    // ---------------- B8.1 — prescription queue ----------------

    public function queue(Request $request, DispensingService $svc): Response
    {
        $user = $request->user();
        $rows = $svc->queue($user->branch_id)->map(fn (Prescription $rx) => [
            'id' => $rx->id,
            'patient' => $rx->encounter?->visit?->patient?->fullName() ?? '—',
            'mrn' => $rx->encounter?->visit?->patient?->mrn,
            'prescriber' => $rx->prescriber?->name,
            'signed_at' => $rx->signed_at?->toDateTimeString(),
            'status' => $rx->status,
            'items' => $rx->items->count(),
            'remaining' => $rx->items->sum(
                fn ($i) => max(0, (float) $i->quantity - (float) $i->dispensed_qty)
            ),
            'bill' => ($b = $rx->invoice->first()) ? [
                'id' => $b->id, 'number' => $b->invoice_number,
                'status' => $b->status, 'payer' => $b->payer,
                'total' => (float) $b->total,
            ] : null,
            'flags' => [
                'allergy' => $rx->items->contains('allergy_conflict', true),
                'pregnancy' => $rx->items->contains('pregnancy_flag', true),
                'controlled' => $rx->items->contains(fn ($i) => $i->drug?->controlled),
            ],
        ]);

        // B8.5 — recent completed dispensations this branch can return against.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $recent = Dispensation::where('branch_id', $user->branch_id)
            ->where('status', 'completed')
            ->with(['patient:id,mrn,first_name,middle_name,last_name', 'items.drug:id,name,strength,dosage_form_id',
                'items.drug.dosageForm:id,name', 'pharmacist:id,name',
                'invoice:id,source_id,source_type,invoice_number,status,total',
                'prescription.invoice:id,source_id,source_type,invoice_number,status,total'])
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(($from || $to) ? 200 : 50)->get()
            ->map(fn (Dispensation $d) => [
                'id' => $d->id,
                'number' => $d->dispensation_number,
                'patient' => $d->patient?->fullName() ?? ($d->buyer_name ?? '—'),
                'mrn' => $d->patient?->mrn,
                'pharmacist' => $d->pharmacist?->name,
                'at' => $d->created_at?->toDateTimeString(),
                'invoice' => ($d->invoice->first() ?? $d->prescription?->invoice?->first())?->invoice_number,
                'invoice_id' => ($d->invoice->first() ?? $d->prescription?->invoice?->first())?->id,
                'invoice_status' => ($d->invoice->first() ?? $d->prescription?->invoice?->first())?->status,
                'items' => $d->items->map(fn ($i) => [
                    'id' => $i->id,
                    'drug' => $i->drugLabel(),
                    'quantity' => (float) $i->quantity,
                    'returned_qty' => (float) $i->returned_qty,
                    'status' => $i->status,
                ])->all(),
            ]);

        return Inertia::render('Pharmacy/Queue', [
            'rows' => $rows,
            'recent' => $recent,
            'filters' => ['from' => $from, 'to' => $to],
            'returnReasons' => StockReturnReason::forBranch($user->branch_id)
                ->where('active', true)->orderBy('name')->get(['id', 'name', 'restock']),
            'hasStore' => Store::pharmacyForUser($user) !== null,
            // B8.3 — counter sales billed but not yet dispensed: the
            // bill settles at /payments, then the pharmacist hands
            // the goods over from this list.
            'pendingSales' => Dispensation::where('branch_id', $user->branch_id)
                ->where('status', 'pending')
                ->with(['patient:id,mrn,first_name,middle_name,last_name',
                    'items:id,dispensation_id,drug_id,other_drug,quantity,quantity_unit', 'items.drug:id,controlled',
                    'invoice:id,source_id,source_type,invoice_number,status,payer,total'])
                ->orderBy('id')->get()
                ->map(fn (Dispensation $d) => [
                    'id' => $d->id,
                    'number' => $d->dispensation_number,
                    'buyer' => $d->patient?->fullName() ?? ($d->buyer_name ?? 'Walk-in'),
                    'items' => $d->items->count(),
                    'controlled' => $d->items->contains(fn ($i) => $i->drug?->controlled),
                    'invoice' => ($b = $d->invoice->first()) ? [
                        'number' => $b->invoice_number, 'status' => $b->status,
                        'payer' => $b->payer, 'total' => (float) $b->total,
                    ] : null,
                    'created_at' => $d->created_at?->toDateTimeString(),
                ]),
            'staffOptions' => User::where('company_id', $user->company_id)
                ->where('status', User::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    // ---------------- B8.2 — dispense desk ----------------

    public function dispensePage(Request $request, int $rxId, PharmacyStockService $stock): Response
    {
        $rx = Prescription::where('branch_id', $request->user()->branch_id)
            ->whereIn('status', ['signed', 'part_dispensed'])
            ->with(['encounter.visit.patient:id,mrn,first_name,middle_name,last_name,phone,patient_category_id,gender_id,dob',
                'prescriber:id,name', 'items.drug.dosageForm:id,name', 'items.frequency:id,name'])
            ->findOrFail($rxId);

        $store = $this->store($request);

        $items = $rx->items->map(function ($i) use ($store, $stock) {
            $remaining = (float) $i->quantity - (float) $i->dispensed_qty;
            $batches = $i->drug_id
                ? collect($stock->batchBalances($store, $i->drug))->map(fn ($b) => [
                    'id' => $b->id, 'batch_no' => $b->batch_no,
                    'qty' => (float) $b->qty,
                    'expires_at' => $b->expires_at?->toDateString(),
                    'issuable' => $b->isIssuable(),
                ])->values()->all()
                : [];

            return [
                'id' => $i->id,
                'drug' => $i->drug?->label() ?? $i->other_drug,
                'drug_id' => $i->drug_id,
                'controlled' => (bool) ($i->drug?->controlled),
                'dose' => trim(($i->dose_amount ?? '').' '.($i->dose_unit ?? '').' '.($i->frequency?->name ?? '')),
                'quantity' => (float) $i->quantity,
                'dispensed_qty' => (float) $i->dispensed_qty,
                'remaining' => $remaining,
                'quantity_unit' => $i->quantity_unit,
                'sig' => $i->sig,
                'allergy_conflict' => (bool) $i->allergy_conflict,
                'pregnancy_flag' => (bool) $i->pregnancy_flag,
                'batches' => $batches,
            ];
        });

        return Inertia::render('Pharmacy/Dispense', [
            'rx' => [
                'id' => $rx->id,
                'status' => $rx->status,
                'signed_at' => $rx->signed_at?->toDateTimeString(),
                'prescriber' => $rx->prescriber?->name,
                'patient' => $rx->encounter?->visit?->patient?->fullName() ?? '—',
                'mrn' => $rx->encounter?->visit?->patient?->mrn,
            ],
            'items' => $items,
            'bill' => ($b = $rx->invoice->first()) ? [
                'id' => $b->id, 'number' => $b->invoice_number,
                'status' => $b->status, 'payer' => $b->payer,
                'total' => (float) $b->total,
            ] : null,
            'drugOptions' => Drug::forBranch($request->user()->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id', 'controlled'])
                ->map(fn (Drug $d) => ['value' => $d->id, 'label' => $d->label(), 'controlled' => (bool) $d->controlled]),
            'staffOptions' => User::where('company_id', $request->user()->company_id)
                ->where('status', User::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function dispense(Request $request, int $rxId, DispensingService $svc): RedirectResponse
    {
        $rx = Prescription::where('branch_id', $request->user()->branch_id)
            ->whereIn('status', ['signed', 'part_dispensed'])
            ->findOrFail($rxId);

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.rx_item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.batches' => ['nullable', 'array'],
            'lines.*.batches.*.batch_id' => ['integer'],
            'lines.*.batches.*.quantity' => ['numeric', 'gt:0'],
            'lines.*.pick_reason' => ['nullable', 'string', 'max:300'],
            'lines.*.substitute_drug_id' => ['nullable', 'integer'],
            'lines.*.substitution_reason' => ['nullable', 'string', 'max:300'],
            'lines.*.counselling_note' => ['nullable', 'string', 'max:500'],
            'witness_id' => ['nullable', 'integer'],
            'witness_password' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $disp = $svc->dispensePrescription($rx, $data['lines'], $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Dispensed {$disp->dispensation_number} — invoice posted.");
    }

    // ---------------- B8.3 — counter sale ----------------

    public function salePage(Request $request): Response
    {
        $this->store($request); // 409 when unconfigured — fail closed

        $drugs = Drug::forBranch($request->user()->branch_id)->where('active', true)
            ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id', 'controlled']);

        // A8.24 preview for the form: mirror DrugPrice::resolve — the
        // latest approved effective row wins; the category row beats
        // the generic. Both maps ship so the form can re-price the
        // moment a registered patient (and their category) is picked.
        $generic = [];
        $byCategory = [];
        foreach (DrugPrice::whereIn('drug_id', $drugs->pluck('id'))
            ->where('status', 'approved')->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['drug_id', 'patient_category_id', 'price']) as $p) {
            if ($p->patient_category_id === null) {
                $generic[$p->drug_id] ??= (float) $p->price;
            } else {
                $byCategory[$p->drug_id][$p->patient_category_id] ??= (float) $p->price;
            }
        }

        return Inertia::render('Pharmacy/CounterSale', [
            'drugOptions' => $drugs->map(fn (Drug $d) => [
                'value' => $d->id, 'label' => $d->label(), 'controlled' => (bool) $d->controlled,
                'price' => $generic[$d->id] ?? null,
                'category_prices' => (object) ($byCategory[$d->id] ?? []),
            ]),
            'patientSearchUrl' => url('pharmacy/sale/search'),
            'genders' => Gender::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->orderBy('name')->get(['id', 'name']),
            // B8.3 — the same C-3 vocabularies the consultation dose
            // composer selects from; the sale entry row mirrors it.
            'vocab' => [
                'frequencies' => Frequency::query()->where('active', true)
                    ->forBranch($request->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name', 'code', 'times_per_day'])
                    ->map(fn ($f) => [
                        'id' => $f->id,
                        'label' => $f->code ?: $f->name,
                        'times_per_day' => $f->times_per_day,
                    ])->all(),
                'routes' => AdministrationRoute::query()->where('active', true)
                    ->forBranch($request->user()->branch_id)
                    ->orderBy('display_order')->orderBy('name')
                    ->get(['id', 'name', 'code'])
                    ->map(fn ($r) => [
                        'id' => $r->id,
                        'label' => $r->name.($r->code ? " ({$r->code})" : ''),
                    ])->all(),
                'dose_units' => PrescriptionItem::DOSE_UNITS,
                'quantity_units' => PrescriptionItem::QUANTITY_UNITS,
            ],
        ]);
    }

    /** Scoped patient search for the counter-sale form (S-4). */
    public function salePatientSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['rows' => []]);
        }

        $rows = Patient::where('branch_id', $request->user()->branch_id)
            ->where(fn ($w) => $w->where('first_name', 'like', "%{$q}%")
                ->orWhere('middle_name', 'like', "%{$q}%")
                ->orWhere('last_name', 'like', "%{$q}%")
                ->orWhere('mrn', 'like', "%{$q}%")
                ->orWhere('phone', 'like', "%{$q}%"))
            ->orderBy('first_name')->limit(10)
            ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'phone', 'dob', 'patient_category_id'])
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'last_name' => $p->last_name,
                'name' => $p->fullName(),
                'mrn' => $p->mrn,
                'phone' => $p->phone,
                'date_of_birth' => $p->dob?->toDateString(),
                'patient_category_id' => $p->patient_category_id,
            ]);

        return response()->json(['rows' => $rows]);
    }

    public function sale(Request $request, DispensingService $svc): RedirectResponse
    {
        $store = $this->store($request);

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.drug_id' => ['nullable', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $request->user()->company_id)],
            'lines.*.other_drug' => ['nullable', 'string', 'max:200'],
            'lines.*.dose_amount' => ['nullable', 'numeric', 'gt:0'],
            'lines.*.dose_unit' => ['nullable', 'string', 'max:15'],
            'lines.*.frequency_id' => ['nullable', 'integer',
                Rule::exists('frequencies', 'id')->where('company_id', $request->user()->company_id)->where('active', true)],
            'lines.*.duration_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.quantity_unit' => ['nullable', 'string', 'max:15'],
            'lines.*.route_id' => ['nullable', 'integer',
                Rule::exists('administration_routes', 'id')->where('company_id', $request->user()->company_id)->where('active', true)],
            'lines.*.counselling_note' => ['nullable', 'string', 'max:500'],
            'buyer_type' => ['required', Rule::in(['patient', 'walkin'])],
            'patient_id' => ['required_if:buyer_type,patient', 'nullable', 'integer',
                Rule::exists('patients', 'id')->where('branch_id', $request->user()->branch_id)],
            'buyer_first_name' => ['required_if:buyer_type,walkin', 'nullable', 'string', 'max:100'],
            'buyer_middle_name' => ['nullable', 'string', 'max:100'],
            'buyer_last_name' => ['required_if:buyer_type,walkin', 'nullable', 'string', 'max:100'],
            'buyer_age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'buyer_gender_id' => ['required_if:buyer_type,walkin', 'nullable', 'integer',
                Rule::exists('genders', 'id')->where('company_id', $request->user()->company_id)],
        ]);

        $patient = $data['buyer_type'] === 'patient' ? Patient::find($data['patient_id']) : null;
        $buyer = $data['buyer_type'] === 'walkin' ? [
            'first_name' => $data['buyer_first_name'],
            'middle_name' => $data['buyer_middle_name'] ?? null,
            'last_name' => $data['buyer_last_name'],
            'age' => $data['buyer_age'] ?? null,
            'gender_id' => $data['buyer_gender_id'],
        ] : [];

        try {
            $disp = $svc->counterSale($store, $data['lines'], $patient, $buyer, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Sale {$disp->dispensation_number} billed — invoice {$disp->invoice()->first()?->invoice_number} waits at Payments; dispense after collection.");
    }

    /** B8.3 — phase 2: the paid sale's stock handover. The bill must
     *  be settled at Payments first (pay-before-dispense); controlled
     *  lines get their second signature here. */
    public function dispenseSale(Request $request, Dispensation $dispensation, DispensingService $svc): RedirectResponse
    {
        abort_unless(Dispensation::whereKey($dispensation->id)->exists(), 404);

        $data = $request->validate([
            'witness_id' => ['nullable', 'integer'],
            'witness_password' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $disp = $svc->dispenseSale($dispensation, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Sale {$disp->dispensation_number} dispensed — stock handed over.");
    }

    // ---------------- B8.5 — patient return ----------------

    public function returnItem(Request $request, int $itemId, DispensingService $svc): RedirectResponse
    {
        $item = DispensationItem::where('branch_id', $request->user()->branch_id)->findOrFail($itemId);

        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
            'return_reason_id' => ['required', 'integer',
                Rule::exists('stock_return_reasons', 'id')->where('company_id', $request->user()->company_id)],
        ]);

        try {
            $svc->returnFromPatient($item, (float) $data['quantity'], $data['return_reason_id'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Return posted — {$data['quantity']} units.");
    }

    // ---------------- B8.6 — stock view ----------------

    public function stock(Request $request, PharmacyStockService $svc): Response
    {
        $store = $this->store($request);
        $canCost = $request->user()->can('B8.6.edit'); // I-8 cost visibility gate

        // A8.20 — per-store levels override the drug's global reorder_level.
        $levels = StoreDrugLevel::where('store_id', $store->id)
            ->get()->keyBy('drug_id');

        $drugs = Drug::forBranch($request->user()->branch_id)->where('active', true)
            ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id', 'controlled', 'reorder_level'])
            ->map(function (Drug $d) use ($svc, $store, $canCost, $levels) {
                $batches = collect($svc->batchBalances($store, $d))->map(fn ($b) => [
                    'id' => $b->id, 'batch_no' => $b->batch_no,
                    'qty' => (float) $b->qty,
                    'expires_at' => $b->expires_at?->toDateString(),
                    'expired' => $b->isExpired(),
                    'quarantined' => (bool) $b->quarantined,
                    'unit_cost' => $canCost ? $b->unit_cost : null,
                    'supplier' => $b->supplier?->name,
                    'bin' => $b->bin?->name,
                ])->values();
                $balance = $batches->sum('qty');

                $level = $levels->get($d->id);
                $min = $level?->min_level !== null ? (float) $level->min_level
                    : ($d->reorder_level !== null ? (float) $d->reorder_level : null);
                $max = $level?->max_level !== null ? (float) $level->max_level : null;

                return [
                    'id' => $d->id, 'label' => $d->label(),
                    'controlled' => (bool) $d->controlled,
                    'balance' => $balance,
                    'reorder_level' => $min,
                    'min_level' => $level?->min_level !== null ? (float) $level->min_level : null,
                    'max_level' => $max,
                    'low' => $min !== null && $balance <= $min,
                    'over' => $max !== null && $balance > $max,
                    'batches' => $batches,
                ];
            })->filter(fn ($d) => $d['balance'] > 0 || $d['batches']->isNotEmpty())->values();

        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $movementRows = PharmacyStockMovement::where('store_id', $store->id)
            ->with(['drug:id,name,strength,dosage_form_id', 'drug.dosageForm:id,name',
                'batch:id,batch_no', 'createdBy:id,name',
                'adjustmentReason:id,name', 'returnReason:id,name'])
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(($from || $to) ? 300 : 150)->get();

        // Provenance (I-7): shared resolver — grn_item → PO, transfer
        // legs → TRN, indent items → IND, dispense legs → dispensation.
        $sources = $svc->sourceMap($movementRows);

        $movements = $movementRows->map(function (PharmacyStockMovement $m) use ($sources) {
            $source = $sources[$m->id] ?? null;

            return [
                'id' => $m->id,
                'at' => $m->created_at?->format('d/m/Y H:i'),
                'drug' => $m->drug?->label(),
                'type' => $m->type,
                'quantity' => (float) $m->quantity,
                'batch' => $m->batch?->batch_no,
                'reason' => $m->adjustmentReason?->name ?? $m->returnReason?->name ?? $m->note,
                'source' => $source,
                'by' => $m->createdBy?->name,
            ];
        });

        return Inertia::render('Pharmacy/Stock', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            'drugs' => $drugs,
            'movements' => $movements,
            'filters' => ['from' => $from, 'to' => $to],
            'drugOptions' => Drug::forBranch($request->user()->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id'])
                ->map(fn (Drug $d) => ['value' => $d->id, 'label' => $d->label()]),
            'supplierOptions' => Supplier::forBranch($request->user()->branch_id)->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'adjustmentReasons' => StockAdjustmentReason::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'requires_approval']),
            'approverOptions' => User::where('company_id', $request->user()->company_id)
                ->where('status', User::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
            'binOptions' => StockBin::where('store_id', $store->id)->where('active', true)
                ->orderBy('code')->get(['id', 'code', 'name']),
            'canCost' => $canCost,
        ]);
    }

    public function receiveStock(Request $request, PharmacyStockService $svc): RedirectResponse
    {
        $store = $this->store($request);
        $user = $request->user();

        $data = $request->validate([
            'drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'batch_no' => ['required', 'string', 'max:60'],
            'expires_at' => ['nullable', 'date'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'integer',
                Rule::exists('suppliers', 'id')->where('company_id', $user->company_id)],
            // A8.21 — put-away location, scoped to THIS store.
            'bin_id' => ['nullable', 'integer',
                Rule::exists('stock_bins', 'id')->where('store_id', $store->id)],
        ]);

        $drug = Drug::findOrFail($data['drug_id']);

        try {
            $svc->receive($store, $drug, $data, $user);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Receipt posted — {$drug->label()} batch {$data['batch_no']}.");
    }

    /** A8.20 — set/replace this store's min/max level for a drug.
     *  Blank min falls back to the drug's global reorder_level;
     *  both blank deletes the row (revert to global entirely). */
    public function saveLevel(Request $request): RedirectResponse
    {
        $store = $this->store($request);
        $user = $request->user();

        $data = $request->validate([
            'drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'min_level' => ['nullable', 'numeric', 'min:0'],
            'max_level' => ['nullable', 'numeric', 'min:0', 'gte:min_level'],
        ]);

        $level = StoreDrugLevel::firstOrNew([
            'store_id' => $store->id, 'drug_id' => $data['drug_id'],
        ]);
        $old = $level->exists ? ['min' => (float) $level->min_level, 'max' => (float) $level->max_level] : null;

        if ($data['min_level'] === null && $data['max_level'] === null) {
            if ($level->exists) {
                $level->delete();
            }
            AuditLogger::record('delete', $level, old: $old ?? [],
                module: 'pharmacy', pageKey: 'A8.20',
                reason: 'Store level override cleared — global reorder_level applies');

            return back()->with('success', 'Store level cleared — the drug’s global reorder level applies.');
        }

        $level->forceFill([
            'min_level' => $data['min_level'],
            'max_level' => $data['max_level'],
        ])->save();

        AuditLogger::record($level->wasRecentlyCreated ? 'create' : 'update', $level,
            old: $old, new: ['min' => $data['min_level'], 'max' => $data['max_level']],
            module: 'pharmacy', pageKey: 'A8.20', user: $user);

        return back()->with('success', 'Store level saved.');
    }

    public function adjustStock(Request $request, PharmacyStockService $svc): RedirectResponse
    {
        $store = $this->store($request);
        $user = $request->user();

        $data = $request->validate([
            'drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'pharmacy_batch_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in(['issue', 'adjustment'])],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'adjustment_reason_id' => ['required_if:type,adjustment', 'nullable', 'integer',
                Rule::exists('stock_adjustment_reasons', 'id')->where('company_id', $user->company_id)],
            'approver_id' => ['nullable', 'integer',
                Rule::exists('users', 'id')->where('company_id', $user->company_id)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $drug = Drug::findOrFail($data['drug_id']);

        try {
            $svc->move($store, $drug, $data['type'], (float) $data['quantity'], $data, $user);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Movement {$data['type']} posted — {$drug->label()}.");
    }

    public function quarantineBatch(Request $request, int $batchId, PharmacyStockService $svc): RedirectResponse
    {
        $store = $this->store($request);
        $batch = PharmacyBatch::where('store_id', $store->id)->findOrFail($batchId);

        $data = $request->validate([
            'quarantined' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $svc->setQuarantined($batch, (bool) $data['quarantined'], $data['note'] ?? null, $request->user());

        return back()->with('success', $batch->quarantined ? 'Batch quarantined.' : 'Batch released.');
    }

    // ---------------- B8.7 — expiry alerts ----------------

    public function expiry(Request $request, PharmacyStockService $svc): Response
    {
        $store = $this->store($request);

        $batches = collect($svc->expiring($store, 90))->map(fn (PharmacyBatch $b) => [
            'id' => $b->id,
            'drug' => $b->drug?->label(),
            'batch_no' => $b->batch_no,
            'qty' => (float) $b->qty,
            'expires_at' => $b->expires_at?->toDateString(),
            'days_left' => $b->expires_at ? (int) now()->startOfDay()->diffInDays($b->expires_at, false) : null,
            'expired' => $b->isExpired(),
            'quarantined' => (bool) $b->quarantined,
        ]);

        return Inertia::render('Pharmacy/Expiry', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            'expired' => $batches->where('expired', true)->values(),
            'thirty' => $batches->filter(fn ($b) => ! $b['expired'] && $b['days_left'] <= 30)->values(),
            'ninety' => $batches->filter(fn ($b) => ! $b['expired'] && $b['days_left'] > 30)->values(),
            'adjustmentReasons' => StockAdjustmentReason::forBranch($request->user()->branch_id)
                ->where('active', true)->orderBy('name')->get(['id', 'name', 'requires_approval']),
            'approverOptions' => User::where('company_id', $request->user()->company_id)
                ->where('status', User::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Write expired/quarantined stock off the ledger (I-5 reasoned). */
    public function writeOff(Request $request, int $batchId, PharmacyStockService $svc): RedirectResponse
    {
        $store = $this->store($request);
        $batch = PharmacyBatch::where('store_id', $store->id)->findOrFail($batchId);

        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
            'adjustment_reason_id' => ['required', 'integer',
                Rule::exists('stock_adjustment_reasons', 'id')->where('company_id', $request->user()->company_id)],
            'approver_id' => ['nullable', 'integer',
                Rule::exists('users', 'id')->where('company_id', $request->user()->company_id)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $svc->move($store, $batch->drug, 'expiry_writeoff', (float) $data['quantity'],
                ['pharmacy_batch_id' => $batch->id] + $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Write-off posted — batch {$batch->batch_no}.");
    }

    // ---------------- I-10 — controlled register ----------------

    public function controlledRegister(Request $request, DispensingService $svc): Response
    {
        $store = $this->store($request);
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        return Inertia::render('Pharmacy/ControlledRegister', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            'filters' => ['from' => $from, 'to' => $to],
            'rows' => $svc->controlledRegister($store, $from, $to)->map(fn ($r) => [
                'id' => $r->id,
                'at' => $r->created_at?->toDateTimeString(),
                'drug' => $r->drug?->label(),
                'batch' => $r->batch?->batch_no,
                'type' => $r->type,
                'quantity' => (float) $r->quantity,
                'balance_after' => (float) $r->balance_after,
                'patient' => $r->patient?->fullName() ?? '—',
                'mrn' => $r->patient?->mrn,
                'prescriber' => $r->prescriber?->name,
                'pharmacist' => $r->pharmacist?->name,
                'witness' => $r->witness?->name,
                'note' => $r->note,
            ]),
        ]);
    }

    /** I-10 CSV export — same rows as the page, B8.6.export cap. */
    public function controlledRegisterExport(Request $request, DispensingService $svc): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $store = $this->store($request);
        $rows = $svc->controlledRegister($store);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['At', 'Drug', 'Batch', 'Type', 'Qty', 'Balance after',
                'Patient', 'MRN', 'Prescriber', 'Pharmacist', 'Witness', 'Note']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r->created_at?->toDateTimeString(),
                    $r->drug?->label(), $r->batch?->batch_no, $r->type,
                    (float) $r->quantity, (float) $r->balance_after,
                    $r->patient?->fullName() ?? '',
                    $r->patient?->mrn, $r->prescriber?->name,
                    $r->pharmacist?->name, $r->witness?->name, $r->note,
                ]);
            }
            fclose($out);
        }, 'controlled-drug-register-'.now()->format('Ymd').'.csv',
            ['Content-Type' => 'text/csv']);
    }

    // ---------------- B8.8 — counselling notes ----------------

    public function counsel(Request $request, int $itemId): RedirectResponse
    {
        $item = DispensationItem::where('branch_id', $request->user()->branch_id)->findOrFail($itemId);

        $data = $request->validate([
            'counselling_note' => ['required', 'string', 'max:500'],
        ]);

        $old = $item->counselling_note;
        $item->forceFill([
            'counselling_note' => $data['counselling_note'],
            'counselled_by' => $request->user()->id,
            'counselled_at' => now(),
        ])->save();

        \App\Services\AuditLogger::record('update', $item,
            old: ['counselling_note' => $old], new: ['counselling_note' => $data['counselling_note']],
            module: 'pharmacy', pageKey: 'B8.8', reason: 'Medication counselling noted');

        return back()->with('success', 'Counselling note saved.');
    }

    // ---------------- dispensation cancel ----------------

    public function cancelDispensation(Request $request, int $id, DispensingService $svc): RedirectResponse
    {
        $disp = Dispensation::where('branch_id', $request->user()->branch_id)->findOrFail($id);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:300'],
        ]);

        try {
            $svc->cancel($disp, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Dispensation {$disp->dispensation_number} cancelled — stock returned, invoice voided.");
    }
}
