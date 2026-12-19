<?php

namespace App\Http\Controllers;

use App\Models\Allergen;
use App\Models\DosageForm;
use App\Models\Drug;
use App\Models\PatientCategory;
use App\Models\PharmacyStockMovement;
use App\Models\Store;
use App\Services\PharmacyStockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.3 — Drug / Medicine Catalogue: what B5.6 prescribes against.
 *  The allergen links drive the C-2 prescribing check; `controlled`
 *  carries the C-8 flag, `pregnancy_caution` the pregnancy check.
 *  Shared CRUD lives in MasterController. */
class DrugController extends MasterController
{
    protected function modelClass(): string
    {
        return Drug::class;
    }

    protected function component(): string
    {
        return 'Drugs';
    }

    protected function routeBase(): string
    {
        return 'masters.drugs';
    }

    protected function pageKey(): string
    {
        return 'A8.3';
    }

    protected function extraKeys(): array
    {
        return ['dosage_form_id', 'strength', 'controlled', 'pregnancy_caution'];
    }

    protected function exceptKeys(): array
    {
        return ['facility_ids', 'allergen_ids', 'price', 'price_patient_category_id', 'price_effective_from'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $rules = [
            'dosage_form_id' => ['nullable', 'integer',
                Rule::exists('dosage_forms', 'id')->where('company_id', $companyId)],
            'strength' => ['nullable', 'string', 'max:60'],
            'controlled' => ['boolean'],
            'pregnancy_caution' => ['boolean'],
            'allergen_ids' => ['array'],
            'allergen_ids.*' => ['integer',
                Rule::exists('allergens', 'id')->where('company_id', $companyId)],
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'price_patient_category_id' => ['nullable', 'integer',
                Rule::exists('patient_categories', 'id')->where('company_id', $companyId)],
            'price_effective_from' => ['nullable', 'date'],
        ];

        // I-8 — cost is restricted data: only B8.6 editors may write it.
        // A tampered post from a non-cost user never enters validated
        // data, so the field silently stays untouched.
        if ($this->canSeeCost()) {
            $rules['cost_price'] = ['nullable', 'numeric', 'min:0', 'max:999999999'];
        }

        return $rules;
    }

    /** I-8 — the reference cost is restricted: only B8.6 editors see
     *  or set it; everyone else gets a drug form without the field. */
    protected function canSeeCost(): bool
    {
        return (bool) request()->user()?->hasPermission('B8.6', 'edit');
    }

    protected function afterSave(Model $model, array $data): void
    {
        $model->allergens()->sync($data['allergen_ids'] ?? []);

        // Optional price on the same form — posts an A8.24 effective-
        // dated row with the full A8.24 field set (category scope +
        // effective date). Approved only when the actor holds the
        // A8.24S self-approval override — the row creator and approver
        // are the same person here — otherwise it lands pending for a
        // second user, exactly like A8.24.
        if (($data['price'] ?? null) !== null && $data['price'] !== '') {
            $user = \Illuminate\Support\Facades\Auth::user();
            $selfApprove = $user?->hasPermission('A8.24S', 'approve');
            $categoryId = $data['price_patient_category_id'] ?? null;
            // Carbon, not a date string — `date` columns serialize as
            // Y-m-d H:i:s through the cast, so the <= comparison must
            // bind the same shape (DrugPrice::resolve does the same).
            $effectiveFrom = \Illuminate\Support\Carbon::parse(
                $data['price_effective_from'] ?? null ?: now());

            if ($selfApprove) {
                // Newest approved row wins within this row's scope —
                // same supersede rule as DrugPriceController::approve.
                \App\Models\DrugPrice::where('drug_id', $model->id)
                    ->where('status', 'approved')
                    ->when($categoryId,
                        fn ($q) => $q->where('patient_category_id', $categoryId),
                        fn ($q) => $q->whereNull('patient_category_id'))
                    ->where('effective_from', '<=', $effectiveFrom)
                    ->update(['status' => 'superseded', 'updated_by' => $user->id]);
            }

            $price = \App\Models\DrugPrice::create([
                'drug_id' => $model->id,
                'patient_category_id' => $categoryId,
                'price' => $data['price'],
                'effective_from' => $effectiveFrom,
                'status' => $selfApprove ? 'approved' : 'pending',
                'approved_by' => $selfApprove ? $user->id : null,
                'approved_at' => $selfApprove ? now() : null,
            ]);

            \App\Services\AuditLogger::record('create', $price, new: [
                'drug' => $model->label(), 'patient_category_id' => $price->patient_category_id,
                'price' => (float) $price->price,
                'effective_from' => $price->effective_from->toDateString(), 'status' => $price->status,
            ], module: 'pharmacy', pageKey: 'A8.24',
                reason: 'Price posted from the drug form — '.($selfApprove ? 'approved (A8.24S)' : 'pending second-user approval'));
        }
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'dosageForm:id,name', 'allergens:id,name'];
    }

    /** I-9 — stock scoped to the store the VIEWER is assigned to; a
     *  user with no store assignment sees 0 (strict, same as B8).
     *  Ledger-derived (I-1): SUM of signed movements, everything
     *  counted — quarantined and expired stock included. */
    protected function indexQuery(Builder $query): Builder
    {
        $store = Store::pharmacyForUser(request()->user());

        // select('drugs.*') first — selectSub alone would REPLACE the
        // default * select and wipe every base column off the grid.
        return $query->select('drugs.*')->selectSub(
            PharmacyStockMovement::selectRaw('COALESCE(SUM(quantity), 0)')
                ->whereColumn('drug_id', 'drugs.id')
                ->where('store_id', $store?->id ?? 0),
            'stock_balance'
        );
    }

    /** A8.3 — the drug's own stock-ledger page (reached from the row
     *  action): every movement across the branch's stores, newest
     *  first, with a running balance and I-7 provenance links. The
     *  catalogue's stock column is my-store scoped; this ledger is the
     *  full branch picture for the same drug. */
    public function movements(Drug $drug, PharmacyStockService $svc): Response
    {
        $user = request()->user();
        $store = Store::pharmacyForUser($user);

        $rows = PharmacyStockMovement::where('drug_id', $drug->id)
            ->with(['store:id,name', 'batch:id,batch_no', 'createdBy:id,name',
                'adjustmentReason:id,name', 'returnReason:id,name'])
            ->orderByDesc('id')->limit(500)->get();

        $sources = $svc->sourceMap($rows);

        // Running balance after each movement — walk newest → oldest,
        // subtracting as we go (I-1: derived, never stored).
        $running = (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity');
        $movements = $rows->map(function (PharmacyStockMovement $m) use ($sources, &$running) {
            $after = $running;
            $running -= (float) $m->quantity;

            return [
                'id' => $m->id,
                'at' => $m->created_at?->format('d/m/Y H:i'),
                'type' => $m->type,
                'quantity' => (float) $m->quantity,
                'after' => $after,
                'batch' => $m->batch?->batch_no,
                'store' => $m->store?->name,
                'reason' => $m->adjustmentReason?->name ?? $m->returnReason?->name ?? $m->note,
                'source' => $sources[$m->id] ?? null,
                'by' => $m->createdBy?->name,
            ];
        });

        return Inertia::render('Masters/DrugMovements', [
            'drug' => [
                'id' => $drug->id,
                'label' => $drug->label(),
                'controlled' => (bool) $drug->controlled,
                'reorder_level' => $drug->reorder_level,
            ],
            'store' => $store ? ['name' => $store->name] : null,
            'balanceStore' => $store ? $svc->balanceFor($store, $drug) : null,
            'balanceBranch' => (float) PharmacyStockMovement::where('drug_id', $drug->id)->sum('quantity'),
            'movements' => $movements,
        ]);
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'dosage_form' => $model->dosageForm?->name,
            'allergens' => $model->allergens->pluck('name')->implode(', '),
            'allergen_ids' => $model->allergens->pluck('id')->all(),
            'stock' => (float) ($model->stock_balance ?? 0),
            // I-8 — the cost never leaves the server for non-cost users.
            'cost_price' => $this->canSeeCost() && $model->cost_price !== null
                ? (float) $model->cost_price : null,
        ];
    }

    protected function props(): array
    {
        return [
            'dosageFormOptions' => DosageForm::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'allergenOptions' => Allergen::query()->where('active', true)
                ->where('category', 'drug')->orderBy('name')->get(['id', 'name']),
            'patientCategoryOptions' => PatientCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    /** Cost price lands in the audit diff even when the actor can't
     *  see the field — the trail stays complete (U-2). */
    protected function auditExtras(Model $model): array
    {
        return ['cost_price' => $model->cost_price !== null ? (float) $model->cost_price : null];
    }

    protected function meta(): array
    {
        $canSeeCost = $this->canSeeCost();

        return [
            'singular' => 'Drug',
            'title' => 'Drug / Medicine Catalogue',
            'description' => 'Medicines prescribable on a prescription — allergen links drive the safety check.',
            'columns' => [
                ['key' => 'strength', 'header' => 'Strength'],
                ['key' => 'dosage_form', 'header' => 'Form'],
                ['key' => 'controlled', 'header' => 'Controlled', 'type' => 'boolean'],
                ['key' => 'allergens', 'header' => 'Triggers allergy'],
                ['key' => 'stock', 'header' => 'Stock (my store)'],
                ...($canSeeCost ? [['key' => 'cost_price', 'header' => 'Cost', 'type' => 'money']] : []),
            ],
            'fields' => [
                ['name' => 'strength', 'label' => 'Strength', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. 500mg, 250mg/5ml'],
                ['name' => 'dosage_form_id', 'label' => 'Dosage form', 'type' => 'select',
                    'optionsKey' => 'dosageFormOptions', 'span' => 'half'],
                ['name' => 'controlled', 'label' => 'Controlled / restricted drug', 'type' => 'checkbox',
                    'span' => 'inline',
                    'hint' => 'Register entry + second signature at dispensing'],
                ['name' => 'pregnancy_caution', 'label' => 'Caution in pregnancy', 'type' => 'checkbox',
                    'span' => 'inline'],
                ...($canSeeCost ? [[
                    'name' => 'cost_price', 'label' => 'Cost price', 'type' => 'number', 'step' => 'any', 'span' => 'half',
                    'hint' => 'Reference purchase cost — pre-fills order lines and auto-refreshes to the last received cost (I-8).',
                ]] : []),
                ['name' => 'price', 'label' => 'Selling price', 'type' => 'number', 'step' => 'any', 'span' => 'half',
                    'hint' => 'Optional — posts an A8.24 price row: approved instantly with the self-approval override, otherwise pending a second user.'],
                ['name' => 'price_patient_category_id', 'label' => 'Price category', 'type' => 'select',
                    'optionsKey' => 'patientCategoryOptions', 'span' => 'half',
                    'hint' => 'With the price — blank = default price for all patients'],
                ['name' => 'price_effective_from', 'label' => 'Price effective from', 'type' => 'date', 'span' => 'half',
                    'hint' => 'With the price — blank = today'],
                ['name' => 'allergen_ids', 'label' => 'Allergens this drug can trigger', 'type' => 'multiselect',
                    'optionsKey' => 'allergenOptions', 'span' => 'full',
                    'hint' => 'Prescribing it to an allergic patient demands an override'],
            ],
            // Row-level links — MasterPage renders an icon button per entry.
            // href is a server-built __ID__ template (same as meta.routes).
            'rowActions' => [
                ['label' => 'Stock movements', 'icon' => 'history',
                    'href' => route('masters.drugs.movements', '__ID__')],
            ],
            'importColumns' => 'code, name, description, display_order, active, strength, controlled, pregnancy_caution, facilities',
        ];
    }
}
