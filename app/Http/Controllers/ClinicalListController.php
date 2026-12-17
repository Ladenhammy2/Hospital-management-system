<?php

namespace App\Http\Controllers;

use App\Models\Allergen;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\ReactionSeverity;
use App\Services\AuditLogger;
use App\Services\ClinicalListService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.5 — Allergy & Chronic Condition List: the patient's permanent
 *  safety record, maintained from one board and read by the chart
 *  banner (C-1) and the prescription check (C-2). Reached from the
 *  patient profile and the consultation chart — the list is
 *  patient-scoped, not visit-scoped. */
class ClinicalListController extends Controller
{
    public function show(Patient $patient): Response
    {
        // Bindings resolve pre-tenant-context — re-verify the patient
        // exists under the resolved scope before rendering PHI (S-7).
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B5.5',
            reason: "Allergy/condition list viewed for {$patient->mrn}");

        $patient->loadMissing([
            'gender:id,name', 'bloodGroup:id,name',
            'allergies' => fn ($q) => $q->orderByRaw("status = 'resolved'")
                ->latest('id')
                ->with(['allergen:id,name,category', 'severity:id,name', 'recordedBy:id,name', 'resolvedBy:id,name']),
            'conditions' => fn ($q) => $q->orderByRaw("status = 'resolved'")
                ->latest('id')
                ->with(['recordedBy:id,name', 'resolvedBy:id,name']),
        ]);

        return Inertia::render('Patients/Allergies', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
                'sex' => $patient->gender?->name,
                'age' => $patient->ageLabel(),
                'blood_group' => $patient->bloodGroup?->name,
            ],
            'allergies' => $patient->allergies->map(fn (PatientAllergy $a) => [
                'id' => $a->id,
                'allergen' => $a->allergenName(),
                'category' => $a->allergen?->category,
                'is_drug' => $a->isDrugAllergy(),
                'reaction' => $a->reaction,
                'severity' => $a->severity?->name,
                'noted_on' => $a->noted_on?->toDateString(),
                'status' => $a->status,
                'note' => $a->note,
                'recorded_by' => $a->recordedBy?->name,
                'recorded_at' => $a->created_at?->toIso8601String(),
                'resolved_by' => $a->resolvedBy?->name,
                'resolved_at' => $a->resolved_at?->toIso8601String(),
                'resolution_note' => $a->resolution_note,
            ])->all(),
            'conditions' => $patient->conditions->map(fn (PatientCondition $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'code' => $c->code,
                'diagnosed_on' => $c->diagnosed_on?->toDateString(),
                'status' => $c->status,
                'note' => $c->note,
                'recorded_by' => $c->recordedBy?->name,
                'recorded_at' => $c->created_at?->toIso8601String(),
                'resolved_by' => $c->resolvedBy?->name,
                'resolved_at' => $c->resolved_at?->toIso8601String(),
                'resolution_note' => $c->resolution_note,
            ])->all(),
            // Pickers — only what this facility offers (S-7).
            'allergenOptions' => Allergen::query()->where('active', true)
                ->forBranch($patient->branch_id)
                ->orderBy('category')->orderBy('name')
                ->get(['id', 'name', 'category']),
            'severityOptions' => ReactionSeverity::query()->where('active', true)
                ->forBranch($patient->branch_id)
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function storeAllergy(Request $request, Patient $patient, ClinicalListService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);

        $companyId = $request->user()->company_id;

        $data = $request->validate([
            'allergen_id' => ['nullable', 'integer',
                Rule::exists('allergens', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at')
                    ->where('active', true)],
            'other_allergen' => ['nullable', 'string', 'max:100', 'required_without:allergen_id'],
            'reaction' => ['nullable', 'string', 'max:200'],
            'severity_id' => ['nullable', 'integer',
                Rule::exists('reaction_severities', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at')
                    ->where('active', true)],
            'noted_on' => ['nullable', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // Registry, not log: one active entry per allergen per patient.
        $dupe = $patient->allergies()->active()
            ->where(fn ($q) => $q
                ->when(isset($data['allergen_id']),
                    fn ($s) => $s->where('allergen_id', $data['allergen_id']),
                    fn ($s) => $s->whereNull('allergen_id')
                        ->whereRaw('LOWER(other_allergen) = ?', [mb_strtolower(trim($data['other_allergen'] ?? ''))])))
            ->exists();

        if ($dupe) {
            throw ValidationException::withMessages([
                'allergen_id' => 'That allergy is already on the active list.',
            ]);
        }

        $service->addAllergy($patient, $data, $request->user());

        return back()->with('success', 'Allergy recorded.');
    }

    public function resolveAllergy(Request $request, PatientAllergy $allergy, ClinicalListService $service): RedirectResponse
    {
        abort_unless(PatientAllergy::whereKey($allergy->id)->exists(), 404);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $service->resolveAllergy($allergy, $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$allergy->allergenName()} resolved.");
    }

    public function storeCondition(Request $request, Patient $patient, ClinicalListService $service): RedirectResponse
    {
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:20'],
            'diagnosed_on' => ['nullable', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $dupe = $patient->conditions()->where('status', '!=', 'resolved')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])
            ->exists();

        if ($dupe) {
            throw ValidationException::withMessages([
                'name' => 'That condition is already on the current list.',
            ]);
        }

        $service->addCondition($patient, $data, $request->user());

        return back()->with('success', 'Chronic condition recorded.');
    }

    public function transitionCondition(Request $request, PatientCondition $condition, ClinicalListService $service): RedirectResponse
    {
        abort_unless(PatientCondition::whereKey($condition->id)->exists(), 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(PatientCondition::STATUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->transitionCondition($condition, $data['status'], $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Condition {$condition->name} → {$data['status']}.");
    }
}
