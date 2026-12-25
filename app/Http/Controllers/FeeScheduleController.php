<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\ConsultationFeeSchedule;
use App\Models\DoctorProfile;
use App\Models\PatientCategory;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A9.5 — consultation fee schedules: a doctor's fee for a
 *  (clinic, visit_type, patient_category) context; every dim NULL-able
 *  = wildcard, most-specific active row wins at booking. Rows are
 *  keyed, not free masters — the same four dims may only appear once
 *  per doctor. */
class FeeScheduleController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        AuditLogger::record('view', null, module: 'billing', pageKey: 'A9.5',
            reason: 'Fee schedules viewed');

        $rows = ConsultationFeeSchedule::withTrashed()
            ->with(['doctor:id,name', 'clinic:id,name', 'patientCategory:id,name'])
            ->orderBy('display_order')->orderBy('id')
            ->get()
            ->map(fn (ConsultationFeeSchedule $s) => [
                'id' => $s->id,
                'doctor' => $s->doctor?->name,
                'doctor_profile_id' => $s->doctor_profile_id,
                'clinic' => $s->clinic?->name ?? 'Any clinic',
                'clinic_id' => $s->clinic_id,
                'visit_type' => $s->visit_type ?? 'any',
                'patient_category' => $s->patientCategory?->name ?? 'Any category',
                'patient_category_id' => $s->patient_category_id,
                'fee' => (float) $s->fee,
                'active' => (bool) $s->active,
                'deleted' => $s->trashed(),
            ]);

        return Inertia::render('Billing/FeeSchedules', [
            'rows' => $rows,
            'doctorOptions' => DoctorProfile::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'clinicOptions' => Clinic::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'categoryOptions' => PatientCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'visitTypes' => Visit::TYPES,
        ]);
    }

    protected function rules(Request $request): array
    {
        $cid = $request->user()->company_id;
        $company = fn ($table) => Rule::exists($table, 'id')->where('company_id', $cid);

        return [
            'doctor_profile_id' => ['required', 'integer', $company('doctor_profiles')],
            'clinic_id' => ['nullable', 'integer', $company('clinics')],
            'visit_type' => ['nullable', Rule::in(Visit::TYPES)],
            'patient_category_id' => ['nullable', 'integer', $company('patient_categories')],
            'fee' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'active' => ['boolean'],
        ];
    }

    /** The four dims are the row's identity — duplicates would be
     *  ambiguous at resolution (which wildcard wins twice?). */
    protected function rejectDuplicate(array $data, ?int $ignoreId = null): void
    {
        $dupe = ConsultationFeeSchedule::query()
            ->where('doctor_profile_id', $data['doctor_profile_id'])
            ->where(fn ($q) => ($data['clinic_id'] ?? null) !== null
                ? $q->where('clinic_id', $data['clinic_id']) : $q->whereNull('clinic_id'))
            ->where(fn ($q) => ($data['visit_type'] ?? null) !== null
                ? $q->where('visit_type', $data['visit_type']) : $q->whereNull('visit_type'))
            ->where(fn ($q) => ($data['patient_category_id'] ?? null) !== null
                ? $q->where('patient_category_id', $data['patient_category_id']) : $q->whereNull('patient_category_id'))
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($dupe) {
            throw ValidationException::withMessages([
                'doctor_profile_id' => 'A schedule with these exact dimensions already exists for this doctor.',
            ]);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $this->rejectDuplicate($data);

        $schedule = ConsultationFeeSchedule::create($data + ['display_order' => $data['display_order'] ?? 0]);

        AuditLogger::record('create', $schedule,
            new: $this->audited($schedule), module: 'billing', pageKey: 'A9.5');

        return back()->with('success', 'Fee schedule added.');
    }

    public function update(Request $request, ConsultationFeeSchedule $feeSchedule): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $this->rejectDuplicate($data, $feeSchedule->id);

        $old = $this->audited($feeSchedule);
        $feeSchedule->update($data + ['display_order' => $data['display_order'] ?? 0]);

        AuditLogger::record('update', $feeSchedule, old: $old,
            new: $this->audited($feeSchedule), module: 'billing', pageKey: 'A9.5');

        return back()->with('success', 'Fee schedule updated.');
    }

    public function status(ConsultationFeeSchedule $feeSchedule): RedirectResponse
    {
        $feeSchedule->forceFill(['active' => ! $feeSchedule->active])->save();

        AuditLogger::record('update', $feeSchedule,
            old: ['active' => ! $feeSchedule->active], new: ['active' => $feeSchedule->active],
            module: 'billing', pageKey: 'A9.5',
            reason: $feeSchedule->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $feeSchedule->active ? 'Schedule activated.' : 'Schedule deactivated.');
    }

    /** Soft delete — history must keep explaining old bookings (D-7). */
    public function destroy(ConsultationFeeSchedule $feeSchedule): RedirectResponse
    {
        $feeSchedule->delete();

        AuditLogger::record('delete', $feeSchedule,
            old: $this->audited($feeSchedule), module: 'billing', pageKey: 'A9.5');

        return back()->with('success', 'Fee schedule removed.');
    }

    protected function audited(ConsultationFeeSchedule $s): array
    {
        return [
            'doctor' => $s->doctor?->name ?? DoctorProfile::find($s->doctor_profile_id)?->name,
            'clinic' => $s->clinic()->first()?->name,
            'visit_type' => $s->visit_type,
            'patient_category' => $s->patientCategory()->first()?->name,
            'fee' => (float) $s->fee,
            'active' => (bool) $s->active,
        ];
    }
}
