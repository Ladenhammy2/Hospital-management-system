<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Services\AuditLogger;
use App\Services\PatientRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B1.1 New Patient Registration + B1.2 patient list. Thin shell:
 *  validation rules and the register workflow live in
 *  PatientRegistrationService (K-4). */
class PatientController extends Controller
{
    /** B1.2 — patient list for the actor's facility. Rows are
     *  company+branch scoped by the model's global scopes; the read
     *  itself is audited per U-2/S-13. */
    public function index(): Response
    {
        AuditLogger::record('view', null, module: 'patients', pageKey: 'B1.2', reason: 'Patient list viewed');

        $patients = Patient::withTrashed()
            ->with(['gender:id,name', 'category:id,name,colour_tag'])
            ->whereNull('merged_into_id')
            ->orderByDesc('registered_at')
            ->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'mrn' => $p->mrn,
                'name' => $p->fullName(),
                'age' => $p->dob ? $p->dob->age : null,
                'dob_estimated' => $p->dob_estimated,
                'sex' => $p->gender?->name,
                'phone' => $p->phone,
                'category' => $p->category?->name,
                'colour' => $p->category?->colour_tag,
                'last_visit' => null, // populated when B3.x visits exist
                'unidentified' => $p->is_unidentified,
                'status' => $p->status,
                'deleted_at' => $p->deleted_at?->toIso8601String(),
                'registered_at' => $p->registered_at?->toIso8601String(),
            ]);

        return Inertia::render('Patients/Index', [
            'rows' => $patients,
        ]);
    }

    public function create(): Response
    {
        $branchId = request()->user()->branch_id;

        $options = function (string $model) use ($branchId) {
            return $model::query()->where('active', true)->forBranch($branchId)
                ->orderBy('name')->get(['id', 'name']);
        };

        return Inertia::render('Patients/New', [
            'requiredFields' => PatientRegistrationService::requiredFields(),
            'options' => [
                'titles' => $options(\App\Models\Title::class),
                'genders' => $options(\App\Models\Gender::class),
                'idTypes' => $options(\App\Models\IdType::class),
                'nationalities' => $options(\App\Models\Nationality::class),
                'ethnicGroups' => $options(\App\Models\EthnicGroup::class),
                'religions' => $options(\App\Models\Religion::class),
                'maritalStatuses' => $options(\App\Models\MaritalStatus::class),
                'occupations' => $options(\App\Models\Occupation::class),
                'educationLevels' => $options(\App\Models\EducationLevel::class),
                'languages' => $options(\App\Models\Language::class),
                'bloodGroups' => $options(\App\Models\BloodGroup::class),
                'patientCategories' => $options(\App\Models\PatientCategory::class),
                'referralSources' => $options(\App\Models\ReferralSource::class),
                'relationshipTypes' => $options(\App\Models\RelationshipType::class),
            ],
            // The address cascade is fed from the same tree listing the
            // A4.11 page ships — leaf selection at any level is valid.
            'locations' => \App\Models\Location::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'parent_id', 'level']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $service = new PatientRegistrationService;

        $data = $request->validate($service->rules($request->user()->company_id));

        $patient = $service->register($data, $request->file('photo'));

        return redirect()->route('patients.create')
            ->with('success', "Patient {$patient->fullName()} registered — MRN {$patient->mrn}.");
    }

    /** Resolve the record through the tenant scopes — done inside the
     *  method (not implicit binding) because route binding runs before
     *  ResolveTenantContext in the middleware stack, which would let a
     *  cross-facility id slip through. Out-of-scope → 404 (S-5). */
    protected function findPatient(mixed $id): Patient
    {
        return Patient::query()->findOrFail($id);
    }

    /** B1.3 — patient profile. Every read of a patient record is
     *  audited (U-2). */
    public function show($id): Response
    {
        $patient = $this->findPatient($id);
        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.3', reason: 'Profile viewed');

        $patient->load([
            'title:id,name', 'gender:id,name', 'idType:id,name', 'nationality:id,name',
            'ethnicGroup:id,name', 'religion:id,name', 'maritalStatus:id,name',
            'occupation:id,name', 'educationLevel:id,name', 'language:id,name',
            'location:id,name,parent_id,level', 'bloodGroup:id,name',
            'category:id,name,colour_tag', 'referralSource:id,name',
            'nokRelationship:id,name', 'mergedInto:id,mrn,first_name,last_name',
            'mergedFrom:id,mrn,first_name,last_name',
        ]);

        $history = \App\Models\AuditEntry::query()
            ->where('record_type', Patient::class)->where('record_id', $patient->id)
            ->with('user:id,name')->latest()->limit(25)->get()
            ->map(fn (\App\Models\AuditEntry $e) => [
                'action' => $e->action,
                'reason' => $e->reason,
                'user' => $e->user?->name,
                'at' => $e->created_at?->toIso8601String(),
                'changes' => $this->diffSummary($e->old_values, $e->new_values),
            ]);

        return Inertia::render('Patients/Show', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'full_name' => $patient->fullName(),
                'status' => $patient->status,
                'deleted_at' => $patient->deleted_at?->toIso8601String(),
                'is_unidentified' => $patient->is_unidentified,
                'registered_at' => $patient->registered_at?->toIso8601String(),
                'branch_name' => $patient->branch?->name,
                'title' => $patient->title?->name,
                'gender' => $patient->gender?->name,
                'dob' => $patient->dob?->toDateString(),
                'dob_estimated' => $patient->dob_estimated,
                'age_label' => $patient->ageLabel(),
                'phone' => $patient->phone,
                'alt_phone' => $patient->alt_phone,
                'email' => $patient->email,
                'id_type' => $patient->idType?->name,
                'id_number' => $patient->id_number,
                'nationality' => $patient->nationality?->name,
                'ethnic_group' => $patient->ethnicGroup?->name,
                'religion' => $patient->religion?->name,
                'marital_status' => $patient->maritalStatus?->name,
                'occupation' => $patient->occupation?->name,
                'education_level' => $patient->educationLevel?->name,
                'language' => $patient->language?->name,
                'blood_group' => $patient->bloodGroup?->name,
                'category' => $patient->category?->name,
                'category_colour' => $patient->category?->colour_tag,
                'referral_source' => $patient->referralSource?->name,
                'nok_name' => $patient->nok_name,
                'nok_relationship' => $patient->nokRelationship?->name,
                'nok_phone' => $patient->nok_phone,
                'landmark' => $patient->landmark,
                'has_photo' => $patient->photo_path !== null,
                'merged_into' => $patient->mergedInto ? [
                    'id' => $patient->mergedInto->id,
                    'mrn' => $patient->mergedInto->mrn,
                    'name' => $patient->mergedInto->fullName(),
                ] : null,
                'merged_from' => $patient->mergedFrom->map(fn (Patient $m) => [
                    'id' => $m->id, 'mrn' => $m->mrn, 'name' => $m->fullName(),
                ])->values(),
            ],
            'locationPath' => $patient->location
                ? [
                    ...$patient->location->ancestors(),
                    ['id' => $patient->location->id, 'name' => $patient->location->name, 'level' => $patient->location->level],
                ]
                : [],
            'history' => $history,
        ]);
    }

    /** B1.3 — edit demographics: same form and rules as registration. */
    public function edit($id): Response
    {
        $patient = $this->findPatient($id);
        $branchId = request()->user()->branch_id;

        $options = function (string $model) use ($branchId) {
            return $model::query()->where('active', true)->forBranch($branchId)
                ->orderBy('name')->get(['id', 'name']);
        };

        return Inertia::render('Patients/New', [
            'patient' => [
                ...$patient->only([
                    'id', 'mrn', 'is_unidentified', 'title_id', 'first_name', 'middle_name',
                    'last_name', 'gender_id', 'dob', 'dob_estimated', 'estimated_age_years',
                    'estimated_age_months', 'phone', 'alt_phone', 'email', 'id_type_id',
                    'id_number', 'nationality_id', 'ethnic_group_id', 'religion_id',
                    'marital_status_id', 'occupation_id', 'education_level_id', 'language_id',
                    'location_id', 'landmark', 'blood_group_id', 'patient_category_id',
                    'referral_source_id', 'nok_name', 'nok_relationship_id', 'nok_phone',
                ]),
                'dob' => $patient->dob?->toDateString(),
                'location_chain' => $patient->location ? [
                    ...array_map(fn ($a) => $a['id'], $patient->location->ancestors()),
                    $patient->location_id,
                ] : [],
                'has_photo' => $patient->photo_path !== null,
            ],
            'requiredFields' => PatientRegistrationService::requiredFields(),
            'options' => [
                'titles' => $options(\App\Models\Title::class),
                'genders' => $options(\App\Models\Gender::class),
                'idTypes' => $options(\App\Models\IdType::class),
                'nationalities' => $options(\App\Models\Nationality::class),
                'ethnicGroups' => $options(\App\Models\EthnicGroup::class),
                'religions' => $options(\App\Models\Religion::class),
                'maritalStatuses' => $options(\App\Models\MaritalStatus::class),
                'occupations' => $options(\App\Models\Occupation::class),
                'educationLevels' => $options(\App\Models\EducationLevel::class),
                'languages' => $options(\App\Models\Language::class),
                'bloodGroups' => $options(\App\Models\BloodGroup::class),
                'patientCategories' => $options(\App\Models\PatientCategory::class),
                'referralSources' => $options(\App\Models\ReferralSource::class),
                'relationshipTypes' => $options(\App\Models\RelationshipType::class),
            ],
            'locations' => \App\Models\Location::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'parent_id', 'level']),
        ]);
    }

    public function update(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $service = new PatientRegistrationService;

        $data = $request->validate($service->rules($request->user()->company_id));

        $service->update($patient, $data, $request->file('photo'));

        return redirect()->route('patients.show', $patient)
            ->with('success', "Patient {$patient->fullName()} updated.");
    }

    /** Deactivate/reactivate — D-7 soft state; active ↔ dormant only.
     *  Merged records are dead records and can't be toggled. */
    public function status($id): RedirectResponse
    {
        $patient = $this->findPatient($id);

        if ($patient->merged_into_id) {
            AuditLogger::record('denied', $patient, module: 'patients', pageKey: 'B1.3',
                reason: 'Status change refused: record is merged');

            return back()->withErrors(['status' => 'Merged records cannot change status.']);
        }

        $next = $patient->status === 'active' ? 'dormant' : 'active';
        $old = $patient->status;
        $patient->forceFill(['status' => $next])->save();

        AuditLogger::record('update', $patient,
            old: ['status' => $old], new: ['status' => $next],
            module: 'patients', pageKey: 'B1.3',
            reason: $next === 'active' ? 'Reactivated' : 'Deactivated');

        return back()->with('success', "{$patient->fullName()} ".($next === 'active' ? 'reactivated.' : 'deactivated.'));
    }

    /** Soft delete — refused while the record is a merge target or is
     *  referenced by other records (D-7). */
    public function destroy($id): RedirectResponse
    {
        $patient = $this->findPatient($id);

        if ($patient->isInUse()) {
            AuditLogger::record('denied', $patient, module: 'patients', pageKey: 'B1.3',
                reason: 'Delete refused: record is in use');

            return back()->withErrors(['delete' => "“{$patient->fullName()}” is referenced by other records and can only be deactivated."]);
        }

        $patient->delete();

        AuditLogger::record('delete', $patient, old: ['mrn' => $patient->mrn, 'name' => $patient->fullName()],
            module: 'patients', pageKey: 'B1.3');

        return redirect()->route('patients.index')
            ->with('success', "Patient {$patient->mrn} deleted.");
    }

    public function restore($patient): RedirectResponse
    {
        $model = Patient::withTrashed()->findOrFail($patient);
        $model->restore();

        AuditLogger::record('update', $model, new: ['deleted_at' => null],
            module: 'patients', pageKey: 'B1.3', reason: 'Restored');

        return back()->with('success', "Patient {$model->mrn} restored.");
    }

    /** Compact old→new pairs for the profile change-history section. */
    protected function diffSummary(?array $old, ?array $new): array
    {
        $out = [];
        foreach (array_keys(($new ?? []) + ($old ?? [])) as $key) {
            $o = $old[$key] ?? null;
            $n = $new[$key] ?? null;
            if ($o !== $n) {
                $out[] = ['field' => $key, 'old' => $o, 'new' => $n];
            }
        }

        return array_slice($out, 0, 12);
    }
}
