<?php

namespace App\Http\Controllers;

use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\PatientCategory;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.24 — effective-dated drug prices (M-2). Every new row lands as
 *  `pending`; a *different* user must approve it (M-6/Z-4) before it
 *  becomes chargeable — unless the role holds the A8.24S self-approval
 *  override (same pattern as B6.6S/B7.3S). Approving supersedes any
 *  older approved row for the same drug+category so resolution is
 *  deterministic. History is kept — old rows are superseded/soft-deleted,
 *  never edited (D-7). */
class DrugPriceController extends Controller
{
    protected string $module = 'pharmacy';

    public function index(): Response
    {
        // I-8 — cost and the margins that reveal it ship only to users
        // allowed to see cost data; everyone else gets a plain form.
        $canSeeCost = (bool) request()->user()?->hasPermission('B8.6', 'edit');

        $rows = DrugPrice::with(['drug:id,name,strength,dosage_form_id', 'drug.dosageForm:id,name',
            'patientCategory:id,name', 'createdBy:id,name', 'approvedBy:id,name'])
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (DrugPrice $p) => [
                'id' => $p->id,
                'drug' => $p->drug?->label(),
                'drug_id' => $p->drug_id,
                'patient_category' => $p->patientCategory?->name,
                'patient_category_id' => $p->patient_category_id,
                'price' => (float) $p->price,
                'effective_from' => $p->effective_from?->toDateString(),
                'status' => $p->status,
                'created_by' => $p->createdBy?->name,
                'created_by_id' => $p->created_by,
                'approved_by' => $p->approvedBy?->name,
                'approved_at' => $p->approved_at?->toDateTimeString(),
                'created_at' => $p->created_at?->toDateTimeString(),
            ]);

        // Company fallback — blank means "no default", not "0% markup".
        $rawDefault = \App\Models\Setting::query()
            ->where('key', 'finance.default_margin_percent')
            ->whereNull('company_id')->value('value');
        $defaultMargin = ($rawDefault === null || $rawDefault === '') ? null : (float) $rawDefault;

        return Inertia::render('Pharmacy/Prices', [
            'rows' => $rows,
            'drugOptions' => Drug::where('active', true)->orderBy('name')
                ->get(['id', 'name', 'strength', 'dosage_form_id', 'cost_price', 'margin_percent'])
                ->map(fn (Drug $d) => [
                    'value' => $d->id, 'label' => $d->label(),
                    ...($canSeeCost ? [
                        'cost_price' => $d->cost_price !== null ? (float) $d->cost_price : null,
                        'margin_percent' => $d->margin_percent !== null ? (float) $d->margin_percent : null,
                    ] : []),
                ]),
            'categoryOptions' => PatientCategory::where('active', true)->orderBy('name')
                ->get(['id', 'name', 'margin_percent'])
                ->map(fn (PatientCategory $c) => [
                    'value' => $c->id, 'label' => $c->name,
                    ...($canSeeCost ? [
                        'margin_percent' => $c->margin_percent !== null ? (float) $c->margin_percent : null,
                    ] : []),
                ]),
            'defaultMargin' => $canSeeCost ? $defaultMargin : null,
            'routes' => [
                'store' => route('pharmacy.prices.store'),
                'update' => route('pharmacy.prices.update', '__ID__'),
                'approve' => route('pharmacy.prices.approve', '__ID__'),
                'destroy' => route('pharmacy.prices.destroy', '__ID__'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->priceRules($request->user()));

        $price = DrugPrice::create($data + ['status' => 'pending']);
        AuditLogger::record('create', $price, new: $this->rowSnapshot($price),
            module: $this->module, pageKey: 'A8.24', reason: 'Drug price row created — pending approval (M-6)');

        return back()->with('success', 'Price saved as pending — a second user must approve it before it is chargeable.');
    }

    /** Edit a PENDING row in place — it is not chargeable yet, so the
     *  corrected values still ride the same second-user approval.
     *  Approved/superseded rows are history (D-7): "revising" a live
     *  price is a new pending row through store(), never a mutation. */
    public function update(Request $request, int $id): RedirectResponse
    {
        $price = DrugPrice::findOrFail($id);

        if (! $price->isPending()) {
            AuditLogger::record('denied', $price, module: $this->module, pageKey: 'A8.24',
                reason: 'Attempt to edit non-pending price row blocked (D-7)');
            return back()->with('error', 'Only pending rows can be edited — revise an approved price by posting a new row.');
        }

        $data = $request->validate($this->priceRules($request->user()));

        $old = $this->rowSnapshot($price);
        $price->update($data + ['updated_by' => $request->user()->id]);
        AuditLogger::record('update', $price, old: $old, new: $this->rowSnapshot($price),
            module: $this->module, pageKey: 'A8.24', reason: 'Pending drug price row edited — still awaiting approval');

        return back()->with('success', 'Pending price updated — a second user must still approve it before it is chargeable.');
    }

    protected function priceRules($user): array
    {
        return [
            'drug_id' => ['required', 'integer', Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'patient_category_id' => ['nullable', 'integer', Rule::exists('patient_categories', 'id')->where('company_id', $user->company_id)],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'effective_from' => ['required', 'date'],
        ];
    }

    protected function rowSnapshot(DrugPrice $price): array
    {
        return [
            'drug_id' => $price->drug_id, 'patient_category_id' => $price->patient_category_id,
            'price' => (float) $price->price, 'effective_from' => $price->effective_from->toDateString(),
        ];
    }

    /** M-6/Z-4: approver MUST differ from the row creator, unless the
     *  role holds the A8.24S self-approval override. */
    public function approve(Request $request, int $id): RedirectResponse
    {
        $price = DrugPrice::findOrFail($id);
        $user = $request->user();

        if (!$price->isPending()) {
            return back()->with('error', 'Only a pending price row can be approved.');
        }
        if ($price->created_by === $user->id && ! $user->hasPermission('A8.24S', 'approve')) {
            AuditLogger::record('denied', $price, module: $this->module, pageKey: 'A8.24',
                reason: 'Self-approval of a safety-critical price attempt blocked (Z-4)');
            return back()->with('error', 'Separation of duty: you created this row — a different user must approve it.');
        }
        $selfApproved = $price->created_by === $user->id;

        DB::transaction(function () use ($price, $user) {
            $price->lockForUpdate();
            // Newer approved row for the same drug+category becomes the
            // winner — but only within THIS row's scope: a category
            // approval must not supersede the generic fallback other
            // categories still resolve against.
            DrugPrice::where('drug_id', $price->drug_id)
                ->where('status', 'approved')
                ->when($price->patient_category_id,
                    fn ($q) => $q->where('patient_category_id', $price->patient_category_id),
                    fn ($q) => $q->whereNull('patient_category_id'))
                ->where('effective_from', '<=', $price->effective_from)
                ->update(['status' => 'superseded', 'updated_by' => $user->id]);

            $price->forceFill([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();
        });

        AuditLogger::record('approve', $price, new: ['status' => 'approved', 'approved_by' => $user->id],
            module: $this->module, pageKey: 'A8.24',
            reason: 'Drug price approved'.($selfApproved ? ' (self — A8.24S override)' : ' (Z-4 two-person rule)'));

        return back()->with('success', 'Price approved — it now resolves for dispensing charges.');
    }

    /** Void a pending row; approved history is never deleted (D-7). */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $price = DrugPrice::findOrFail($id);

        if (!$price->isPending()) {
            AuditLogger::record('denied', $price, module: $this->module, pageKey: 'A8.24',
                reason: 'Attempt to delete non-pending price row blocked (D-7)');
            return back()->with('error', 'Only pending rows can be removed — approved history is kept.');
        }

        $old = ['price' => (float) $price->price, 'effective_from' => $price->effective_from->toDateString()];
        $price->delete();
        AuditLogger::record('delete', $price, old: $old, module: $this->module, pageKey: 'A8.24',
            reason: 'Pending drug price row removed');

        return back()->with('success', 'Pending price row removed.');
    }
}
