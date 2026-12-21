<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Services\AppointmentService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B2.3 — appointment list + lifecycle actions (check-in, consult,
 *  complete, reschedule, cancel, no-show). All rows are facility
 *  scoped by the model's BelongsToBranch scope (S-1); status moves
 *  go through the service's enforced transition map (D-9). */
class AppointmentController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'appointments', pageKey: 'B2.3',
            reason: 'Appointment list viewed');

        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        $status = $request->string('status')->toString();
        $doctorId = $request->integer('doctor_profile_id') ?: null;

        $rows = Appointment::query()
            ->whereDate('appointment_date', '>=', $from)
            ->whereDate('appointment_date', '<=', $to)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($doctorId, fn ($q) => $q->where('doctor_profile_id', $doctorId))
            ->with([
                'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id,phone',
                'patient.gender:id,name',
                'doctorProfile:id,name',
                'clinic:id,name', 'room:id,name',
                'cancelledBy:id,name',
            ])
            ->orderBy('start_time')
            ->get()
            ->map(fn (Appointment $a) => $this->row($a));

        return Inertia::render('Appointments/Index', [
            'rows' => $rows,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
                'doctor_profile_id' => $doctorId,
            ],
            'doctorOptions' => $this->doctorOptions($request),
            'statusOptions' => Appointment::STATUSES,
        ]);
    }

    /** Shared slot feed for the booking + reschedule pickers — every
     *  grid slot flagged available/busy (booked slots render disabled). */
    public function slots(Request $request, AppointmentService $service): JsonResponse
    {
        $data = $request->validate([
            'doctor_profile_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'exclude' => ['nullable', 'integer'],
        ]);

        $doctor = DoctorProfile::findOrFail($data['doctor_profile_id']);
        $date = Carbon::parse($data['date']);

        return response()->json([
            'holiday' => $service->isHoliday($date, $request->user()->branch_id),
            'slots' => $service->slotsFor($doctor, $date, $request->user()->branch_id,
                $data['exclude'] ?? null)->values(),
        ]);
    }

    /** Scoped fetch — explicit, so the branch scope resolved by
     *  ResolveTenantContext applies (S-5: out-of-scope → 404). */
    protected function findAppointment(mixed $id): Appointment
    {
        return Appointment::query()->findOrFail($id);
    }

    /** Check-in now funnels through the visit layer — arriving means
     *  "booking checked_in + open visit + triage token" (B3.1). */
    public function checkIn(Request $request, int $appointment, \App\Services\VisitService $service): RedirectResponse
    {
        $a = $this->findAppointment($appointment);
        if ($a->appointment_date->isFuture()) {
            return back()->withErrors(['status' => "Can't check in before the appointment day."]);
        }

        try {
            $visit = $service->checkInFromAppointment($a, $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $token = $visit->currentToken('reception')?->label() ?? 'awaiting consult payment';

        return back()->with('success',
            "{$a->appointment_number} checked in — {$visit->visit_number} · queue {$token}.");
    }

    public function startConsult(Request $request, int $appointment, AppointmentService $service): RedirectResponse
    {
        return $this->apply($service, $this->findAppointment($appointment), 'in_consultation', $request->user());
    }

    public function complete(Request $request, int $appointment, AppointmentService $service): RedirectResponse
    {
        return $this->apply($service, $this->findAppointment($appointment), 'completed', $request->user());
    }

    public function noShow(Request $request, int $appointment, AppointmentService $service): RedirectResponse
    {
        $a = $this->findAppointment($appointment);
        $startsAt = Carbon::parse($a->appointment_date->toDateString().' '.$a->start_time);
        if ($startsAt->isFuture()) {
            return back()->withErrors(['status' => "Can't mark a no-show before the appointment has started."]);
        }

        return $this->apply($service, $a, 'no_show', $request->user());
    }

    public function cancel(Request $request, int $appointment, AppointmentService $service): RedirectResponse
    {
        $a = $this->findAppointment($appointment);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->apply($service, $a, 'cancelled', $request->user(), $data['reason']);
    }

    public function reschedule(Request $request, int $appointment, AppointmentService $service): RedirectResponse
    {
        $a = $this->findAppointment($appointment);
        $data = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        try {
            $service->reschedule($a, Carbon::parse($data['date']), $data['start_time'], $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$a->appointment_number} rescheduled.");
    }

    /** Run a transition and translate a refusal into form errors. */
    protected function apply(AppointmentService $service, Appointment $appointment, string $to, $actor, ?string $reason = null): RedirectResponse
    {
        try {
            $service->transition($appointment, $to, $actor, $reason);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$appointment->appointment_number} → ".str_replace('_', ' ', $to).'.');
    }

    /** Doctor filter options — active profiles granted to this facility. */
    protected function doctorOptions(Request $request): array
    {
        return DoctorProfile::query()->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->orderBy('name')->get(['id', 'name', 'specialty_id'])
            ->map(fn (DoctorProfile $d) => ['id' => $d->id, 'name' => $d->name])
            ->all();
    }

    protected function row(Appointment $a): array
    {
        return [
            'id' => $a->id,
            'appointment_number' => $a->appointment_number,
            'patient' => $a->patient ? [
                'id' => $a->patient->id,
                'mrn' => $a->patient->mrn,
                'name' => $a->patient->fullName(),
                'sex' => $a->patient->gender?->name,
                'phone' => $a->patient->phone,
            ] : null,
            'doctor' => $a->doctorProfile?->name,
            'doctor_profile_id' => $a->doctor_profile_id,
            'clinic' => $a->clinic?->name,
            'room' => $a->room?->name,
            'date' => $a->appointment_date->toDateString(),
            'start' => substr((string) $a->start_time, 0, 5),
            'end' => substr((string) $a->end_time, 0, 5),
            'status' => $a->status,
            'source' => $a->source,
            'fee' => $a->consultation_fee,
            'reason' => $a->reason,
            'reschedule_count' => $a->reschedule_count,
            'cancellation_reason' => $a->cancellation_reason,
        ];
    }
}
