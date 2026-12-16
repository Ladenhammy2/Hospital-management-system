<?php

namespace App\Services;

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
    public function create(User $actor, array $data): Referral
    {
        return DB::transaction(function () use ($actor, $data) {
            $referral = Referral::create([
                'referral_number' => NumberSequence::next($actor->company_id, 'REF'),
                'status' => 'draft',
                'direction' => $data['direction'],
                'patient_id' => $data['patient_id'],
                'visit_id' => $data['visit_id'] ?? null,
                'referrer_id' => $data['referrer_id'] ?? null,
                'facility_name' => $data['facility_name'] ?? null,
                'specialty_id' => $data['specialty_id'] ?? null,
                'urgency' => $data['urgency'] ?? 'routine',
                'reason' => $data['reason'],
                'clinical_summary' => $data['clinical_summary'] ?? null,
            ]);

            AuditLogger::record('create', $referral,
                new: $this->audited($referral),
                module: 'visits', pageKey: 'B3.6',
                reason: "Referral {$data['direction']} created");

            return $referral;
        });
    }

    /** D-9 — the only way a referral status changes. */
    public function transition(Referral $referral, string $to, User $actor, ?string $reason = null): Referral
    {
        if (! $referral->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => "A {$referral->status} referral can't become {$to}.",
            ]);
        }

        return DB::transaction(function () use ($referral, $to, $actor, $reason) {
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
                module: 'visits', pageKey: 'B3.6',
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
