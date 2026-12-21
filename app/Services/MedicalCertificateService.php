<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\MedicalCertificate;
use App\Models\NumberSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.11 — medical certificates are issued once, then only cancelled
 *  (D-9): paperwork is never edited after issue, so "changing" a
 *  certificate means cancelling it and issuing a corrected one.
 *  The dx snapshot is frozen inside the same transaction (U-2) —
 *  what the certificate disclosed at issue must never change. */
class MedicalCertificateService
{
    public function issue(Encounter $encounter, User $actor, array $data,
        string $pageKey = 'B5.11', string $module = 'consultations'): MedicalCertificate
    {
        // K-4 — the service owns the freeze; issued paperwork can only
        // come out of a live encounter (D-7/D-9).
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'certificate' => "The encounter is closed — certificates can't be issued.",
            ]);
        }

        return DB::transaction(function () use ($encounter, $actor, $data, $pageKey, $module) {
            $cert = MedicalCertificate::create([
                'cert_number' => NumberSequence::next($actor->company_id, 'CERT'),
                'status' => 'issued',
                'cert_type' => $data['cert_type'],
                'title' => $data['title'],
                'body' => $data['body'],
                'valid_from' => $data['valid_from'] ?? null,
                'valid_to' => $data['valid_to'] ?? null,
                'certificate_template_id' => $data['certificate_template_id'] ?? null,
                'diagnosis_snapshot' => $data['diagnosis_snapshot'] ?? null,
                'patient_id' => $encounter->visit->patient_id,
                'visit_id' => $encounter->visit_id,
                'encounter_id' => $encounter->id,
            ]);

            AuditLogger::record('create', $cert,
                new: $cert->only(['cert_number', 'cert_type', 'title', 'valid_from', 'valid_to', 'status']),
                module: $module, pageKey: $pageKey,
                reason: "Certificate {$cert->cert_number} ({$cert->typeLabel()}) issued");

            return $cert;
        });
    }

    public function cancel(MedicalCertificate $cert, User $actor, string $reason,
        string $pageKey = 'B5.11', string $module = 'consultations'): MedicalCertificate
    {
        if (! $cert->isIssued()) {
            throw ValidationException::withMessages([
                'certificate' => "A {$cert->status} certificate can't be cancelled.",
            ]);
        }

        return DB::transaction(function () use ($cert, $actor, $reason, $pageKey, $module) {
            $cert->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();

            AuditLogger::record('update', $cert,
                old: ['status' => 'issued'],
                new: ['status' => 'cancelled', 'reason' => $reason],
                module: $module, pageKey: $pageKey,
                reason: "Certificate {$cert->cert_number} cancelled");

            return $cert->fresh();
        });
    }
}
