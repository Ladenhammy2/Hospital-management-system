<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\NumberSequence;
use App\Models\Patient;
use App\Models\ProcedureOrder;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.7 — a walk-in procedure request: the desk orders procedures
 *  for a patient who came straight to the room — no appointment, no
 *  consult.
 *
 *  Orders hang off encounters (B5.9's contract), so the request spins
 *  up a SHELL visit + encounter inside one transaction: the visit is
 *  created `in_consultation` (the only status that may complete), the
 *  requisition posts on the open encounter, then `transition →
 *  completed` closes the encounter and releases `open_key` — the
 *  patient is free to check in again the same day, and the desk's
 *  bookkeeping is honest: the procedure order's own status machine
 *  carries the work forward on the B4.6 room worklist.
 *
 *  No queue tokens issue (the patient never waits for triage or a
 *  doctor) and no registration/consult auto-charges fire — the
 *  procedure bill raised inside the order IS the walk-in's charge.
 *  Desk-originated orders are identified downstream by the
 *  doctor-less encounter on a `walk_in` visit. */
class ProcedureWalkInService
{
    public function __construct(
        protected ProcedureOrderService $orders,
        protected VisitService $visits,
    ) {}

    /** Atomic: shell visit → shell encounter → billed requisition →
     *  close. A registered `$patient` takes the open-visit guard
     *  (the `open_key` index is the race backstop); an anonymous
     *  `$buyer` gets a patient-less shell — no guard, the captured
     *  name rides the order like the counter sale's buyer fields. */
    public function createRequest(?Patient $patient, array $buyer, User $actor, array $data): ProcedureOrder
    {
        if ($patient) {
            $open = Visit::withoutGlobalScopes()->where('open_key', $patient->id)->first();
            if ($open) {
                throw ValidationException::withMessages([
                    'patient_id' => "Patient already has an open visit — {$open->visit_number}.",
                ]);
            }
        }

        $composed = trim(implode(' ', array_filter([
            $buyer['first_name'] ?? null, $buyer['middle_name'] ?? null, $buyer['last_name'] ?? null,
        ], fn ($v) => $v !== null && trim((string) $v) !== '')));
        $data['buyer_name'] = $buyer === [] || $composed === '' ? null : mb_substr($composed, 0, 150);

        return DB::transaction(function () use ($patient, $data, $actor) {
            try {
                $visit = Visit::create([
                    'visit_number' => NumberSequence::next($actor->company_id, 'VIS'),
                    'status' => 'in_consultation',
                    'open_key' => $patient?->id,
                    'arrived_at' => now(),
                    'visit_type' => 'walk_in',
                    'patient_id' => $patient?->id,
                    'check_in_notes' => $patient
                        ? 'Walk-in procedure request — created at the procedure room desk.'
                        : "Walk-in procedure request — unregistered: {$data['buyer_name']}.",
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if (str($e->getMessage())->before('SQL:')->contains('open_key')) {
                    throw ValidationException::withMessages([
                        'patient_id' => 'Patient already has an open visit.',
                    ]);
                }
                throw $e;
            }

            AuditLogger::record('create', $visit,
                new: [
                    'visit_number' => $visit->visit_number,
                    'visit_type' => 'walk_in',
                    'patient' => $patient?->mrn ?? "unregistered ({$data['buyer_name']})",
                ],
                module: 'procedures', pageKey: 'B4.7',
                reason: "Walk-in procedure visit {$visit->visit_number} opened for "
                    .($patient?->fullName() ?? "{$data['buyer_name']} (unregistered)"));

            $encounter = Encounter::create([
                'visit_id' => $visit->id,
                'encounter_type' => 'outpatient',
                'doctor_profile_id' => null, // desk-originated — no consulting doctor
                'started_by' => $actor->id,
                'started_at' => now(),
            ]);

            AuditLogger::record('create', $encounter,
                new: ['visit_number' => $visit->visit_number],
                module: 'procedures', pageKey: 'B4.7',
                reason: "Walk-in procedure encounter on {$visit->visit_number}");

            // The requisition posts its bill inside this same
            // transaction (B5.9↔B9) — the desk's pay-first gate holds
            // until the bill settles at Payments.
            $order = $this->orders->create($encounter, $actor, $data, 'B4.7', 'procedures');

            // Shell teardown — the only legal completion path releases
            // open_key and force-closes the encounter (D-9).
            $this->visits->transition($visit, 'completed', $actor,
                "Walk-in procedure request #{$order->id} created — shell visit closed", 'B4.7');

            return $order;
        });
    }

    /** Is this order desk-originated? A `walk_in` visit carrying a
     *  doctor-less encounter is the marker — consult encounters stamp
     *  their doctor. */
    public function isDeskRequest(ProcedureOrder $order): bool
    {
        // The shell is unmistakable: doctor-less encounter on a
        // walk-in visit that has ALREADY closed — a live consult on a
        // walk-in visit can also be doctor-less, but it's never
        // 'completed' while its orders are still the doctor's.
        return $order->encounter?->doctor_profile_id === null
            && $order->encounter?->visit?->visit_type === 'walk_in'
            && $order->encounter?->visit?->status === 'completed';
    }
}
