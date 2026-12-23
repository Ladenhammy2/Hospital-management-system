<?php

namespace App\Services;

use App\Models\ProcedureOrderItem;
use App\Models\ProcedureRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B4.8 — the operative-record write paths, audited under module
 *  `procedures` with the desk key. Same semantics as the imaging
 *  report pipeline:
 *
 *   enter      — dictation save. Creates the v1 draft of a doc_type
 *                (op_note | anaesthesia), or rewrites the author's
 *                own draft in place (U-1 carries the replaced
 *                sections). Item stays `done` while drafts exist.
 *   finalize   — draft → final, item done → `documented`. Only the
 *                dictating author can submit their own record.
 *   approve    — second signature: refuses the recorder's own work
 *                (Z-4 SoD) unless the role holds the B4.8S
 *                self-approval override. final → approved_at; the
 *                item reaches `approved` only when EVERY required
 *                document is approved — op note always, plus the
 *                anaesthesia chart under deep anaesthesia
 *                (documents-complete gate).
 *   reject     — the approver bounces a final record: → draft with
 *                a mandatory rejected_reason; if nothing else is
 *                still submitted the item reverts to `done`.
 *   amend      — post-approval correction (C-5): the approved
 *                version is marked `amended` (body preserved, never
 *                edited), a fresh draft version carries the reason +
 *                amends_id and re-enters the finalize → approve
 *                chain; the item reopens to `documented`. */
class ProcedureRecordService
{
    /** Dictation save — creates the draft or rewrites the author's own. */
    public function enter(ProcedureOrderItem $item, string $docType, array $data, User $actor, string $pageKey = 'B4.8'): ProcedureRecord
    {
        if (! in_array($docType, ProcedureRecord::DOC_TYPES, true)) {
            throw ValidationException::withMessages(['doc_type' => 'Unknown document type.']);
        }
        if ($docType === 'anaesthesia' && ! $item->anesthesia) {
            throw ValidationException::withMessages([
                'doc_type' => 'No anaesthesia class on this line — there is nothing to chart.',
            ]);
        }

        return DB::transaction(function () use ($item, $docType, $data, $actor, $pageKey) {
            // V-9 — serialize record writes on the order line: a second
            // writer blocks here, then sees the committed state below.
            $item = ProcedureOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['done', 'documented', 'approved'], true)) {
                throw ValidationException::withMessages([
                    'record' => "This procedure is {$item->status} — only a performed procedure gets an operative record.",
                ]);
            }

            $record = $item->currentRecord($docType);
            if ($record && ! $record->isDraft()) {
                throw ValidationException::withMessages([
                    'record' => 'This record is already submitted — corrections go through Amend.',
                ]);
            }
            if ($record && $record->reported_by !== $actor->id) {
                throw ValidationException::withMessages([
                    'record' => "Only {$record->reportedBy?->name} (who dictated it) can revise this draft.",
                ]);
            }

            $fields = [
                'technique' => $this->clean($data['technique'] ?? null),
                'findings' => $this->clean($data['findings'] ?? null),
                'outcome' => $this->clean($data['outcome'] ?? null),
                'complications' => $this->clean($data['complications'] ?? null),
                'notes' => $this->clean($data['notes'] ?? null, 500),
            ];
            if (($fields['findings'] ?? '') === '' && ($fields['outcome'] ?? '') === '') {
                throw ValidationException::withMessages([
                    'findings' => 'Enter findings or an outcome — an empty record is not a record.',
                ]);
            }

            if ($record) {
                // Author's own draft — rewrite in place; audit the
                // replaced sections (U-1).
                $old = [
                    'technique' => $record->technique,
                    'findings' => $record->findings,
                    'outcome' => $record->outcome,
                    'complications' => $record->complications,
                    'notes' => $record->notes,
                ];
                $record->update($fields + ['rejected_reason' => null]);
                $action = 'update';
            } else {
                $record = ProcedureRecord::create($fields + [
                    'procedure_order_item_id' => $item->id,
                    'doc_type' => $docType,
                    'version' => 1,
                    'status' => 'draft',
                    'reported_by' => $actor->id,
                    'reported_at' => now(),
                ]);
                $action = 'create';
                $old = null;
            }

            AuditLogger::record($action, $record,
                old: $old ?? [],
                new: $fields + ['version' => $record->version, 'doc_type' => $docType, 'reported_by' => $actor->name],
                module: 'procedures', pageKey: $pageKey,
                reason: "{$docType} dictated (v{$record->version}) for {$item->procedure?->name}");

            return $record;
        });
    }

    /** Submit for approval — draft → final; only the dictating author. */
    public function finalize(ProcedureRecord $record, User $actor, string $pageKey = 'B4.8'): ProcedureRecord
    {
        return DB::transaction(function () use ($record, $actor, $pageKey) {
            // Lock order: item row first, then record — every writer
            // takes them in the same sequence (no deadlock, V-9).
            $item = ProcedureOrderItem::whereKey($record->procedure_order_item_id)->lockForUpdate()->firstOrFail();
            $record = ProcedureRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();

            if ($record->reported_by !== $actor->id) {
                throw ValidationException::withMessages([
                    'record' => "Only {$record->reportedBy?->name} (who dictated it) can submit this record.",
                ]);
            }
            if (! $record->isDraft()) {
                throw ValidationException::withMessages([
                    'record' => "This record is {$record->status} — nothing to submit.",
                ]);
            }
            if (($record->outcome ?? '') === '') {
                throw ValidationException::withMessages([
                    'outcome' => 'An outcome is required before submitting for approval.',
                ]);
            }

            $record->update(['status' => 'final']);

            $itemOld = $item->status;
            if ($itemOld === 'done') {
                $item->update(['status' => 'documented']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'done'], new: ['status' => 'documented'],
                    module: 'procedures', pageKey: $pageKey,
                    reason: "{$record->doc_type} v{$record->version} submitted by {$actor->name}");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $record,
                old: ['status' => 'draft'], new: ['status' => 'final'],
                module: 'procedures', pageKey: $pageKey,
                reason: "{$record->doc_type} v{$record->version} submitted for approval");

            return $record;
        });
    }

    /** Second signature — the approver cannot be the recorder (Z-4),
     *  unless the role holds the B4.8S self-approval override. The
     *  item closes (`approved`) only when every required document is
     *  approved — op note always; anaesthesia chart under deep
     *  anaesthesia. */
    public function approve(ProcedureRecord $record, User $actor, string $pageKey = 'B4.8'): ProcedureRecord
    {
        // reported_by is immutable per version — the SoD check never
        // races, so it stays outside the lock.
        if ($record->reported_by === $actor->id
            && ! $actor->hasPermission('B4.8S', 'approve')) {
            throw ValidationException::withMessages([
                'record' => 'The clinician who dictated a record cannot approve it — a second signature is required.',
            ]);
        }
        $selfApproved = $record->reported_by === $actor->id;

        return DB::transaction(function () use ($record, $actor, $pageKey, $selfApproved) {
            $item = ProcedureOrderItem::whereKey($record->procedure_order_item_id)->lockForUpdate()->firstOrFail();
            $record = ProcedureRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (! $record->isFinal() || $record->isApproved()) {
                throw ValidationException::withMessages([
                    'record' => 'This record can no longer be approved — refresh the queue.',
                ]);
            }

            $record->update([
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            // Documents-complete gate — the item is `approved` only
            // when every required document kind is signed.
            $pending = collect($item->requiredDocTypes())->contains(function ($doc) use ($item) {
                $r = $item->currentRecord($doc);

                return ! ($r && $r->isApproved());
            });

            $itemOld = $item->status;
            if (! $pending && $itemOld === 'documented') {
                $item->update(['status' => 'approved']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'documented'], new: ['status' => 'approved'],
                    module: 'procedures', pageKey: $pageKey,
                    reason: "All required records approved — {$record->doc_type} v{$record->version} by {$actor->name}");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $record,
                old: ['approved_at' => null],
                new: ['approved_at' => now()->toIso8601String(), 'approved_by' => $actor->name],
                module: 'procedures', pageKey: $pageKey,
                reason: "{$record->doc_type} approved".($selfApproved ? ' (self — B4.8S override)' : ''));

            return $record;
        });
    }

    /** Bounce a submitted record back to the dictator's desk. */
    public function reject(ProcedureRecord $record, string $reason, User $actor, string $pageKey = 'B4.8'): ProcedureRecord
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($record, $reason, $actor, $pageKey) {
            $item = ProcedureOrderItem::whereKey($record->procedure_order_item_id)->lockForUpdate()->firstOrFail();
            $record = ProcedureRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (! $record->isFinal() || $record->isApproved()) {
                throw ValidationException::withMessages([
                    'record' => "This record is {$record->status} — nothing awaiting approval to reject.",
                ]);
            }

            $record->update(['status' => 'draft', 'rejected_reason' => $reason]);

            // Back to `done` when no other document is still submitted.
            $stillSubmitted = $item->records()
                ->where('status', 'final')->whereNull('approved_at')->exists();
            $itemOld = $item->status;
            if ($itemOld === 'documented' && ! $stillSubmitted) {
                $item->update(['status' => 'done']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'documented'], new: ['status' => 'done'],
                    module: 'procedures', pageKey: $pageKey,
                    reason: "{$record->doc_type} rejected — back to write-up");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $record,
                old: ['status' => 'final'],
                new: ['status' => 'draft', 'rejected_reason' => $reason],
                module: 'procedures', pageKey: $pageKey,
                reason: "{$record->doc_type} v{$record->version} rejected: {$reason}");

            return $record;
        });
    }

    /** Post-approval correction — the approved version is preserved
     *  as `amended`; a fresh draft re-runs the finalize→approve chain. */
    public function amend(ProcedureRecord $record, string $reason, User $actor, string $pageKey = 'B4.8'): ProcedureRecord
    {
        if (! $record->isApproved()) {
            throw ValidationException::withMessages([
                'record' => $record->isDraft()
                    ? 'A draft is revised from the record desk, not amended.'
                    : 'Only an approved record can be amended.',
            ]);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'An amendment reason is required (C-5).']);
        }

        return DB::transaction(function () use ($record, $reason, $actor, $pageKey) {
            // Lock order: item row first, then record (same as approve).
            $item = ProcedureOrderItem::whereKey($record->procedure_order_item_id)->lockForUpdate()->firstOrFail();
            $amended = ProcedureRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (! $amended->isApproved()) {
                throw ValidationException::withMessages([
                    'record' => 'This record can no longer be amended — refresh the queue.',
                ]);
            }

            $amended->update(['status' => 'amended']);

            $new = ProcedureRecord::create([
                'procedure_order_item_id' => $item->id,
                'doc_type' => $amended->doc_type,
                // Version computed under the item lock; the unique
                // index on (item, doc_type, version) is the backstop.
                'version' => $item->currentRecord($amended->doc_type)->version + 1,
                'amends_id' => $amended->id,
                'amendment_reason' => $reason,
                'status' => 'draft',
                'technique' => $amended->technique,
                'findings' => $amended->findings,
                'outcome' => $amended->outcome,
                'complications' => $amended->complications,
                'reported_by' => $actor->id,
                'reported_at' => now(),
                'notes' => $amended->notes,
            ]);

            // The item reopens — a corrected document is in flight
            // awaiting its own approval (C-5).
            if ($item->status === 'approved') {
                $item->update(['status' => 'documented']);
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $amended,
                old: ['status' => 'final'],
                new: ['status' => 'amended', 'amended_by_version' => $new->version],
                module: 'procedures', pageKey: $pageKey,
                reason: "Amended → v{$new->version}: {$reason}");

            AuditLogger::record('create', $new,
                new: [
                    'version' => $new->version,
                    'doc_type' => $amended->doc_type,
                    'amends' => $amended->id,
                    'amendment_reason' => $reason,
                    'reported_by' => $actor->name,
                ],
                module: 'procedures', pageKey: $pageKey,
                reason: "Amendment v{$new->version} ({$amended->doc_type}) for {$item->procedure?->name}");

            return $new;
        });
    }

    protected function clean(?string $value, int $max = 10000): ?string
    {
        $v = trim((string) $value);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
