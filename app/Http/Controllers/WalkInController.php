<?php

namespace App\Http\Controllers;

use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Services\AppointmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B2.4 — walk-in registration: the arriving patient is checked in
 *  immediately into the doctor's session now in progress (or an
 *  unscheduled walk-in when no block covers the current time).
 *  Shares the booking patient-search feed (separately gated route). */
class WalkInController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('Appointments/WalkIn', [
            'doctorOptions' => DoctorProfile::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->with('specialty:id,name', 'clinic:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (DoctorProfile $d) => [
                    'id' => $d->id,
                    'name' => $d->name.($d->specialty ? " — {$d->specialty->name}" : '')
                        .($d->clinic ? " · {$d->clinic->name}" : ''),
                ])->all(),
        ]);
    }

    public function store(Request $request, AppointmentService $service): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $branchId = $request->user()->branch_id;

        $data = $request->validate([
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
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $appointment = $service->walkIn(
            Patient::findOrFail($data['patient_id']),
            DoctorProfile::findOrFail($data['doctor_profile_id']),
            $request->user(),
            $data['reason'] ?? null,
        );

        // Arrived ⇒ the same funnel: the checked-in booking opens a
        // visit + triage token (B3.1).
        $visit = app(\App\Services\VisitService::class)
            ->checkInFromAppointment($appointment, $request->user(), $data['reason'] ?? null);

        $token = $visit->currentToken('reception')?->label() ?? 'awaiting consult payment';

        return redirect()->route('appointments')
            ->with('success', "{$appointment->appointment_number} checked in — {$visit->visit_number} · queue {$token}.");
    }
}
