<?php

namespace App\Http\Controllers;

use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Services\AppointmentService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B2.1 — appointment booking: scoped patient search (S-13) then a
 *  slot picked from the doctor's computed grid. The service re-derives
 *  availability inside the write transaction, so a stale picker can
 *  never double-book (V-8). */
class AppointmentBookingController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('Appointments/Book', [
            'doctorOptions' => $this->doctorOptions($request),
            'sourceOptions' => ['reception', 'phone'],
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
                    'id' => $p->id,
                    'mrn' => $p->mrn,
                    'first_name' => $p->first_name,
                    'last_name' => $p->last_name,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        AuditLogger::record('view', null, module: 'appointments', pageKey: 'B2.1',
            reason: 'Booking patient search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows]);
    }

    public function store(Request $request, AppointmentService $service): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $branchId = $request->user()->branch_id;

        $data = $request->validate([
            // Scope-checked exists rules: same company for the doctor,
            // this facility + not merged for the patient (S-2, S-7).
            'patient_id' => ['required', 'integer',
                Rule::exists('patients', 'id')
                    ->where('company_id', $companyId)
                    ->where('branch_id', $branchId)
                    ->whereNull('merged_into_id')
                    ->whereNull('deleted_at')],
            'doctor_profile_id' => ['required', 'integer',
                Rule::exists('doctor_profiles', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at')],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'source' => ['required', Rule::in(['reception', 'phone'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $appointment = $service->book(
                Patient::findOrFail($data['patient_id']),
                DoctorProfile::findOrFail($data['doctor_profile_id']),
                Carbon::parse($data['date']),
                $data['start_time'],
                $request->user(),
                ['source' => $data['source'], 'reason' => $data['reason'] ?? null],
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()->route('appointments', [
            'from' => $appointment->appointment_date->toDateString(),
            'to' => $appointment->appointment_date->toDateString(),
        ])
            ->with('success', "{$appointment->appointment_number} booked — {$appointment->appointment_date->format(config('clinic.date_format'))} {$data['start_time']}.");
    }

    /** Doctor picklist — active profiles granted to this facility,
     *  labelled with their specialty for the front desk. */
    protected function doctorOptions(Request $request): array
    {
        return DoctorProfile::query()->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->with('specialty:id,name')
            ->orderBy('name')
            ->get()
            ->map(fn (DoctorProfile $d) => [
                'id' => $d->id,
                'name' => $d->name.($d->specialty ? " — {$d->specialty->name}" : ''),
            ])
            ->all();
    }
}
