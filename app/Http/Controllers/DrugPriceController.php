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
                'price' => (float) $p->price,
                'effective_from' => $p->effective_from?->toDateString(),
                'status' => $p->status,
                'created_by' => $p->createdBy?->name,
                'created_by_id' => $p->created_by,
                'approved_by' => $p->approvedBy?->name,
                'approved_at' => $p->approved_at?->toDateTimeString(),
                'created_at' => $p->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Pharmacy/Prices', [
            'rows' => $rows,
            'drugOptions' => Drug::where('active', true)->orderBy('name')
                ->get(['id', 'name', 'strength', 'dosage_form_id'])
                ->map(fn (Drug $d) => ['value' => $d->id, 'label' => $d->label()]),
            'categoryOptions' => PatientCategory::where('active', true)->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (PatientCategory $c) => ['value' => $c->id, 'label' => $c->name]),
            'routes' => [
                'store' => route('pharmacy.prices.store'),
                'approve' => route('pharmacy.prices.approve', '__ID__'),
                'destroy' => route('pharmacy.prices.destroy', '__ID__'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'drug_id' => ['required', 'integer', Rule::exists('drugs', 'id')->where('company_id', $user->company_id)],
            'patient_category_id' => ['nullable', 'integer', Rule::exists('patient_categories', 'id')->where('company_id', $user->company_id)],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'effective_from' => ['required', 'date'],
        ]);

        $price = DrugPrice::create($data + ['status' => 'pending']);
        AuditLogger::record('create', $price, new: [
            'drug_id' => $price->drug_id, 'patient_category_id' => $price->patient_category_id,
            'price' => (float) $price->price, 'effective_from' => $price->effective_from->toDateString(),
        ], module: $this->module, pageKey: 'A8.24', reason: 'Drug price row created — pending approval (M-6)');

        return back()->with('success', 'Price saved as pending — a second user must approve it before it is chargeable.');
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
