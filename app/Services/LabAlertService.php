<?php

namespace App\Services;

use App\Models\LabCriticalAlert;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.8 — the critical-value workflow (C-4's second half). A raised
 *  alert stays open until a human acknowledges it WITH a note — a
 *  critical result can never be silently dismissed. */
class LabAlertService
{
    /** Close the alert: mandatory note, who + when stamped. */
    public function acknowledge(LabCriticalAlert $alert, string $note, User $actor, string $pageKey = 'B6.8'): LabCriticalAlert
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages([
                'note' => 'A note is required — a critical value is never silently dismissed (C-4).',
            ]);
        }

        return DB::transaction(function () use ($alert, $note, $actor, $pageKey) {
            // V-9 — two acknowledgers race on the row lock, not the flag.
            $alert = LabCriticalAlert::whereKey($alert->id)->lockForUpdate()->firstOrFail();
            if (! $alert->isOpen()) {
                throw ValidationException::withMessages([
                    'alert' => "Already acknowledged by {$alert->acknowledgedBy?->name}.",
                ]);
            }

            $alert->update([
                'acknowledged_by' => $actor->id,
                'acknowledged_at' => now(),
                'ack_note' => $note,
            ]);

            AuditLogger::record('update', $alert,
                old: ['acknowledged_at' => null],
                new: [
                    'acknowledged_by' => $actor->name,
                    'ack_note' => $note,
                    'flag' => $alert->flag,
                    'value' => $alert->orderItem?->test?->restricted
                        ? '[restricted]' : "{$alert->parameter_name} {$alert->result_value} {$alert->unit_name}",
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'Critical value acknowledged');

            return $alert;
        });
    }
}
