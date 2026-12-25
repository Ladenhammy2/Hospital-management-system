<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\ConsultationFeeSchedule;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\Holiday;
use App\Models\NotificationTemplate;
use App\Models\Patient;
use App\Models\NumberSequence;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B2.x — booking business rules (K-4: one place for UI, API, jobs).
 *
 *  Slot engine: doctor's active schedules for the weekday, filtered
 *  by validity window, facility grant (forBranch) and skip_holidays,
 *  sliced by slot_length_minutes, minus anything already booked for
 *  the doctor OR occupying the schedule's room.
 *
 *  Booking safety: the chosen slot is re-derived inside the write
 *  transaction and the `slot_key` unique index is the final guard —
 *  two concurrent bookings of the same slot serialise on it (V-8).
 *  Status changes go only through the enforced TRANSITIONS map (D-9).
 */
class AppointmentService
{
    /**
     * Slots for one doctor on one date — every slot in every covering
     * schedule, flagged available/busy.
     *
     * @return Collection<int, array{start:string,end:string,schedule_id:int,clinic_id:int,room_id:?int,available:bool}>
     */
    public function slotsFor(DoctorProfile $doctor, Carbon $date, ?int $branchId, ?int $excludeAppointmentId = null): Collection
    {
        $schedules = DoctorSchedule::query()
            ->where('doctor_profile_id', $doctor->id)
            ->where('active', true)
            ->where('day_of_week', $date->dayOfWeek)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->forBranch($branchId)
            ->with('shift')
            ->get();

        if ($this->isHoliday($date, $branchId)) {
            $schedules = $schedules->reject(fn (DoctorSchedule $s) => $s->skip_holidays);
        }

        $booked = Appointment::withoutGlobalScopes()
            ->where('doctor_profile_id', $doctor->id)
            ->whereDate('appointment_date', $date)
            ->where('status', '!=', 'cancelled')
            ->when($excludeAppointmentId, fn ($q) => $q->where('id', '!=', $excludeAppointmentId))
            ->get();

        // Any room used by a covering schedule can host only one
        // appointment at a time — collect all bookings in those rooms.
        $roomBooked = collect();
        $roomIds = $schedules->pluck('room_id')->filter()->unique()->values();
        if ($roomIds->isNotEmpty()) {
            $roomBooked = Appointment::withoutGlobalScopes()
                ->whereDate('appointment_date', $date)
                ->whereIn('room_id', $roomIds)
                ->where('status', '!=', 'cancelled')
                ->when($excludeAppointmentId, fn ($q) => $q->where('id', '!=', $excludeAppointmentId))
                ->get();
        }

        $nowMin = $date->isToday() ? (int) now()->format('H') * 60 + (int) now()->format('i') : null;

        return $schedules->flatMap(function (DoctorSchedule $s) use ($booked, $roomBooked, $nowMin) {
            $start = $s->startMinutes();
            $end = $s->endMinutes();
            $len = $s->slot_length_minutes;
            if ($start === null || $end === null || ! $len) {
                return [];
            }

            $slots = [];
            for ($t = $start; $t + $len <= $end; $t += $len) {
                // Past slots are not bookable for same-day booking.
                $available = $nowMin === null || $t >= $nowMin;

                if ($available) {
                    $available = ! $booked->contains(fn (Appointment $b) => $t < $b->endMinutes() && $t + $len > $b->startMinutes());
                }
                if ($available && $s->room_id) {
                    $available = ! $roomBooked->contains(fn (Appointment $b) => $b->room_id === $s->room_id
                        && $t < $b->endMinutes() && $t + $len > $b->startMinutes());
                }

                $slots[] = [
                    'start' => self::minutesToTime($t),
                    'end' => self::minutesToTime($t + $len),
                    'schedule_id' => $s->id,
                    'clinic_id' => $s->clinic_id,
                    'room_id' => $s->room_id,
                    'available' => $available,
                ];
            }

            return $slots;
        })->sortBy('start')->values();
    }

    /** Is the date a company holiday for this facility (A3.8)? */
    public function isHoliday(Carbon $date, ?int $branchId): bool
    {
        return Holiday::query()->where('active', true)
            ->forBranch($branchId)
            ->get(['date', 'recurs_yearly'])
            ->contains(fn (Holiday $h) => $h->recurs_yearly
                ? $h->date->format('m-d') === $date->format('m-d')
                : $h->date->isSameDay($date));
    }

    /**
     * Book a slot — validates against the freshly-computed grid inside
     * the transaction, allocates the APT number atomically (D-10) and
     * snapshots the consultation fee (D-8).
     *
     * @param  array{source?:string, reason?:?string, status?:string}  $opts
     */
    public function book(Patient $patient, DoctorProfile $doctor, Carbon $date, string $startTime, User $actor, array $opts = []): Appointment
    {
        return DB::transaction(function () use ($patient, $doctor, $date, $startTime, $actor, $opts) {
            $slot = $this->slotsFor($doctor, $date, $actor->branch_id)
                ->firstWhere('start', $startTime);

            if (! $slot) {
                throw ValidationException::withMessages([
                    'start_time' => 'No session covers this time for the selected doctor.',
                ]);
            }
            if (! $slot['available']) {
                throw ValidationException::withMessages([
                    'start_time' => 'This slot has just been taken — pick another.',
                ]);
            }

            $status = $opts['status'] ?? 'scheduled';
            $number = NumberSequence::next($doctor->company_id, 'APT');

            try {
                $appointment = Appointment::create([
                    'appointment_number' => $number,
                    'patient_id' => $patient->id,
                    'doctor_profile_id' => $doctor->id,
                    'doctor_schedule_id' => $slot['schedule_id'],
                    'clinic_id' => $slot['clinic_id'],
                    'room_id' => $slot['room_id'],
                    'appointment_date' => $date->toDateString(),
                    'start_time' => $startTime,
                    'end_time' => $slot['end'],
                    'slot_key' => $this->slotKey($doctor->id, $date, $startTime),
                    'status' => $status,
                    'source' => $opts['source'] ?? 'reception',
                    'visit_type' => 'OPD',
                    // A9.5 — the most specific schedule row wins; the
                    // doctor's flat fee is the fallback (F-2 snapshot).
                    'consultation_fee' => ConsultationFeeSchedule::resolve(
                        $doctor, $slot['clinic_id'], 'appointment', $patient->patient_category_id
                    ) ?? $doctor->consultation_fee,
                    'reason' => $opts['reason'] ?? null,
                    'booked_by' => $actor->id,
                    'checked_in_at' => $status === 'checked_in' ? now() : null,
                ]);
            } catch (QueryException $e) {
                // The unique slot_key caught a concurrent booking.
                if (str_contains($e->getMessage(), 'slot_key')) {
                    throw ValidationException::withMessages([
                        'start_time' => 'This slot has just been taken — pick another.',
                    ]);
                }
                throw $e;
            }

            AuditLogger::record('create', $appointment, new: $this->audited($appointment),
                module: 'appointments', pageKey: 'B2.1');

            return $appointment;
        });
    }

    /** B2.4 — immediate walk-in: joins today's session in progress,
     *  or an unscheduled walk-in when the doctor has no covering block.
     *  Clinic resolves covering block → doctor default → the doctor's
     *  nearest schedule in this branch (appointments.clinic_id is NOT
     *  NULL). Checked in on entry. */
    public function walkIn(Patient $patient, DoctorProfile $doctor, User $actor, ?string $reason = null): Appointment
    {
        $now = now();
        $nowMin = (int) $now->format('H') * 60 + (int) $now->format('i');

        $covering = DoctorSchedule::query()
            ->where('doctor_profile_id', $doctor->id)
            ->where('active', true)
            ->where('day_of_week', $now->dayOfWeek)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $now))
            ->forBranch($actor->branch_id)
            ->with('shift')
            ->get()
            ->reject(fn (DoctorSchedule $s) => $s->skip_holidays && $this->isHoliday($now, $actor->branch_id))
            ->first(fn (DoctorSchedule $s) => ($m = $s->startMinutes()) !== null
                && ($e = $s->endMinutes()) !== null && $nowMin >= $m && $nowMin < $e);

        return DB::transaction(function () use ($patient, $doctor, $actor, $reason, $now, $covering) {
            $clinicId = $covering?->clinic_id ?? $doctor->clinic_id ?? DoctorSchedule::query()
                ->where('doctor_profile_id', $doctor->id)
                ->where('active', true)
                ->forBranch($actor->branch_id)
                ->whereNotNull('clinic_id')
                ->orderByRaw('ABS(CAST(day_of_week AS SIGNED) - ?)', [$now->dayOfWeek])
                ->orderByDesc('id')
                ->value('clinic_id');

            if ($clinicId === null) {
                throw ValidationException::withMessages([
                    'doctor_profile_id' => "{$doctor->name} has no schedule covering now and no default clinic — set a default clinic on the doctor profile (A3.4) or add today's schedule (A3.5).",
                ]);
            }

            $appointment = Appointment::create([
                'appointment_number' => NumberSequence::next($doctor->company_id, 'APT'),
                'patient_id' => $patient->id,
                'doctor_profile_id' => $doctor->id,
                'doctor_schedule_id' => $covering?->id,
                'clinic_id' => $clinicId,
                'room_id' => $covering?->room_id ?? $doctor->room_id,
                'appointment_date' => $now->toDateString(),
                'start_time' => $now->format('H:i'),
                'end_time' => $now->copy()->addMinutes($covering?->slot_length_minutes ?: 15)->format('H:i'),
                'slot_key' => null, // queue entry — doesn't claim a grid slot
                'status' => 'checked_in',
                'source' => 'walk_in',
                'visit_type' => 'OPD',
                'consultation_fee' => ConsultationFeeSchedule::resolve(
                    $doctor, $clinicId, 'walk_in', $patient->patient_category_id
                ) ?? $doctor->consultation_fee,
                'reason' => $reason,
                'booked_by' => $actor->id,
                'checked_in_at' => $now,
            ]);

            AuditLogger::record('create', $appointment, new: $this->audited($appointment),
                module: 'appointments', pageKey: 'B2.4', reason: 'Walk-in registration');

            return $appointment;
        });
    }

    /** Move the appointment to a new slot (scheduled/no_show only). */
    public function reschedule(Appointment $appointment, Carbon $date, string $startTime, User $actor): Appointment
    {
        if (! in_array($appointment->status, Appointment::RESCHEDULABLE, true)) {
            throw ValidationException::withMessages([
                'appointment' => "A {$appointment->status} appointment cannot be rescheduled.",
            ]);
        }

        return DB::transaction(function () use ($appointment, $date, $startTime, $actor) {
            $slot = $this->slotsFor($appointment->doctorProfile, $date, $actor->branch_id, $appointment->id)
                ->firstWhere('start', $startTime);

            if (! $slot || ! $slot['available']) {
                throw ValidationException::withMessages([
                    'start_time' => 'This slot is not available — pick another.',
                ]);
            }

            $old = [
                'appointment_date' => $appointment->appointment_date->toDateString(),
                'start_time' => $appointment->start_time,
                'end_time' => $appointment->end_time,
                'status' => $appointment->status,
            ];

            $appointment->fill([
                'doctor_schedule_id' => $slot['schedule_id'],
                'clinic_id' => $slot['clinic_id'],
                'room_id' => $slot['room_id'],
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime,
                'end_time' => $slot['end'],
                'slot_key' => $this->slotKey($appointment->doctor_profile_id, $date, $startTime),
                'status' => 'scheduled',
                'no_show_at' => null,
                'reschedule_count' => $appointment->reschedule_count + 1,
            ]);

            try {
                $appointment->save();
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'slot_key')) {
                    throw ValidationException::withMessages([
                        'start_time' => 'This slot has just been taken — pick another.',
                    ]);
                }
                throw $e;
            }

            AuditLogger::record('update', $appointment, old: $old,
                new: ['appointment_date' => $appointment->appointment_date->toDateString(),
                    'start_time' => $appointment->start_time, 'end_time' => $appointment->end_time,
                    'status' => 'scheduled', 'reschedule_count' => $appointment->reschedule_count],
                module: 'appointments', pageKey: 'B2.3', reason: 'Rescheduled');

            return $appointment;
        });
    }

    /** D-9 — the only way a status changes. */
    public function transition(Appointment $appointment, string $to, User $actor, ?string $reason = null): Appointment
    {
        if (! $appointment->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move from {$appointment->status} to {$to}.",
            ]);
        }

        return DB::transaction(function () use ($appointment, $to, $actor, $reason) {
            $old = ['status' => $appointment->status];
            $now = now();

            $appointment->status = $to;
            match ($to) {
                'checked_in' => $appointment->checked_in_at = $now,
                'completed' => $appointment->completed_at = $now,
                'cancelled' => tap($appointment, function ($a) use ($now, $actor, $reason) {
                    $a->cancelled_at = $now;
                    $a->cancelled_by = $actor->id;
                    $a->cancellation_reason = $reason;
                    $a->slot_key = null; // release the slot for rebooking
                }),
                'no_show' => $appointment->no_show_at = $now,
                default => null,
            };
            $appointment->save();

            // A booking-side move walks its visit along the same path
            // (B3.1) — the visit's D-9 guards break the mirror loop
            // when the move came FROM a visit transition.
            if (in_array($to, ['in_consultation', 'completed', 'cancelled'], true)) {
                app(VisitService::class)->syncFromAppointment($appointment, $to, $actor, $reason);
            }

            AuditLogger::record('update', $appointment, old: $old,
                new: ['status' => $to], module: 'appointments',
                pageKey: $to === 'no_show' ? 'B2.6' : 'B2.3',
                reason: $reason ?? ucfirst(str_replace('_', ' ', $to)));

            return $appointment;
        });
    }

    /** B2.5 — queue SMS reminders for a day's scheduled appointments.
     *  Idempotent via the (appointment, channel, scheduled_for) unique
     *  index; rows stay `pending` until an SMS provider is wired. */
    public function queueRemindersFor(Carbon $date, ?int $branchId): int
    {
        $sendAt = $date->copy()->setTime(8, 0); // morning of the appointment day
        $template = NotificationTemplate::resolve('appointment.reminder'); // A1.8 — null outside tenant context → built-in wording
        $queued = 0;

        Appointment::query()->whereDate('appointment_date', $date)
            ->where('status', 'scheduled')
            ->with(['patient:id,phone,first_name,middle_name,last_name', 'doctorProfile:id,name', 'clinic:id,name'])
            ->chunkById(100, function ($appts) use ($sendAt, $template, &$queued) {
                foreach ($appts as $a) {
                    $reminder = AppointmentReminder::firstOrNew([
                        'appointment_id' => $a->id,
                        'channel' => 'sms',
                        'scheduled_for' => $sendAt,
                    ]);
                    if (! $reminder->exists) {
                        $reminder->phone = $a->patient?->phone;
                        $reminder->body = $this->reminderBody($a, $template);
                        // Tenant keys come from the appointment, not ambient
                        // context — safe for CLI/jobs with no TenantContext.
                        $reminder->company_id = $a->company_id;
                        $reminder->branch_id = $a->branch_id;
                        $reminder->save();
                        $queued++;
                    }
                }
            });

        return $queued;
    }

    /** A1.8 — the queued reminder body: the configured
     *  `appointment.reminder` template, else the built-in wording. */
    protected function reminderBody(Appointment $a, ?NotificationTemplate $template): string
    {
        $fields = [
            'patient_name' => $a->patient?->fullName() ?? 'Patient',
            'appointment_number' => $a->appointment_number,
            'date' => $a->appointment_date?->format(config('clinic.date_format', 'd/m/Y')),
            'start_time' => substr((string) $a->start_time, 0, 5),
            'doctor_name' => $a->doctorProfile?->name ?? 'the doctor',
            'facility_name' => $a->clinic?->name ?? '',
        ];

        return $template?->render($fields)
            ?: "Dear {$fields['patient_name']}, reminder: appointment {$fields['appointment_number']} on {$fields['date']} at {$fields['start_time']} with {$fields['doctor_name']} at {$fields['facility_name']}.";
    }

    protected function slotKey(int $doctorId, Carbon $date, string $startTime): string
    {
        return "{$doctorId}|{$date->toDateString()}|{$startTime}";
    }

    /** minutes → 'H:i' (mod 1440 keeps overnight ends storable). */
    public static function minutesToTime(int $minutes): string
    {
        $minutes %= 1440;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    protected function audited(Appointment $a): array
    {
        return $a->only([
            'appointment_number', 'patient_id', 'doctor_profile_id',
            'doctor_schedule_id', 'clinic_id', 'room_id', 'appointment_date',
            'start_time', 'end_time', 'status', 'source', 'visit_type',
            'consultation_fee', 'reason',
        ]);
    }
}
