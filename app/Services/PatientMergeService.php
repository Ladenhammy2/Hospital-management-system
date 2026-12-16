<?php

namespace App\Services;

use App\Models\Patient;
use App\Scopes\BranchScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * B1.4 — duplicate detection & merge (K-4 service layer).
 *
 * Merging is an MPI-hygiene operation, so it works across the whole
 * company rather than the actor's branch only — the duplicates it
 * exists to fix are often registered at different facilities. The
 * losing record keeps its identity (MRN stays) and is flagged
 * merged_into the survivor: it disappears from all operational lists
 * but remains for audit history.
 */
class PatientMergeService
{
    /** Demographic fields gap-filled onto the survivor when empty. */
    protected const GAP_FILL = [
        'title_id', 'middle_name', 'alt_phone', 'email', 'id_type_id', 'id_number',
        'nationality_id', 'ethnic_group_id', 'religion_id', 'marital_status_id',
        'occupation_id', 'education_level_id', 'language_id', 'blood_group_id',
        'referral_source_id', 'landmark',
    ];

    /**
     * Candidate duplicate pairs across the company: identical
     * (normalised name + dob), identical phone, or identical
     * type+ID-number. Returns unique pairs of minimal patient data.
     */
    public function duplicatePairs(int $companyId): Collection
    {
        $patients = Patient::withoutGlobalScope(BranchScope::class)
            ->where('company_id', $companyId)
            ->whereNull('merged_into_id')
            ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob',
                   'phone', 'id_type_id', 'id_number', 'branch_id']);

        $norm = fn (string $s) => mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $s)));

        $groups = [];
        foreach ($patients as $p) {
            $name = $norm($p->first_name.' '.$p->last_name);
            if ($name !== ' ' && $p->dob) {
                $groups['namedob|'.$name.'|'.$p->dob->toDateString()][] = ['p' => $p, 'reason' => 'Same name + date of birth'];
            }
            if ($p->phone) {
                $groups['phone|'.$p->phone][] = ['p' => $p, 'reason' => 'Same phone'];
            }
            if ($p->id_type_id && $p->id_number) {
                $groups['id|'.$p->id_type_id.'|'.trim($p->id_number)][] = ['p' => $p, 'reason' => 'Same ID number'];
            }
        }

        // Unique pairs; a pair flagged by several heuristics collects
        // all its reasons.
        $byKey = [];
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            foreach ($members as $i => $a) {
                foreach (array_slice($members, $i + 1) as $b) {
                    $k = $a['p']->id.'-'.$b['p']->id;
                    $byKey[$k]['a'] ??= $a['p'];
                    $byKey[$k]['b'] ??= $b['p'];
                    $byKey[$k]['reasons'][] = $a['reason'];
                }
            }
        }

        return collect($byKey)->map(fn ($p) => [
            'a' => $this->mini($p['a']),
            'b' => $this->mini($p['b']),
            'reasons' => array_values(array_unique($p['reasons'])),
        ])->values();
    }

    /** Minimal card for pair listings. */
    protected function mini(Patient $p): array
    {
        return [
            'id' => $p->id,
            'mrn' => $p->mrn,
            'name' => $p->fullName(),
            'dob' => $p->dob?->toDateString(),
            'phone' => $p->phone,
            'branch_id' => $p->branch_id,
        ];
    }

    /**
     * Merge $drop into $keep: adopt missing demographics onto the
     * survivor, re-point records that were already merged into $drop,
     * flag $drop merged_into → $keep. Audited on both records.
     *
     * @throws ValidationException
     */
    public function merge(Patient $keep, Patient $drop, ?string $reason = null): Patient
    {
        $errors = [];
        if ($keep->id === $drop->id) {
            $errors['drop_id'] = 'A record cannot be merged into itself.';
        }
        if ($keep->company_id !== $drop->company_id) {
            $errors['drop_id'] = 'Records from different companies cannot be merged.';
        }
        if ($keep->merged_into_id) {
            $errors['keep_id'] = "{$keep->mrn} is itself merged — merge into its surviving record instead.";
        }
        if ($drop->merged_into_id) {
            $errors['drop_id'] = "{$drop->mrn} is already merged into {$drop->merged_into_id}.";
        }
        if ($drop->trashed()) {
            $errors['drop_id'] = "{$drop->mrn} is deleted — restore it before merging.";
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($keep, $drop, $reason) {
            // Adopt fields the survivor lacks (never overwrite).
            $adopted = [];
            foreach (self::GAP_FILL as $field) {
                if ($keep->$field === null && $drop->$field !== null) {
                    $adopted[$field] = $drop->$field;
                }
            }
            if ($adopted !== []) {
                $keep->fill($adopted);
            }
            if (! $keep->photo_path && $drop->photo_path) {
                $keep->photo_path = $drop->photo_path;
                $adopted['photo_path'] = $keep->photo_path;
            }
            $keep->save();

            // Chained merges: records merged into the loser re-point to
            // the survivor so the graph never dangles.
            $repointed = Patient::withoutGlobalScope(BranchScope::class)
                ->where('merged_into_id', $drop->id)
                ->update(['merged_into_id' => $keep->id]);

            $drop->forceFill(['merged_into_id' => $keep->id])->save();

            $note = trim((string) $reason);

            AuditLogger::record('update', $drop,
                old: ['merged_into_id' => null],
                new: ['merged_into_id' => $keep->mrn],
                module: 'patients', pageKey: 'B1.4',
                reason: 'Merged into '.$keep->mrn.($note !== '' ? " — {$note}" : ''));

            AuditLogger::record('update', $keep,
                new: ['merged_from' => $drop->mrn, 'adopted_fields' => $adopted, 'repointed_records' => $repointed],
                module: 'patients', pageKey: 'B1.4',
                reason: "Absorbed {$drop->mrn}".($note !== '' ? " — {$note}" : ''));

            return $keep->refresh();
        });
    }
}
