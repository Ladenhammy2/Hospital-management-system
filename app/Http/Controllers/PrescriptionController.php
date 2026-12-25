<?php

namespace App\Http\Controllers;

use App\Models\AdministrationRoute;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Frequency;
use App\Models\Patient;
use App\Models\PharmacyStockMovement;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Store;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\PrescriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.6 — prescription entry: the drug feed + item writes + sign /
 *  cancel + the printable Rx. The list rides inside the B5.2 chart
 *  payload like notes and diagnoses. */
class PrescriptionController extends Controller
{
    /** Drug picker feed — active, this facility's (S-7), with the
     *  allergen links so the UI can pre-flag C-2 conflicts. */
    public function searchDrugs(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.6',
            reason: 'Drug catalogue search: '.mb_substr($q, 0, 60));

        $rows = Drug::query()
            ->where('active', true)
            ->where('is_consumable', false)   // B4.10 — consumables aren't prescribable
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->with(['dosageForm:id,name', 'allergens:id,name', 'genericName:id,name'])
            ->get(['id', 'name', 'strength', 'dosage_form_id', 'controlled', 'pregnancy_caution',
                'generic_name_id', 'is_formulary']);

        // Stock the picker reports is the BRANCH pharmacy's (the store
        // a pharmacist would dispense from), not the prescriber's — a
        // doctor with no store assignment still needs the figure.
        // One grouped SUM for the whole result set — no N+1.
        $store = Store::pharmacyForBranch($request->user()->branch_id);
        $stock = $store
            ? PharmacyStockMovement::where('store_id', $store->id)
                ->whereIn('drug_id', $rows->pluck('id'))
                ->groupBy('drug_id')
                ->selectRaw('drug_id, SUM(quantity) AS bal')
                ->pluck('bal', 'drug_id')
            : collect();

        // A8.24 price preview — the composer shows what the line will
        // bill. Optional patient_id picks that patient's category row
        // (the Rx bill resolves the same way at signing).
        $catId = ($pid = $request->integer('patient_id'))
            ? Patient::find($pid)?->patient_category_id
            : null;
        $generic = [];
        $byCategory = [];
        foreach (DrugPrice::whereIn('drug_id', $rows->pluck('id'))
            ->where('status', 'approved')->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['drug_id', 'patient_category_id', 'price']) as $p) {
            if ($p->patient_category_id === null) {
                $generic[$p->drug_id] ??= (float) $p->price;
            } else {
                $byCategory[$p->drug_id][$p->patient_category_id] ??= (float) $p->price;
            }
        }
        $priceFor = fn (int $id) => $catId && isset($byCategory[$id][$catId])
            ? $byCategory[$id][$catId] : ($generic[$id] ?? null);

        return response()->json($rows->map(fn ($d) => [
            'id' => $d->id,
            'name' => $d->name,
            'label' => $d->label(),
            'form' => $d->dosageForm?->name,
            'controlled' => $d->controlled,
            'pregnancy_caution' => $d->pregnancy_caution,
            // A8.17 — false (not null) is the warnable state; null = unassessed.
            'is_formulary' => $d->is_formulary,
            'generic' => $d->genericName?->name,
            'allergens' => $d->allergens->pluck('name')->all(),
            'stock' => $store ? (float) ($stock[$d->id] ?? 0) : null,
            'price' => $priceFor($d->id),
        ])->all());
    }

    public function storeItem(Visit $visit, Request $request, PrescriptionService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $data = $request->validate($this->itemRules($request));

        $encounter = $visit->currentEncounter();
        if (! $encounter?->isOpen()) {
            return back()->withErrors(['drug' => 'No open encounter — start the consultation first.']);
        }

        try {
            $item = $service->addItem($encounter, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $flag = $item->allergy_conflict ? ' — ALLERGY CONFLICT, an override reason will be needed at signing.'
            : ($item->pregnancy_flag ? ' — caution in pregnancy flagged.' : '');

        return back()->with('success', "{$item->drugLabel()} added{$flag}");
    }

    public function removeItem(Visit $visit, PrescriptionItem $item, Request $request, PrescriptionService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $item->prescription);

        try {
            $service->removeItem($item, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Item removed.');
    }

    public function sign(Visit $visit, Prescription $prescription, Request $request, PrescriptionService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $prescription);
        $data = $request->validate([
            'overrides' => ['array'],
            'overrides.*' => ['string', 'max:300'],
        ]);

        try {
            $service->sign($prescription, $request->user(), $data['overrides'] ?? []);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Prescription signed — it is on the pharmacy queue.');
    }

    public function cancel(Visit $visit, Prescription $prescription, Request $request, PrescriptionService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $prescription);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancel($prescription, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Prescription cancelled — the pharmacy will not dispense it.');
    }

    /** The printable Rx sheet — C-1 identifiers + C-9 prescriber. */
    public function print(Prescription $prescription): Response
    {
        // Bound without a visit — re-verify under the resolved
        // scope before the PHI sheet renders (S-7).
        abort_unless(Prescription::whereKey($prescription->id)->exists(), 404);

        $prescription->loadMissing([
            'encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'encounter.visit.patient.gender:id,name',
            'items.drug.dosageForm', 'items.frequency:id,name,code', 'items.route:id,name,code',
            'items.diagnosis:id,diagnosis_code_id,other_diagnosis,type', 'items.diagnosis.code:id,code,name',
            'prescriber:id,name',
        ]);

        $patient = $prescription->encounter->visit?->patient;
        // C-9 — the prescriber's council registration number, via the
        // staff→doctor link (User has no direct doctorProfile).
        $regNo = $prescription->prescriber
            ? \App\Models\Staff::where('user_id', $prescription->prescriber->id)
                ->first()?->doctorProfile?->registration_number
            : null;

        AuditLogger::record('view', $prescription, module: 'consultations', pageKey: 'B5.6',
            reason: "Prescription #{$prescription->id} printed");

        return Inertia::render('Prescriptions/Print', [
            'rx' => [
                'id' => $prescription->id,
                'status' => $prescription->status,
                'signed_by' => $prescription->signedBy?->name ?? $prescription->prescriber?->name,
                'signed_at' => $prescription->signed_at?->toIso8601String(),
                'prescriber_reg' => $regNo,
            ],
            'patient' => $patient ? [
                'name' => $patient->fullName(),
                'mrn' => $patient->mrn,
                'sex' => $patient->gender?->name,
                'age' => $patient->ageLabel(),
            ] : null,
            'visit_number' => $prescription->encounter->visit?->visit_number,
            'items' => $prescription->items->map(fn ($i) => [
                'drug' => $i->drugLabel(),
                'dose' => $i->doseLine(),
                'controlled' => (bool) $i->drug?->controlled,
                'indication' => $i->diagnosis?->label(),
            ])->all(),
        ]);
    }

    /** Parentage + tenant re-verify — bindings resolve
     *  pre-tenant-context (S-7/Z-1). $rx is nullable: a
     *  scope-filtered parent relation hands back null. */
    protected function abortIfOffVisit(Visit $visit, ?Prescription $rx): void
    {
        abort_unless(
            $rx
            && $rx->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && Prescription::whereKey($rx->id)->exists(),
            404
        );
    }

    protected function itemRules(Request $request): array
    {
        $company = $request->user()->company_id;

        return [
            'drug_id' => ['nullable', 'integer', 'required_without:other_drug',
                Rule::exists('drugs', 'id')->where('company_id', $company)->where('active', true)],
            'other_drug' => ['nullable', 'string', 'max:200', 'required_without:drug_id'],
            'dose_amount' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'dose_unit' => ['required', Rule::in(PrescriptionItem::DOSE_UNITS)],
            'frequency_id' => ['required', 'integer',
                Rule::exists('frequencies', 'id')->where('company_id', $company)->where('active', true)],
            'duration_days' => ['required', 'integer', 'min:1', 'max:365'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'quantity_unit' => ['required', Rule::in(PrescriptionItem::QUANTITY_UNITS)],
            'route_id' => ['required', 'integer',
                Rule::exists('administration_routes', 'id')->where('company_id', $company)->where('active', true)],
            'sig' => ['nullable', 'string', 'max:300'],
            'diagnosis_id' => ['nullable', 'integer',
                Rule::exists('diagnoses', 'id')->where('company_id', $company)],
        ];
    }
}
