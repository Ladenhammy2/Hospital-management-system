<?php

namespace App\Services;

use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.4 — the encounter's diagnosis list. Writes live while the
 *  encounter is open; a wrong entry is withdrawn (stamped), never
 *  erased (D-7). One ACTIVE primary per encounter — promoting a
 *  second is rejected, not silently swapped. `notifiable` stamps
 *  from the code at insert — the C-7 surveillance feed reads the
 *  stamped flag, not the catalogue. */
class DiagnosisService
{
    public function add(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.4'): Diagnosis
    {
        $this->assertOpen($encounter);
        $this->assertPrimaryFree($encounter, $data['type']);

        return DB::transaction(function () use ($encounter, $actor, $data, $pageKey) {
            $code = isset($data['diagnosis_code_id'])
                ? DiagnosisCode::find($data['diagnosis_code_id'])
                : null;

            $dx = Diagnosis::create([
                'encounter_id' => $encounter->id,
                'diagnosis_code_id' => $code?->id,
                'other_diagnosis' => $code ? null : trim($data['other_diagnosis']),
                'type' => $data['type'],
                'rank' => $data['rank'] ?? 0,
                'notes' => isset($data['notes']) ? trim($data['notes']) ?: null : null,
                'notifiable' => (bool) $code?->notifiable,
                'status' => 'active',
                'entered_by' => $actor->id,
            ]);

            AuditLogger::record('create', $dx,
                new: [
                    'visit_number' => $encounter->visit?->visit_number,
                    'diagnosis' => $dx->label(),
                    'type' => $dx->type,
                    'notifiable' => $dx->notifiable,
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: ($dx->notifiable ? 'NOTIFIABLE — ' : '')
                    ."Diagnosis {$dx->label()} recorded on {$encounter->visit?->visit_number}");

            return $dx;
        });
    }

    /** Type/rank/notes may move while the encounter is open; the code
     *  itself is fixed — a wrong code is withdrawn and re-entered,
     *  keeping the audit trail honest. */
    public function update(Diagnosis $dx, User $actor, array $data, string $pageKey = 'B5.4'): Diagnosis
    {
        $this->assertOpen($dx->encounter);
        if (! $dx->isActive()) {
            throw ValidationException::withMessages([
                'type' => 'A withdrawn diagnosis is closed — record a new entry instead.',
            ]);
        }
        if (($data['type'] ?? $dx->type) === 'primary' && $dx->type !== 'primary') {
            $this->assertPrimaryFree($dx->encounter, 'primary');
        }

        return DB::transaction(function () use ($dx, $data, $pageKey) {
            $old = $dx->only(['type', 'rank', 'notes']);
            $dx->update([
                'type' => $data['type'] ?? $dx->type,
                'rank' => $data['rank'] ?? $dx->rank,
                'notes' => array_key_exists('notes', $data)
                    ? (trim((string) $data['notes']) ?: null) : $dx->notes,
            ]);

            AuditLogger::record('update', $dx, old: $old, new: $dx->only(['type', 'rank', 'notes']),
                module: 'consultations', pageKey: $pageKey,
                reason: "Diagnosis {$dx->label()} updated");

            return $dx;
        });
    }

    public function withdraw(Diagnosis $dx, User $actor, ?string $reason = null, string $pageKey = 'B5.4'): Diagnosis
    {
        $this->assertOpen($dx->encounter);
        if (! $dx->isActive()) {
            throw ValidationException::withMessages([
                'type' => 'Already withdrawn.',
            ]);
        }

        return DB::transaction(function () use ($dx, $actor, $reason, $pageKey) {
            $dx->update([
                'status' => 'withdrawn',
                'withdrawn_by' => $actor->id,
                'withdrawn_at' => now(),
                'withdrawn_reason' => $reason ? trim($reason) : null,
            ]);

            AuditLogger::record('update', $dx,
                old: ['status' => 'active'],
                new: ['status' => 'withdrawn', 'reason' => $dx->withdrawn_reason],
                module: 'consultations', pageKey: $pageKey,
                reason: "Diagnosis {$dx->label()} withdrawn");

            return $dx;
        });
    }

    protected function assertOpen(Encounter $encounter): void
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'type' => 'The encounter is closed — its diagnosis list is frozen.',
            ]);
        }
    }

    /** Exactly one ACTIVE primary per encounter. */
    protected function assertPrimaryFree(Encounter $encounter, string $type): void
    {
        if ($type !== 'primary') {
            return;
        }
        $existing = $encounter->diagnoses()->where('status', 'active')->where('type', 'primary')->first();
        if ($existing) {
            throw ValidationException::withMessages([
                'type' => "A primary diagnosis already exists ({$existing->label()}) — demote or withdraw it first.",
            ]);
        }
    }
}
