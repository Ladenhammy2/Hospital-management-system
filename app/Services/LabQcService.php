<?php

namespace App\Services;

use App\Models\LabQcRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.9 — QC control records: the bench documents each control run
 *  (level + expected band + observed). When the observed value and
 *  the band are numeric, pass/fail is decided server-side; otherwise
 *  the operator's verdict is recorded. Records are log entries —
 *  wrong ones are voided with a reason, never edited (D-7). */
class LabQcService
{
    public function record(array $data, User $actor, string $pageKey = 'B6.9'): LabQcRecord
    {
        $observed = trim((string) $data['observed_value']);
        if ($observed === '') {
            throw ValidationException::withMessages(['observed_value' => 'Record what the control read.']);
        }

        // Server-decided verdict when the read is numeric and a band
        // exists; otherwise the operator's posted pass/fail stands.
        $passed = array_key_exists('passed', $data) ? (bool) $data['passed'] : null;
        $low = $data['expected_low'] ?? null;
        $high = $data['expected_high'] ?? null;
        if (is_numeric($observed) && ($low !== null || $high !== null)) {
            $passed = ($low === null || (float) $observed >= (float) $low)
                && ($high === null || (float) $observed <= (float) $high);
        }
        if ($passed === null) {
            throw ValidationException::withMessages([
                'passed' => 'Mark the run pass or fail — or give an expected band so it can be judged.',
            ]);
        }

        return DB::transaction(function () use ($data, $observed, $passed, $actor, $pageKey) {
            $record = LabQcRecord::create([
                'lab_test_id' => $data['lab_test_id'] ?? null,
                'lab_test_parameter_id' => $data['lab_test_parameter_id'] ?? null,
                'performed_at' => $data['performed_at'] ?? now(),
                'control_level' => trim($data['control_level']),
                'expected_low' => $data['expected_low'] ?? null,
                'expected_high' => $data['expected_high'] ?? null,
                'observed_value' => $observed,
                'passed' => $passed,
                // A6.10 — the registry row is canonical; the free-text
                // name mirrors it (or stands alone as the fallback).
                'analyzer_id' => $data['analyzer_id'] ?? null,
                'instrument_name' => ! empty($data['instrument_name']) ? trim($data['instrument_name'])
                    : (\App\Models\LabAnalyzer::find($data['analyzer_id'] ?? 0)?->name),
                'notes' => ! empty($data['notes']) ? trim($data['notes']) : null,
                'status' => 'recorded',
            ]);

            AuditLogger::record('create', $record,
                new: [
                    'test' => $record->test?->name,
                    'parameter' => $record->parameter?->name,
                    'level' => $record->control_level,
                    'observed' => $record->observed_value,
                    'passed' => $record->passed,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "QC {$record->control_level} — ".($passed ? 'PASS' : 'FAIL'));

            return $record;
        });
    }

    /** Void a wrong record — reason mandatory (D-7 soft state). */
    public function void(LabQcRecord $record, string $reason, User $actor, string $pageKey = 'B6.9'): LabQcRecord
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A void reason is required.']);
        }

        return DB::transaction(function () use ($record, $reason, $actor, $pageKey) {
            $record = LabQcRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($record->isVoided()) {
                throw ValidationException::withMessages(['record' => 'This QC record is already voided.']);
            }

            $record->update([
                'status' => 'voided',
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'voided_reason' => $reason,
            ]);

            AuditLogger::record('update', $record,
                old: ['status' => 'recorded'],
                new: ['status' => 'voided', 'reason' => $reason, 'voided_by' => $actor->name],
                module: 'laboratory', pageKey: $pageKey,
                reason: 'QC record voided');

            return $record;
        });
    }
}
