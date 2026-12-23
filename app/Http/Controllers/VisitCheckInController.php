<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B3.1 — the check-in desk: today's expected bookings, the walk-in
 *  form, and today's arrivals with their triage tokens. All rows are
 *  facility scoped by the models' BelongsToBranch scope (S-1); record
 *  fetches are explicit post-middleware (S-5); visit creation goes
 *  through the single checkInFromAppointment/checkInWalkIn funnel;
 *  cancellation is a status (D-7), never a delete. */
class VisitCheckInController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.1',
            reason: 'Check-in desk viewed');

        $branchId = $request->user()->branch_id;

        // The desk defaults to today; a picked range widens both
        // lists (bookings by appointment_date, arrivals by arrived_at).
        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        // Still expected: bookings in the window not yet linked to a
        // visit — scheduled ones check in; already-checked-in leftovers
        // (e.g. pre-visit-era walk-ins) get queued with the same action.
        $expected = Appointment::query()
            ->whereDate('appointment_date', '>=', $from)
            ->whereDate('appointment_date', '<=', $to)
            ->whereIn('status', ['scheduled', 'checked_in'])
            ->whereDoesntHave('visit')
            ->with([
                'patient:id,mrn,first_name,middle_name,last_name,gender_id',
                'patient.gender:id,name',
                'doctorProfile:id,name',
                'clinic:id,name', 'room:id,name',
            ])
            ->orderBy('start_time')
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => $a->id,
                'appointment_number' => $a->appointment_number,
                'start' => substr((string) $a->start_time, 0, 5),
                'end' => substr((string) $a->end_time, 0, 5),
                'patient' => $a->patient ? [
                    'name' => $a->patient->fullName(),
                    'mrn' => $a->patient->mrn,
                    'sex' => $a->patient->gender?->name,
                ] : null,
                'doctor' => $a->doctorProfile?->name,
                'clinic' => $a->clinic?->name,
                'room' => $a->room?->name,
                'status' => $a->status,
            ]);

        $arrivals = Visit::query()
            ->whereDate('arrived_at', '>=', $from)
            ->whereDate('arrived_at', '<=', $to)
            ->with([
                'patient:id,mrn,first_name,middle_name,last_name',
                'doctorProfile:id,name',
                'queueTokens',
            ])
            ->orderBy('arrived_at')
            ->get()
            ->map(fn (Visit $v) => [
                'id' => $v->id,
                'visit_number' => $v->visit_number,
                'token' => $v->currentToken('reception')?->label() ?? 'awaiting consult payment',
                'patient' => $v->patient ? [
                    'id' => $v->patient->id,
                    'name' => $v->patient->fullName(),
                    'mrn' => $v->patient->mrn,
                ] : null,
                'doctor' => $v->doctorProfile?->name,
                'visit_type' => $v->visit_type,
                'status' => $v->status,
                'arrived' => $v->arrived_at->format('H:i'),
                'notes' => $v->check_in_notes,
            ]);

        return Inertia::render('Visits/CheckIn', [
            'expected' => $expected,
            'arrivals' => $arrivals,
            'doctorOptions' => DoctorProfile::query()->where('active', true)
                ->forBranch($branchId)
                ->with('specialty:id,name', 'clinic:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (DoctorProfile $d) => [
                    'id' => $d->id,
                    'name' => $d->name.($d->specialty ? " — {$d->specialty->name}" : ''),
                ])->all(),
            'visitTypes' => ['walk_in', 'emergency'],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Check in a booked patient — scheduled or already-checked-in
     *  bookings both land in the queue via the same funnel. */
    public function fromAppointment(Request $request, int $appointment, VisitService $service): RedirectResponse
    {
        $apt = Appointment::query()->findOrFail($appointment); // scoped (S-5)

        try {
            $visit = $service->checkInFromAppointment($apt, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $token = $visit->currentToken('reception')?->label() ?? 'awaiting consult payment';

        return back()->with('success',
            "{$apt->appointment_number} checked in — {$visit->visit_number} · queue {$token}.");
    }

    /** Check in a walk-in / emergency patient with no booking. */
    public function walkIn(Request $request, VisitService $service): RedirectResponse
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
            'doctor_profile_id' => ['nullable', 'integer',
                Rule::exists('doctor_profiles', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at')],
            'visit_type' => ['required', Rule::in(['walk_in', 'emergency'])],
            'check_in_notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $visit = $service->checkInWalkIn(
                Patient::findOrFail($data['patient_id']),
                isset($data['doctor_profile_id']) ? DoctorProfile::findOrFail($data['doctor_profile_id']) : null,
                $data['visit_type'],
                $data['check_in_notes'] ?? null,
                $request->user(),
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $token = $visit->currentToken('reception')?->label() ?? 'awaiting consult payment';

        return back()->with('success',
            "{$visit->visit_number} checked in — queue {$token}.");
    }

    /** Cancel an arrival — status, never delete (D-7); the booking
     *  mirrors to cancelled through the transition map (D-9). */
    public function cancel(Request $request, int $visit, VisitService $service): RedirectResponse
    {
        $v = Visit::query()->findOrFail($visit); // scoped (S-5)

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $service->transition($v, 'cancelled', $request->user(), $data['reason']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$v->visit_number} cancelled.");
    }
}
