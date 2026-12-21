<?php

namespace App\Services;

use App\Models\NursingProcedure;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.4 — the treatment-room register. Like vitals and notes this
 *  is append-only clinical data: no update/delete path exists —
 *  a wrong entry is corrected by recording a new one. */
class NursingProcedureService
{
    /**
     * Record one treatment-room act on an open visit.
     *
     * @param  array{kind:string, drug:?string, dose:?string, route:?string, site:?string, procedure_name:?string, description:?string, outcome:?string}  $data
     */
    public function record(Visit $visit, User $actor, array $data, string $pageKey = 'B4.4'): NursingProcedure
    {
        $kind = $data['kind'] ?? '';
        if (! in_array($kind, NursingProcedure::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Unknown procedure kind.']);
        }

        if (! $visit->isOpen()) {
            throw ValidationException::withMessages([
                'visit' => "Procedures can't be recorded — {$visit->visit_number} is "
                    .str_replace('_', ' ', $visit->status).'.',
            ]);
        }

        // Per-kind completeness — the register entry must actually
        // say what was done.
        $missing = match ($kind) {
            'injection' => array_filter([
                empty(trim((string) ($data['drug'] ?? ''))) ? 'drug' : null,
                empty(trim((string) ($data['dose'] ?? ''))) ? 'dose' : null,
            ]),
            'dressing' => array_filter([
                empty(trim((string) ($data['site'] ?? ''))) ? 'site' : null,
            ]),
            default => array_filter([
                empty(trim((string) ($data['procedure_name'] ?? ''))) ? 'procedure name' : null,
            ]),
        };
        if ($missing) {
            throw ValidationException::withMessages([
                'kind' => ucfirst($kind).' needs '.implode(' and ', $missing).'.',
            ]);
        }

        return DB::transaction(function () use ($visit, $actor, $data, $kind, $pageKey) {
            $entry = NursingProcedure::create([
                'visit_id' => $visit->id,
                'kind' => $kind,
                'drug' => $kind === 'injection' ? trim((string) $data['drug']) : null,
                'dose' => $kind === 'injection' ? trim((string) $data['dose']) : null,
                'route' => $kind === 'injection' ? ($data['route'] ?? null) : null,
                'site' => isset($data['site']) ? trim((string) $data['site']) : null,
                'procedure_name' => $kind === 'procedure' ? trim((string) $data['procedure_name']) : null,
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'outcome' => isset($data['outcome']) ? trim((string) $data['outcome']) : null,
                'done_by' => $actor->id,
                'done_at' => now(),
            ]);

            AuditLogger::record('create', $entry,
                new: [
                    'visit_number' => $visit->visit_number,
                    'kind' => $kind,
                    'summary' => $entry->summary(),
                    'outcome' => $entry->outcome,
                ],
                module: 'visits', pageKey: $pageKey,
                reason: "{$entry->summary()} on {$visit->visit_number}");

            return $entry;
        });
    }
}
