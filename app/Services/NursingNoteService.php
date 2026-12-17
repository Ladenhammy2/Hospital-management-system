<?php

namespace App\Services;

use App\Models\NursingNote;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.3 — append-only nursing narrative. The service owns the only
 *  write path: there is deliberately no update or delete method —
 *  a wrong note is corrected by writing a new one (the trail stays
 *  complete and trustworthy). */
class NursingNoteService
{
    public function add(Visit $visit, User $author, string $category, string $note, string $pageKey = 'B4.3'): NursingNote
    {
        if (! in_array($category, NursingNote::CATEGORIES, true)) {
            throw ValidationException::withMessages([
                'category' => 'Unknown note category.',
            ]);
        }

        // Notes live for the duration of the encounter — a nurse may
        // document while the patient waits, sits in triage, or is
        // being seen; a closed visit takes no more entries.
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages([
                'visit' => "Notes can't be added — {$visit->visit_number} is "
                    .str_replace('_', ' ', $visit->status).'.',
            ]);
        }

        return DB::transaction(function () use ($visit, $author, $category, $note, $pageKey) {
            $entry = NursingNote::create([
                'visit_id' => $visit->id,
                'author_id' => $author->id,
                'category' => $category,
                'note' => trim($note),
            ]);

            AuditLogger::record('create', $entry,
                new: [
                    'visit_number' => $visit->visit_number,
                    'category' => $category,
                    'note' => $entry->note,
                ],
                module: 'visits', pageKey: $pageKey,
                reason: "Nursing note on {$visit->visit_number}");

            return $entry;
        });
    }
}
