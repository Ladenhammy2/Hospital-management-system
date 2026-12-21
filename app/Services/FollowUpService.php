<?php

namespace App\Services;

use App\Models\DoctorProfile;
use App\Models\Encounter;
use App\Models\FollowUp;
use App\Models\NumberSequence;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.12 — the review recommendation lifecycle: `recommend` writes
 *  the plan on the encounter (D-2); `book` slots it through the B2.x
 *  engine (source `consult`) so the same slot_key uniqueness +
 *  schedule rules apply; `cancel` reverses — cancelling a booked
 *  plan also cancels its appointment inside one transaction (U-2). */
class FollowUpService
{
    public function recommend(Encounter $encounter, User $actor, array $data,
        string $pageKey = 'B5.12', string $module = 'consultations'): FollowUp
    {
        // K-4 — the service owns the freeze; no caller path may write
        // a plan against a closed encounter (D-7/D-9).
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'follow_up' => "The encounter is closed — follow-up plans can't be added.",
            ]);
        }

        return DB::transaction(function () use ($encounter, $actor, $data, $pageKey, $module) {
            $followUp = FollowUp::create([
                'fol_number' => NumberSequence::next($actor->company_id, 'FUP'),
                'status' => 'planned',
                'review_date' => $data['review_date'],
                'interval_days' => $data['interval_days'] ?? null,
                'reason' => $data['reason'],
                'instructions' => $data['instructions'] ?? null,
                'doctor_profile_id' => $data['doctor_profile_id'] ?? null,
                'patient_id' => $encounter->visit->patient_id,
                'visit_id' => $encounter->visit_id,
                'encounter_id' => $encounter->id,
            ]);

            AuditLogger::record('create', $followUp,
                new: $followUp->only(['fol_number', 'review_date', 'reason', 'doctor_profile_id', 'status']),
                module: $module, pageKey: $pageKey,
                reason: "Follow-up {$followUp->fol_number} recommended for {$followUp->review_date->format('j M Y')}");

            return $followUp;
        });
    }

    /** Slot the recommendation into a real appointment — the B2.x
     *  engine owns schedule/room/slot uniqueness; this layer only
     *  links the resulting booking (source `consult`). */
    public function book(FollowUp $followUp, DoctorProfile $doctor, Carbon $date, string $startTime,
        User $actor, AppointmentService $appointments): FollowUp
    {
        if (! $followUp->canTransitionTo('booked')) {
            throw ValidationException::withMessages([
                'follow_up' => "A {$followUp->status} follow-up can't be booked.",
            ]);
        }

        // A dangling or foreign-tenant patient FK scopes to null — fail
        // clean rather than TypeError inside the B2.x engine.
        if (! $followUp->patient) {
            throw ValidationException::withMessages([
                'follow_up' => "The patient record can't be resolved — the follow-up can't be booked.",
            ]);
        }

        return DB::transaction(function () use ($followUp, $doctor, $date, $startTime, $actor, $appointments) {
            $appointment = $appointments->book(
                $followUp->patient, $doctor, $date, $startTime, $actor,
                ['source' => 'consult', 'reason' => $followUp->reason]
            );

            $followUp->forceFill([
                'status' => 'booked',
                'appointment_id' => $appointment->id,
                'doctor_profile_id' => $doctor->id,
                'review_date' => $date->toDateString(),
            ])->save();

            AuditLogger::record('update', $followUp,
                old: ['status' => 'planned'],
                new: ['status' => 'booked', 'appointment_id' => $appointment->id],
                module: 'consultations', pageKey: 'B5.12',
                reason: "Follow-up {$followUp->fol_number} booked → {$appointment->appointment_number}");

            return $followUp->fresh();
        });
    }

    public function cancel(FollowUp $followUp, User $actor, string $reason,
        AppointmentService $appointments): FollowUp
    {
        if (! $followUp->canTransitionTo('cancelled')) {
            throw ValidationException::withMessages([
                'follow_up' => "A {$followUp->status} follow-up can't be cancelled.",
            ]);
        }

        return DB::transaction(function () use ($followUp, $actor, $reason, $appointments) {
            $old = $followUp->status;

            // Cancelling a booked plan releases the patient's slot too —
            // the appointment's own D-9 + visit mirror still run.
            if ($followUp->appointment?->status === 'scheduled') {
                $appointments->transition($followUp->appointment, 'cancelled', $actor,
                    "Follow-up cancelled — {$reason}");
            }

            $followUp->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();

            AuditLogger::record('update', $followUp,
                old: ['status' => $old],
                new: ['status' => 'cancelled', 'reason' => $reason],
                module: 'consultations', pageKey: 'B5.12',
                reason: "Follow-up {$followUp->fol_number} cancelled");

            return $followUp->fresh();
        });
    }
}
