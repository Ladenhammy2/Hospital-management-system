<?php

namespace App\Http\Controllers;

use App\Models\Allergen;
use App\Models\DosageForm;
use App\Models\Drug;
use App\Models\DrugClass;
use App\Models\DrugPrice;
use App\Models\GenericName;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use App\Models\Manufacturer;
use App\Models\PatientCategory;
use App\Models\PharmacyStockMovement;
use App\Models\StorageCondition;
use App\Models\Store;
use App\Models\UnitOfMeasure;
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
        return ['dosage_form_id', 'strength', 'controlled', 'pregnancy_caution', 'is_consumable',
            'item_category_id', 'item_subcategory_id', 'generic_name_id', 'drug_class_id',
            'manufacturer_id', 'storage_condition_id', 'base_uom_id', 'is_formulary'];
    }

    protected function exceptKeys(): array
    {
        return ['facility_ids', 'allergen_ids', 'price', 'price_patient_category_id', 'price_effective_from'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $exists = fn ($table) => Rule::exists($table, 'id')->where('company_id', $companyId);
        $rules = [
            'dosage_form_id' => ['nullable', 'integer', $exists('dosage_forms')],
            // A8.1/2/4/5/13/19/12 — the catalogue-side masters.
            'item_category_id' => ['nullable', 'integer', $exists('item_categories')],
            'item_subcategory_id' => ['nullable', 'integer', $exists('item_subcategories')],
            'generic_name_id' => ['nullable', 'integer', $exists('generic_names')],
            'drug_class_id' => ['nullable', 'integer', $exists('drug_classes')],
            'manufacturer_id' => ['nullable', 'integer', $exists('manufacturers')],
            'storage_condition_id' => ['nullable', 'integer', $exists('storage_conditions')],
            'base_uom_id' => ['nullable', 'integer', $exists('units_of_measure')],
            'is_formulary' => ['nullable', 'boolean'],
            'strength' => ['nullable', 'string', 'max:60'],
            'controlled' => ['boolean'],
            'pregnancy_caution' => ['boolean'],
            'is_consumable' => ['boolean'],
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
            $rules['margin_percent'] = ['nullable', 'numeric', 'min:0', 'max:9999.99'];
        }

        return $rules;
    }

    /** I-8 — the reference cost is restricted: only B8.6 editors see
     *  or set it; everyone else gets a drug form without the field. */
    protected function canSeeCost(): bool
    {
        return (bool) request()->user()?->hasPermission('B8.6', 'edit');
    }

    private ?float $defaultMargin = null;
    private bool $defaultMarginLoaded = false;

    /** The company-wide margin fallback — blank means "no default"
     *  (not "sell at cost"), so the suggestion stays silent. Memoized:
     *  rowLabels asks once per row. */
    protected function companyDefaultMargin(): ?float
    {
        if (! $this->canSeeCost()) {
            return null;
        }
        if (! $this->defaultMarginLoaded) {
            $raw = \App\Models\Setting::query()
                ->where('key', 'finance.default_margin_percent')
                ->whereNull('company_id')->value('value');
            $this->defaultMargin = ($raw === null || $raw === '') ? null : (float) $raw;
            $this->defaultMarginLoaded = true;
        }

        return $this->defaultMargin;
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

            // The edit form pre-fills the field with the resolved
            // price — saving it back unchanged must not queue a
            // duplicate price row. An explicit new effective date or
            // a different price still posts a fresh row.
            $resolved = \App\Models\DrugPrice::resolve($model->id, $categoryId);
            if ($resolved !== null
                && (float) $data['price'] === (float) $resolved->price
                && empty($data['price_effective_from'])) {
                return;
            }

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
        return ['facilities:id,name', 'dosageForm:id,name', 'allergens:id,name',
            'itemCategory:id,name', 'itemSubcategory:id,name', 'genericName:id,name',
            'drugClass:id,name', 'manufacturer:id,name', 'storageCondition:id,name'];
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
        return $query->select('drugs.*')
            ->selectSub(
                PharmacyStockMovement::selectRaw('COALESCE(SUM(quantity), 0)')
                    ->whereColumn('drug_id', 'drugs.id')
                    ->where('store_id', $store?->id ?? 0),
                'stock_balance'
            )
            // The chargeable generic price — same rule DrugPrice::resolve
            // applies: latest approved effective_from <= today, no
            // category scope (category prices only override per-tier).
            ->selectSub(
                DrugPrice::select('price')
                    ->whereColumn('drug_id', 'drugs.id')
                    ->whereNull('patient_category_id')
                    ->where('status', 'approved')
                    ->where('effective_from', '<=', now()->toDateString())
                    ->orderByDesc('effective_from')
                    ->orderByDesc('id')
                    ->limit(1),
                'selling_price'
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
            'item_category' => $model->itemCategory?->name,
            'item_subcategory' => $model->itemSubcategory?->name,
            'generic' => $model->genericName?->name,
            'drug_class' => $model->drugClass?->name,
            'manufacturer' => $model->manufacturer?->name,
            'storage_condition' => $model->storageCondition?->name,
            'is_formulary_label' => $model->is_formulary === null ? 'Unassessed'
                : ($model->is_formulary ? 'Formulary' : 'Non-formulary'),
            // String form for the select options ('1'/'0'); blank = unassessed.
            'is_formulary' => $model->is_formulary === null ? '' : ($model->is_formulary ? '1' : '0'),
            'allergens' => $model->allergens->pluck('name')->implode(', '),
            'allergen_ids' => $model->allergens->pluck('id')->all(),
            'stock' => (float) ($model->stock_balance ?? 0),
            'selling_price' => $model->selling_price !== null ? (float) $model->selling_price : null,
            // The edit form's Selling price field = the live resolved
            // generic price — saving an unchanged value posts nothing
            // (the afterSave no-change guard), changing it posts a
            // new pending row like before.
            'price' => $model->selling_price !== null ? (float) $model->selling_price : null,
            // I-8 — the cost never leaves the server for non-cost users.
            'cost_price' => $this->canSeeCost() && $model->cost_price !== null
                ? (float) $model->cost_price : null,
            'margin_percent' => $this->canSeeCost() && $model->margin_percent !== null
                ? (float) $model->margin_percent : null,
            // The column shows the EFFECTIVE margin — an unset product
            // inherits the company default, so display it marked as such
            // (25% vs "50% (default)") instead of a blank that reads as
            // "no margin".
            'margin_display' => $this->marginDisplay($model),
        ];
    }

    protected function marginDisplay(Model $model): ?string
    {
        if (! $this->canSeeCost()) {
            return null;
        }

        $own = $model->margin_percent !== null ? (float) $model->margin_percent : null;
        $effective = $own ?? $this->companyDefaultMargin();
        if ($effective === null) {
            return null;
        }

        $pct = rtrim(rtrim(number_format($effective, 2, '.', ''), '0'), '.');

        return $own === null ? $pct.'% (default)' : $pct.'%';
    }

    protected function props(): array
    {
        $opts = fn ($class) => $class::query()->where('active', true)
            ->orderBy('name')->get(['id', 'name']);

        return [
            'dosageFormOptions' => $opts(DosageForm::class),
            'itemCategoryOptions' => $opts(ItemCategory::class),
            // Subcategory options carry the parent in the label —
            // "Medicines · Tablets" — the drug form can't cascade.
            'itemSubcategoryOptions' => ItemSubcategory::query()->where('active', true)
                ->with('category:id,name')->orderBy('name')
                ->get(['id', 'name', 'item_category_id'])
                ->map(fn ($s) => ['id' => $s->id,
                    'name' => $s->category ? "{$s->category->name} · {$s->name}" : $s->name]),
            'genericNameOptions' => $opts(GenericName::class),
            'drugClassOptions' => $opts(DrugClass::class),
            'manufacturerOptions' => $opts(Manufacturer::class),
            'storageConditionOptions' => $opts(StorageCondition::class),
            'uomOptions' => $opts(UnitOfMeasure::class),
            // A8.17 — tri-state: blank = unassessed (no warning).
            'formularyOptions' => [
                ['value' => '1', 'label' => 'Formulary'],
                ['value' => '0', 'label' => 'Non-formulary'],
            ],
            'allergenOptions' => Allergen::query()->where('active', true)
                ->where('category', 'drug')->orderBy('name')->get(['id', 'name']),
            'patientCategoryOptions' => PatientCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'margin_percent'])
                ->map(fn (PatientCategory $c) => $this->canSeeCost()
                    ? $c->only('id', 'name', 'margin_percent')
                    : $c->only('id', 'name')),
        ];
    }

    /** Cost price lands in the audit diff even when the actor can't
     *  see the field — the trail stays complete (U-2). */
    protected function auditExtras(Model $model): array
    {
        return [
            'item_category' => $model->itemCategory()->first()?->name,
            'item_subcategory' => $model->itemSubcategory()->first()?->name,
            'generic' => $model->genericName()->first()?->name,
            'drug_class' => $model->drugClass()->first()?->name,
            'manufacturer' => $model->manufacturer()->first()?->name,
            'storage_condition' => $model->storageCondition()->first()?->name,
            'base_uom' => $model->baseUom()->first()?->name,
            'is_formulary' => $model->is_formulary,
            'cost_price' => $model->cost_price !== null ? (float) $model->cost_price : null,
            'margin_percent' => $model->margin_percent !== null ? (float) $model->margin_percent : null,
        ];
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
                ['key' => 'item_category', 'header' => 'Category'],
                ['key' => 'generic', 'header' => 'Generic'],
                ['key' => 'is_formulary_label', 'header' => 'Formulary'],
                ['key' => 'controlled', 'header' => 'Controlled', 'type' => 'boolean'],
                ['key' => 'is_consumable', 'header' => 'Consumable', 'type' => 'boolean'],
                ['key' => 'allergens', 'header' => 'Triggers allergy'],
                ['key' => 'stock', 'header' => 'Stock (my store)'],
                ...($canSeeCost ? [['key' => 'cost_price', 'header' => 'Cost', 'type' => 'money'],
                    ['key' => 'margin_display', 'header' => 'Margin %']] : []),
                ['key' => 'selling_price', 'header' => 'Selling', 'type' => 'money'],
            ],
            'fields' => [
                ['name' => 'strength', 'label' => 'Strength', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. 500mg, 250mg/5ml'],
                ['name' => 'dosage_form_id', 'label' => 'Dosage form', 'type' => 'select',
                    'optionsKey' => 'dosageFormOptions', 'span' => 'half'],
                // A8.1/2/4/5/13/19 — the catalogue-side masters.
                ['name' => 'item_category_id', 'label' => 'Item category', 'type' => 'select',
                    'optionsKey' => 'itemCategoryOptions', 'span' => 'half'],
                ['name' => 'item_subcategory_id', 'label' => 'Sub-category', 'type' => 'select',
                    'optionsKey' => 'itemSubcategoryOptions', 'span' => 'half'],
                ['name' => 'generic_name_id', 'label' => 'Generic name', 'type' => 'select',
                    'optionsKey' => 'genericNameOptions', 'span' => 'half',
                    'hint' => 'The INN substance — interactions key off this'],
                ['name' => 'drug_class_id', 'label' => 'Drug class', 'type' => 'select',
                    'optionsKey' => 'drugClassOptions', 'span' => 'half'],
                ['name' => 'manufacturer_id', 'label' => 'Manufacturer', 'type' => 'select',
                    'optionsKey' => 'manufacturerOptions', 'span' => 'half'],
                ['name' => 'storage_condition_id', 'label' => 'Storage condition', 'type' => 'select',
                    'optionsKey' => 'storageConditionOptions', 'span' => 'half'],
                ['name' => 'base_uom_id', 'label' => 'Stock-keeping unit', 'type' => 'select',
                    'optionsKey' => 'uomOptions', 'span' => 'half',
                    'hint' => 'A8.12 — the unit stock counts in; pack conversions live on the UoM conversions page'],
                ['name' => 'is_formulary', 'label' => 'Formulary / EML', 'type' => 'select',
                    'optionsKey' => 'formularyOptions', 'span' => 'half',
                    'hint' => 'A8.17 — non-formulary picks soft-warn the prescriber at Rx time'],
                ['name' => 'controlled', 'label' => 'Controlled / restricted drug', 'type' => 'checkbox',
                    'span' => 'inline',
                    'hint' => 'Register entry + second signature at dispensing'],
                ['name' => 'pregnancy_caution', 'label' => 'Caution in pregnancy', 'type' => 'checkbox',
                    'span' => 'inline'],
                ['name' => 'is_consumable', 'label' => 'Consumable / clinical supply', 'type' => 'checkbox',
                    'span' => 'inline',
                    'hint' => 'Gauze, sutures, drapes — procedure rooms deduct it as material usage (B4.10). Never prescribable.'],
                ...($canSeeCost ? [[
                    'name' => 'cost_price', 'label' => 'Cost price', 'type' => 'number', 'step' => 'any', 'span' => 'half',
                    'hint' => 'Reference purchase cost — pre-fills order lines and auto-refreshes to the last received cost (I-8).',
                ], [
                    'name' => 'margin_percent', 'label' => 'Margin %', 'type' => 'number', 'step' => 'any', 'span' => 'half',
                    'default' => $this->companyDefaultMargin(),
                    'hint' => 'Markup over cost — suggests the selling price. Pre-filled with the company default; clear it to inherit silently, or type a product-specific value.',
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
            // Selling price derives from cost × (1 + margin%) — MasterPage
            // re-runs this when either source field changes; a hand-typed
            // price always wins. Margin precedence mirrors A8.24:
            // picked category → this drug's margin → company default.
            'computed' => [[
                'target' => 'price', 'kind' => 'cost_margin',
                'sources' => ['cost_price', 'margin_percent', 'price_patient_category_id'],
                'cost' => 'cost_price', 'margin' => 'margin_percent',
                'categoryField' => 'price_patient_category_id',
                'categoryOptionsKey' => 'patientCategoryOptions',
                'defaultMargin' => $this->companyDefaultMargin(),
            ]],
            // Row-level links — MasterPage renders an icon button per entry.
            // href is a server-built __ID__ template (same as meta.routes).
            'rowActions' => [
                ['label' => 'Stock movements', 'icon' => 'history',
                    'href' => route('masters.drugs.movements', '__ID__')],
            ],
            'importColumns' => 'code, name, description, display_order, active, strength, controlled, pregnancy_caution, is_consumable, facilities',
        ];
    }
}
