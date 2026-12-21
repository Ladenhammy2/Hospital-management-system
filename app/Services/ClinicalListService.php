<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.5 — writes to the patient's permanent safety lists. Allergies
 *  move active → resolved (terminal); conditions move
 *  active ↔ controlled → resolved via the model's transition map
 *  (D-9). A duplicate active entry is rejected — the list is a
 *  registry, not a log. Everything audited under B5.5 (U-2). */
class ClinicalListService
{
    public function addAllergy(Patient $patient, array $data, User $actor, string $pageKey = 'B5.5'): PatientAllergy
    {
        return DB::transaction(function () use ($patient, $data, $actor, $pageKey) {
            $allergy = PatientAllergy::create([
                'patient_id' => $patient->id,
                'allergen_id' => $data['allergen_id'] ?? null,
                'other_allergen' => $data['other_allergen'] ?? null,
                'reaction' => $data['reaction'] ?? null,
                'severity_id' => $data['severity_id'] ?? null,
                'noted_on' => $data['noted_on'] ?? null,
                'note' => $data['note'] ?? null,
                'status' => 'active',
                'recorded_by' => $actor->id,
            ]);

            AuditLogger::record('create', $allergy,
                new: [
                    'patient' => $patient->mrn,
                    'allergen' => $allergy->allergenName(),
                    'reaction' => $allergy->reaction,
                    'severity' => $allergy->severity?->name,
                    'status' => 'active',
                ],
                module: 'patients', pageKey: $pageKey,
                reason: "Allergy recorded on {$patient->mrn}");

            return $allergy;
        });
    }

    /** active → resolved: outgrown, ruled out, or entered in error —
     *  the row stays for history (D-7). */
    public function resolveAllergy(PatientAllergy $allergy, ?string $note, User $actor, string $pageKey = 'B5.5'): PatientAllergy
    {
        $this->assertTransition($allergy->status, PatientAllergy::TRANSITIONS, 'resolved', 'allergy');

        return DB::transaction(function () use ($allergy, $note, $actor, $pageKey) {
            $old = ['status' => $allergy->status];

            $allergy->forceFill([
                'status' => 'resolved',
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
                'resolution_note' => $note,
            ])->save();

            AuditLogger::record('update', $allergy,
                old: $old,
                new: [
                    'status' => 'resolved',
                    'resolved_by' => $actor->name,
                    'resolution_note' => $note,
                ],
                module: 'patients', pageKey: $pageKey,
                reason: "Allergy {$allergy->allergenName()} resolved");

            return $allergy->fresh();
        });
    }

    public function addCondition(Patient $patient, array $data, User $actor, string $pageKey = 'B5.5'): PatientCondition
    {
        return DB::transaction(function () use ($patient, $data, $actor, $pageKey) {
            $condition = PatientCondition::create([
                'patient_id' => $patient->id,
                'name' => trim($data['name']),
                'code' => $data['code'] ?? null,
                'diagnosed_on' => $data['diagnosed_on'] ?? null,
                'note' => $data['note'] ?? null,
                'status' => 'active',
                'recorded_by' => $actor->id,
            ]);

            AuditLogger::record('create', $condition,
                new: [
                    'patient' => $patient->mrn,
                    'name' => $condition->name,
                    'code' => $condition->code,
                    'status' => 'active',
                ],
                module: 'patients', pageKey: $pageKey,
                reason: "Chronic condition recorded on {$patient->mrn}");

            return $condition;
        });
    }

    /** controlled | resolved | (back to) active — the map owns
     *  what's legal; →resolved stamps who/when/note. */
    public function transitionCondition(PatientCondition $condition, string $to, ?string $note, User $actor, string $pageKey = 'B5.5'): PatientCondition
    {
        $this->assertTransition($condition->status, PatientCondition::TRANSITIONS, $to, 'condition');

        return DB::transaction(function () use ($condition, $to, $note, $actor, $pageKey) {
            $old = ['status' => $condition->status];

            $attrs = ['status' => $to];
            if ($to === 'resolved') {
                $attrs += [
                    'resolved_by' => $actor->id,
                    'resolved_at' => now(),
                    'resolution_note' => $note,
                ];
            }
            $condition->forceFill($attrs)->save();

            AuditLogger::record('update', $condition,
                old: $old,
                new: ['status' => $to] + ($to === 'resolved' ? [
                    'resolved_by' => $actor->name,
                    'resolution_note' => $note,
                ] : []),
                module: 'patients', pageKey: $pageKey,
                reason: "Condition {$condition->name} {$old['status']} → {$to}");

            return $condition->fresh();
        });
    }

    private function assertTransition(string $from, array $map, string $to, string $what): void
    {
        if (! in_array($to, $map[$from] ?? [], true)) {
            throw ValidationException::withMessages([
                $what => "This {$what} is {$from} — it can't move to {$to}.",
            ]);
        }
    }
}
