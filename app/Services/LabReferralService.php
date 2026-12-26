<?php

namespace App\Services;

use App\Models\ExternalLab;
use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.11 — send-out tracking over an order item: the bench ships a
 *  sample (or part of it) to an outside laboratory and logs what came
 *  back. Status: sent → received | cancelled. The item's own pipeline
 *  status is untouched — the returned result is keyed through B6.5
 *  like any other, so the verify → release chain still applies. */
class LabReferralService
{
    /** Send an item out — only a sample sitting `received` at the
     *  bench ships; one live referral per item at a time. */
    public function send(LabOrderItem $item, array $data, User $actor, string $pageKey = 'B6.11'): LabReferral
    {
        if ($item->status !== 'received') {
            throw ValidationException::withMessages([
                'item' => "This test is {$item->status} — only a received sample can be sent out.",
            ]);
        }
        if (LabReferral::where('lab_order_item_id', $item->id)->where('status', 'sent')->exists()) {
            throw ValidationException::withMessages([
                'item' => 'This test already has a live send-out — mark it back or cancel it first.',
            ]);
        }

        return DB::transaction(function () use ($item, $data, $actor, $pageKey) {
            $item = LabOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'received') {
                throw ValidationException::withMessages([
                    'item' => "This test is {$item->status} — only a received sample can be sent out.",
                ]);
            }
            if (LabReferral::where('lab_order_item_id', $item->id)->where('status', 'sent')->exists()) {
                throw ValidationException::withMessages([
                    'item' => 'This test already has a live send-out — mark it back or cancel it first.',
                ]);
            }

            // A6.18 — a picked master row links the referral AND names
            // it (snapshot: the lab's name at send time); a blank pick
            // keeps the free-text fallback for one-off destinations.
            $externalLab = ! empty($data['external_lab_id'])
                ? ExternalLab::find($data['external_lab_id']) : null;
            $referredTo = $externalLab?->name ?? trim((string) ($data['referred_to'] ?? ''));
            if ($referredTo === '') {
                throw ValidationException::withMessages([
                    'external_lab_id' => 'Pick a referral lab or type a destination.',
                ]);
            }

            $referral = LabReferral::create([
                'lab_order_item_id' => $item->id,
                'external_lab_id' => $externalLab?->id,
                'referred_to' => mb_substr($referredTo, 0, 150),
                'reference' => ! empty($data['reference']) ? trim($data['reference']) : null,
                'sent_by' => $actor->id,
                'sent_at' => now(),
                'expected_back_on' => $data['expected_back_on'] ?? null,
                'status' => 'sent',
                'notes' => ! empty($data['notes']) ? trim($data['notes']) : null,
            ]);

            AuditLogger::record('create', $referral,
                new: [
                    'item' => "#{$item->id}",
                    'referred_to' => $referral->referred_to,
                    'expected_back' => $referral->expected_back_on?->toDateString(),
                    'sent_by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "Sent out to {$referral->referred_to}");

            return $referral;
        });
    }

    /** The outside lab's report lands — the summary is required; the
     *  item then re-enters B6.5 for proper keying. */
    public function markReceived(LabReferral $referral, string $summary, User $actor, string $pageKey = 'B6.11'): LabReferral
    {
        $summary = trim($summary);
        if ($summary === '') {
            throw ValidationException::withMessages([
                'result_summary' => 'Record what came back — the referral closes with a result summary.',
            ]);
        }

        return DB::transaction(function () use ($referral, $summary, $actor, $pageKey) {
            $referral = LabReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
            if (! $referral->isSent()) {
                throw ValidationException::withMessages(['referral' => "This send-out is {$referral->status}."]);
            }

            $referral->update([
                'status' => 'received',
                'received_by' => $actor->id,
                'received_at' => now(),
                'result_summary' => mb_substr($summary, 0, 1000),
            ]);

            AuditLogger::record('update', $referral,
                old: ['status' => 'sent'],
                new: ['status' => 'received', 'received_by' => $actor->name, 'result_summary' => $referral->result_summary],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'Referral result back');

            return $referral;
        });
    }

    /** Withdraw the send-out — reason mandatory (it voids an issued
     *  artefact, U-1's reason-required class). */
    public function cancel(LabReferral $referral, string $reason, User $actor, string $pageKey = 'B6.11'): LabReferral
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A cancel reason is required.']);
        }

        return DB::transaction(function () use ($referral, $reason, $actor, $pageKey) {
            $referral = LabReferral::whereKey($referral->id)->lockForUpdate()->firstOrFail();
            if (! $referral->isSent()) {
                throw ValidationException::withMessages(['referral' => "This send-out is {$referral->status}."]);
            }

            $referral->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason,
            ]);

            AuditLogger::record('update', $referral,
                old: ['status' => 'sent'],
                new: ['status' => 'cancelled', 'reason' => $reason, 'cancelled_by' => $actor->name],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'Send-out cancelled');

            return $referral;
        });
    }
}
