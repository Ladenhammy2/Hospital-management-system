<?php

namespace App\Services;

use App\Models\User;
use App\Models\Visit;
use App\Models\VitalReading;
use App\Models\VitalSignType;
use App\Models\VitalValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.1 — vitals capture. One submission = one VitalReading session
 *  (who/when) plus a VitalValue row per measured type. The form is
 *  driven by the A5.9 vital-sign-types catalog so custom types need
 *  no schema change. Readings are append-only clinical data — a wrong
 *  entry is corrected by recording again, never edited (D-7). */
class VitalsService
{
    /**
     * Record one capture session on a visit.
     *
     * @param  array<int, array{type_id:int, value:?string, value_2:?string, value_text:?string}>  $submitted
     * @param  \App\Models\PatientFlowsheet|null  $flowsheet  B5.14 — the
     *         reading joins this flowsheet; must be active and belong
     *         to the visit's patient (re-verified, S-7).
     */
    public function record(Visit $visit, User $actor, array $submitted, ?string $note = null,
        ?\App\Models\PatientFlowsheet $flowsheet = null): VitalReading
    {
        // Vitals are a live-visit act — triage captures the baseline;
        // the doctor may re-measure mid-consultation.
        if (! in_array($visit->status, ['in_triage', 'in_consultation'], true)) {
            throw ValidationException::withMessages([
                'visit' => "Vitals are recorded while the patient is in triage or consultation (visit is {$visit->status}).",
            ]);
        }

        if ($flowsheet) {
            if ($flowsheet->patient_id !== $visit->patient_id || $flowsheet->status !== 'active') {
                throw ValidationException::withMessages([
                    'flowsheet' => 'Readings join an active flowsheet of this patient only.',
                ]);
            }
        }

        // Only types granted to this facility resolve — a filled row
        // against a restricted foreign-facility type is an error, not
        // a silently dropped reading (S-7).
        $types = VitalSignType::query()->where('active', true)
            ->forBranch($visit->branch_id)->get()->keyBy('id');

        $rows = collect($submitted)
            ->map(fn ($v) => ['row' => $v, 'type' => $types->get((int) ($v['type_id'] ?? 0))])
            ->filter(fn ($e) => $this->filled($e['row']))
            ->values();

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'readings' => 'Record at least one vital.',
            ]);
        }

        // Per-kind completeness — a half-entered BP is an error, not a
        // silently dropped half.
        foreach ($rows as $e) {
            $t = $e['type'];
            if (! $t) {
                throw ValidationException::withMessages([
                    'readings' => 'A submitted vital type is not offered at this facility.',
                ]);
            }
            $r = $e['row'];
            $missing = match ($t->value_kind) {
                'bp' => ! is_numeric($r['value'] ?? null) || ! is_numeric($r['value_2'] ?? null)
                    ? 'systolic and diastolic' : null,
                'text' => ! isset($r['value_text']) || trim((string) $r['value_text']) === ''
                    ? 'a value' : null,
                default => ! is_numeric($r['value'] ?? null) ? 'a value' : null,
            };
            if ($missing) {
                throw ValidationException::withMessages([
                    'readings' => "{$t->name} needs {$missing}.",
                ]);
            }
        }

        return DB::transaction(function () use ($visit, $actor, $rows, $note, $flowsheet) {
            $reading = VitalReading::create([
                'visit_id' => $visit->id,
                'flowsheet_id' => $flowsheet?->id,
                'taken_by' => $actor->id,
                'taken_at' => now(),
                'note' => $note,
            ]);

            $values = $rows->map(fn ($e) => VitalValue::create([
                'vital_reading_id' => $reading->id,
                'vital_sign_type_id' => $e['type']->id,
                'value' => $e['type']->value_kind === 'text' ? null : ($e['row']['value'] ?? null),
                'value_2' => $e['row']['value_2'] ?? null,
                'value_text' => $e['type']->value_kind === 'text' ? trim((string) $e['row']['value_text']) : null,
            ]));

            AuditLogger::record('create', $reading,
                new: [
                    'visit_number' => $visit->visit_number,
                    'vitals' => $values->map(fn (VitalValue $v) => [
                        'vital' => $v->type->name,
                        'value' => $v->type->renderValue($v),
                    ])->all(),
                ],
                module: 'visits', pageKey: 'B4.1',
                reason: "Vitals recorded on {$visit->visit_number}");

            return $reading;
        });
    }

    /** Any value box filled → the row counts as an attempted reading. */
    private function filled(array $row): bool
    {
        return isset($row['value']) && trim((string) $row['value']) !== ''
            || isset($row['value_2']) && trim((string) $row['value_2']) !== ''
            || isset($row['value_text']) && trim((string) $row['value_text']) !== '';
    }
}
