<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\NumberSequence;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B3.6 — referral lifecycle: atomic REF number on create (D-10),
 *  status moves only through the D-9 TRANSITIONS map with the
 *  bookkeeping (timestamps, responder note, cancellation) and audit
 *  row written inside the same transaction (U-2). */
class ReferralService
{
    public function create(User $actor, array $data, string $pageKey = 'B3.6', string $module = 'visits'): Referral
    {
        // K-4 — an encounter-anchored letter can only be drafted on a
        // live encounter (D-7/D-9). The B3.6 registry path carries no
        // encounter_id and skips this guard.
        if (! empty($data['encounter_id'])
            && ! Encounter::find($data['encounter_id'])?->isOpen()) {
            throw ValidationException::withMessages([
                'referral' => "The encounter is closed — the letter can't be drafted.",
            ]);
        }

        return DB::transaction(function () use ($actor, $data, $pageKey, $module) {
            $referral = Referral::create([
                'referral_number' => NumberSequence::next($actor->company_id, 'REF'),
                'status' => 'draft',
                'direction' => $data['direction'],
                'patient_id' => $data['patient_id'],
                'visit_id' => $data['visit_id'] ?? null,
                'encounter_id' => $data['encounter_id'] ?? null,
                'referrer_id' => $data['referrer_id'] ?? null,
                'facility_name' => $data['facility_name'] ?? null,
                'specialty_id' => $data['specialty_id'] ?? null,
                'urgency' => $data['urgency'] ?? 'routine',
                'reason' => $data['reason'] ?? null,
                'referral_reason_id' => $data['referral_reason_id'] ?? null,
                'clinical_summary' => $data['clinical_summary'] ?? null,
            ]);

            AuditLogger::record('create', $referral,
                new: $this->audited($referral),
                module: $module, pageKey: $pageKey,
                reason: "Referral {$data['direction']} created");

            return $referral;
        });
    }

    /** D-9 — the only way a referral status changes. */
    public function transition(Referral $referral, string $to, User $actor, ?string $reason = null,
        string $pageKey = 'B3.6', string $module = 'visits'): Referral
    {
        if (! $referral->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => "A {$referral->status} referral can't become {$to}.",
            ]);
        }

        // Issuing an encounter-linked letter freezes dx — the
        // encounter must still be live when it goes out (K-4).
        if ($to === 'sent' && $referral->encounter_id
            && ! $referral->encounter?->isOpen()) {
            throw ValidationException::withMessages([
                'referral' => 'The encounter is closed — the letter can no longer be issued.',
            ]);
        }

        return DB::transaction(function () use ($referral, $to, $actor, $reason, $pageKey, $module) {
            $old = ['status' => $referral->status];

            $referral->status = $to;
            match ($to) {
                'sent' => $referral->sent_at = now(),
                'accepted', 'rejected' => [
                    $referral->responded_at = now(),
                    $referral->response_note = $reason,
                ],
                'completed' => [
                    $referral->completed_at = now(),
                    $referral->response_note = $reason ?? $referral->response_note,
                ],
                'cancelled' => [
                    $referral->cancelled_by = $actor->id,
                    $referral->cancellation_reason = $reason,
                ],
                default => null,
            };
            $referral->save();

            AuditLogger::record('update', $referral,
                old: $old,
                new: ['status' => $to, 'reason' => $reason],
                module: $module, pageKey: $pageKey,
                reason: "Referral {$referral->referral_number} → {$to}");

            return $referral->fresh();
        });
    }

    private function audited(Referral $r): array
    {
        return $r->only([
            'referral_number', 'direction', 'patient_id', 'visit_id',
            'referrer_id', 'facility_name', 'specialty_id', 'urgency',
            'reason', 'status',
        ]);
    }
}
