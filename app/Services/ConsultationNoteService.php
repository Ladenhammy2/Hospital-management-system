<?php

namespace App\Services;

use App\Models\ConsultationNote;
use App\Models\ConsultationNoteAddendum;
use App\Models\Encounter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.3 — the SOAP note's write paths, all audited under B5.3:
 *   draft    — new note on an open encounter
 *   update   — draft only, and only by its author (record ownership)
 *   sign     — draft → final; stamps signed_by/at (C-5 freezes it)
 *   addendum — the only change a final note accepts
 *  There is no delete or edit-after-sign — by design. */
class ConsultationNoteService
{
    public function draft(Encounter $encounter, User $author, array $data, string $pageKey = 'B5.3'): ConsultationNote
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'chief_complaint' => "This encounter is closed — notes can't be added.",
            ]);
        }

        return DB::transaction(function () use ($encounter, $author, $data, $pageKey) {
            $note = ConsultationNote::create([
                'encounter_id' => $encounter->id,
                'author_id' => $author->id,
                'chief_complaint' => trim($data['chief_complaint']),
                'examination' => $this->clean($data['examination'] ?? null),
                'assessment' => $this->clean($data['assessment'] ?? null),
                'plan' => $this->clean($data['plan'] ?? null),
                'status' => 'draft',
            ]);

            AuditLogger::record('create', $note,
                new: [
                    'visit_number' => $encounter->visit?->visit_number,
                    'status' => 'draft',
                    'chief_complaint' => $note->chief_complaint,
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: "SOAP note drafted on {$encounter->visit?->visit_number}");

            return $note;
        });
    }

    /** Drafts belong to their author — nobody else may touch the
     *  wording before sign-off (record ownership rule). */
    public function update(ConsultationNote $note, User $actor, array $data, string $pageKey = 'B5.3'): ConsultationNote
    {
        $this->assertDraftOwnedBy($note, $actor);
        if (! $note->encounter?->isOpen()) {
            throw ValidationException::withMessages([
                'chief_complaint' => 'The encounter is closed — the draft can be signed, not rewritten.',
            ]);
        }

        return DB::transaction(function () use ($note, $data, $pageKey) {
            $old = $note->only(ConsultationNote::FIELDS);
            $note->update([
                'chief_complaint' => trim($data['chief_complaint']),
                'examination' => $this->clean($data['examination'] ?? null),
                'assessment' => $this->clean($data['assessment'] ?? null),
                'plan' => $this->clean($data['plan'] ?? null),
            ]);

            AuditLogger::record('update', $note,
                old: $old, new: $note->only(ConsultationNote::FIELDS),
                module: 'consultations', pageKey: $pageKey,
                reason: 'SOAP draft updated');

            return $note;
        });
    }

    /** Sign-off — the C-5 line. After this the note is immutable;
     *  only addenda may follow. Author signs their own note. */
    public function sign(ConsultationNote $note, User $actor, string $pageKey = 'B5.3'): ConsultationNote
    {
        // Late sign-off is legitimate — a dictated note may be signed
        // after the encounter closed; the signature stamps when.
        $this->assertDraftOwnedBy($note, $actor);

        return DB::transaction(function () use ($note, $actor, $pageKey) {
            $note->update([
                'status' => 'final',
                'signed_by' => $actor->id,
                'signed_at' => now(),
            ]);

            AuditLogger::record('update', $note,
                old: ['status' => 'draft'],
                new: ['status' => 'final', 'signed_by' => $actor->name, 'signed_at' => $note->signed_at?->toIso8601String()],
                module: 'consultations', pageKey: $pageKey,
                reason: 'SOAP note signed & finalised');

            return $note;
        });
    }

    /** C-5 — the only write a final note accepts: an addendum that
     *  preserves the original and carries its own author/time. */
    public function addAddendum(ConsultationNote $note, User $actor, string $text, string $pageKey = 'B5.3'): ConsultationNoteAddendum
    {
        if (! $note->isFinal()) {
            throw ValidationException::withMessages([
                'note' => 'Addenda attach to final notes — sign the note first.',
            ]);
        }

        return DB::transaction(function () use ($note, $actor, $text, $pageKey) {
            $addendum = ConsultationNoteAddendum::create([
                'consultation_note_id' => $note->id,
                'author_id' => $actor->id,
                'note' => trim($text),
            ]);

            AuditLogger::record('create', $addendum,
                new: [
                    'consultation_note_id' => $note->id,
                    'note' => $addendum->note,
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: "Addendum on SOAP note #{$note->id}");

            return $addendum;
        });
    }

    protected function assertDraftOwnedBy(ConsultationNote $note, User $actor): void
    {
        if (! $note->isDraft()) {
            throw ValidationException::withMessages([
                'chief_complaint' => 'This note is signed — corrections go in as addenda.',
            ]);
        }
        if ($note->author_id !== $actor->id) {
            throw ValidationException::withMessages([
                'chief_complaint' => 'Only the author can edit or sign a draft note.',
            ]);
        }
    }

    protected function clean(?string $value): ?string
    {
        $v = $value === null ? null : trim($value);

        return $v === '' ? null : $v;
    }
}
