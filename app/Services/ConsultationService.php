<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\QueueToken;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.1 — the consultation step: the doctor picks the next patient,
 *  the token lands in service, the visit enters in_consultation and
 *  the Encounter opens (D-2 — the row every clinical artifact will
 *  hang off). One click = call + start + encounter, atomically. */
class ConsultationService
{
    public function __construct(
        protected VisitService $visits,
        protected ChargeService $charges,
    ) {}

    /** waiting|called → in_service; opens (or reuses) the encounter. */
    public function startConsultation(QueueToken $token, User $actor, string $pageKey = 'B5.1'): Encounter
    {
        if ($token->service_point !== 'consultation') {
            throw ValidationException::withMessages([
                'token' => "Only a consultation token starts a consultation — {$token->label()} is {$token->service_point}.",
            ]);
        }

        return DB::transaction(function () use ($token, $actor, $pageKey) {
            // Serialize on the visit row — a second Start waits for the
            // first, then sees the encounter it created (a plain
            // firstOrCreate on (visit_id, encounter_type) could race
            // into two open encounters — the index isn't unique).
            $visit = $token->visit()->lockForUpdate()->first();

            // An open encounter means the consult is live — idempotent
            // return for double-click / back-button (D-9).
            if ($encounter = $visit->currentEncounter()) {
                return $encounter;
            }

            if ($token->status === 'no_answer') {
                $this->visits->recall($token, $actor, $pageKey);
            }
            if ($token->status === 'waiting') {
                $this->visits->call($token, $actor, $pageKey);
            }
            if ($token->fresh()->status === 'called') {
                $this->visits->start($token, $actor, $pageKey); // visit → in_consultation
            }

            // in_service = already started — falls through to open a
            // fresh encounter below (a closed one is never revived).
            if ($token->fresh()->status !== 'in_service') {
                throw ValidationException::withMessages([
                    'token' => "{$token->label()} is {$token->status} — it can't be started.",
                ]);
            }

            // Always create — never revive a closed encounter row
            // (firstOrCreate would hand back an ended_at-stamped one).
            $encounter = Encounter::create([
                'visit_id' => $visit->id,
                'encounter_type' => 'outpatient',
                'doctor_profile_id' => $visit->doctor_profile_id
                    ?? Staff::where('user_id', $actor->id)->first()?->doctorProfile?->id,
                'started_by' => $actor->id,
                'started_at' => now(),
            ]);

            AuditLogger::record('create', $encounter,
                new: [
                    'visit_number' => $visit->visit_number,
                    'encounter_type' => $encounter->encounter_type,
                    'doctor' => $encounter->doctorProfile?->name,
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: "Consultation opened on {$visit->visit_number}");

            // B9.2 — an armed consult service item auto-bills the visit
            // inside this transaction (no-op when unarmed or billed);
            // the consulting doctor's own fee wins over the tariff.
            $this->charges->postAutoCharge($visit, 'consult', $actor, $encounter->doctorProfile);

            return $encounter;
        });
    }

    /** The doctor's exit: close the encounter and end the visit —
     *  consultation token → done, visit → completed, and the
     *  transition's terminal-state hook stamps ended_at on every
     *  open encounter (which is what freezes the B5.x writers).
     *  A stale-date token (overnight consult — assertLive guards
     *  desk ops to today's queue) skips the desk path and the visit
     *  transitions directly; a token already closed by the queue
     *  desk just takes the direct transition too. */
    public function endConsultation(Visit $visit, User $actor, string $pageKey = 'B5.2'): ?Encounter
    {
        if (! $visit->currentEncounter()) {
            throw ValidationException::withMessages([
                'encounter' => 'No open encounter on this visit.',
            ]);
        }

        return DB::transaction(function () use ($visit, $actor, $pageKey) {
            $token = $visit->queueTokens()
                ->where('service_point', 'consultation')
                ->where('status', 'in_service')
                ->latest('id')->first();

            if ($token && $token->queue_date->isToday()) {
                $this->visits->complete($token, $actor, pageKey: $pageKey);
            } elseif ($visit->canTransitionTo('completed')) {
                // Stale/absent token — the visit-level transition
                // still closes open encounters + retires the token
                // via the terminal-state hook.
                $this->visits->transition($visit, 'completed', $actor,
                    'Consultation finished', $pageKey);
            } else {
                // Terminal visit with a dangling open encounter (the
                // legacy state) — close it directly.
                $visit->encounters()->whereNull('ended_at')
                    ->update(['ended_at' => now()]);
            }

            return $visit->fresh()->encounters()->latest('id')->first();
        });
    }
}
