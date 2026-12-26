<?php

namespace App\Services;

use App\Models\ImagingContrastChecklist;
use App\Models\ImagingOrderItem;
use App\Models\ImagingReport;
use App\Models\ImagingRoom;
use App\Models\User;
use App\Support\ImagingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B7.1–B7.3 — the radiology pipeline's write paths, all audited
 *  under module `radiology` with the acting page's key:
 *
 *   schedule    — the desk books a slot: ordered → scheduled (a
 *                 booked line belongs to radiology — B5.8 cancel
 *                 already refuses past `ordered`). Scheduling again
 *                 while `scheduled` is a reschedule (old/new times
 *                 audited).
 *   unschedule  — the desk drops a booked slot: scheduled → ordered.
 *   perform     — the radiographer runs the study: scheduled (or
 *                 ordered — consult requests and walk-ins go
 *                 straight through) → performed, stamping
 *                 performed_by/at + the perform note (C-9).
 *   enter       — the radiologist's dictation save. Creates the v1
 *                 draft, or rewrites the author's own draft in place
 *                 (record ownership — the audit carries the replaced
 *                 sections, U-1). Item stays `performed` while the
 *                 report is a draft.
 *   finalize    — submit for approval: draft → final, item →
 *                 reported. Only the dictating author can finalize
 *                 their own report.
 *   approve     — second signature: refuses the reporter's own work
 *                 (Z-4 SoD) unless the role holds the B7.3S
 *                 self-approval override. final → approved_at;
 *                 item → approved. The approved version is the only
 *                 one the chart and print ever see.
 *   reject      — the approver bounces a final report: → draft with
 *                 a mandatory rejected_reason; item → performed for
 *                 re-dictation.
 *   amend       — post-approval correction (C-5): the approved
 *                 version is marked `amended` (body preserved, never
 *                 edited), a fresh draft version carries the reason +
 *                 amends_id and re-enters the finalize → approve
 *                 chain. */
class ImagingReportService
{
    public function __construct(protected ChargeService $charges) {}

    /** Book (or re-book) the study's slot, optionally on a room. */
    public function schedule(ImagingOrderItem $item, string $when, User $actor, ?int $roomId = null, string $pageKey = 'B7.2'): ImagingOrderItem
    {
        ImagingScope::assertDesk($actor, $item, $pageKey);
        $at = $this->parseWhen($when);
        $room = $roomId ? ImagingRoom::find($roomId) : null;
        if ($roomId && ! $room) {
            throw ValidationException::withMessages(['room_id' => 'That room does not exist here.']);
        }
        if ($room && ! $room->accepts($item->test?->imaging_modality_id)) {
            throw ValidationException::withMessages([
                'room_id' => "{$room->name} hosts {$room->modality?->name} studies, not {$item->test?->modality?->name}.",
            ]);
        }

        // B5.8↔B9 — the imaging bill must exist before the gate can
        // hold the booking; billing runs in its own transaction so an
        // unbilled (legacy) order leaves a payable invoice behind
        // when the gate refuses below.
        if ($order = $item->order) {
            $this->charges->billImagingOrder($order->fresh(), $actor);
        }

        return DB::transaction(function () use ($item, $at, $actor, $pageKey, $room) {
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['ordered', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'item' => "This study is {$item->status} — only a pending or booked study can be scheduled.",
                ]);
            }

            // Pay-before-imaging — the desk can't commit machine time
            // to an unsettled patient-papered bill (same gate as the
            // lab's collect).
            if ($order = $item->order) {
                $this->charges->assertImagingBillSettled($order);
            }

            if ($room) {
                $this->assertRoomFree($room, $item, $at);
            }

            $old = [
                'status' => $item->status,
                'scheduled_for' => $item->scheduled_for?->toIso8601String(),
                'room' => $item->room?->name,
            ];
            $reschedule = $item->status === 'scheduled';
            $item->update([
                'status' => 'scheduled',
                'scheduled_for' => $at,
                'scheduled_by' => $actor->id,
                'imaging_room_id' => $room?->id,
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['status' => 'scheduled', 'scheduled_for' => $at->toIso8601String(), 'room' => $room?->name],
                module: 'radiology', pageKey: $pageKey,
                reason: ($reschedule ? 'Rescheduled' : 'Scheduled')." {$item->test?->name} → {$at->toIso8601String()}"
                    .($room ? " in {$room->name}" : ''));

            return $item;
        });
    }

    /** Drop a booked slot — back to the unscheduled lane. */
    public function unschedule(ImagingOrderItem $item, User $actor, ?string $reason, string $pageKey = 'B7.2'): ImagingOrderItem
    {
        ImagingScope::assertDesk($actor, $item, $pageKey);

        return DB::transaction(function () use ($item, $actor, $reason, $pageKey) {
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'item' => "This study is {$item->status} — nothing booked to drop.",
                ]);
            }

            $old = ['status' => 'scheduled', 'scheduled_for' => $item->scheduled_for?->toIso8601String()];
            $item->update([
                'status' => 'ordered',
                'scheduled_for' => null,
                'scheduled_by' => null,
                'imaging_room_id' => null,
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old, new: ['status' => 'ordered'],
                module: 'radiology', pageKey: $pageKey,
                reason: "Slot dropped for {$item->test?->name}".($reason ? ": {$reason}" : ''));

            return $item;
        });
    }

    /** The radiographer runs the study — booked or straight off the
     *  consult order. A contrast study refuses to start without its
     *  completed pre-checklist (C-2 hardening). */
    public function perform(ImagingOrderItem $item, ?string $note, User $actor, string $pageKey = 'B7.2'): ImagingOrderItem
    {
        ImagingScope::assertDesk($actor, $item, $pageKey);

        // B5.8↔B9 — an unbooked perform skips the booking lane, so
        // the bill check lives here too; billing runs in its own
        // transaction so an unbilled (legacy) order leaves a payable
        // invoice behind when the gate refuses below.
        if ($order = $item->order) {
            $this->charges->billImagingOrder($order->fresh(), $actor);
        }

        return DB::transaction(function () use ($item, $note, $actor, $pageKey) {
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['ordered', 'scheduled'], true)) {
                throw ValidationException::withMessages([
                    'item' => "This study is {$item->status} — only a pending or booked study can be performed.",
                ]);
            }

            // Pay-before-imaging — the absolute hard stop: the study
            // can't run while a patient-papered bill is unsettled.
            if ($order = $item->order) {
                $this->charges->assertImagingBillSettled($order);
            }

            if ($item->test?->uses_contrast && ! $item->contrastChecklist?->isComplete()) {
                throw ValidationException::withMessages([
                    'checklist' => 'Contrast study — complete the pre-checklist (allergy, renal function, consent) before performing.',
                ]);
            }

            $old = ['status' => $item->status];
            $item->update([
                'status' => 'performed',
                'scheduled_for' => $item->scheduled_for ?? now(),
                'scheduled_by' => $item->scheduled_by ?? $actor->id,
                'performed_by' => $actor->id,
                'performed_at' => now(),
                'perform_note' => $note ? trim($note) : null,
            ]);
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['status' => 'performed', 'performed_by' => $actor->name],
                module: 'radiology', pageKey: $pageKey,
                reason: "Performed {$item->test?->name}");

            return $item;
        });
    }

    /** Dictation save — creates the draft or rewrites the author's own. */
    public function enter(ImagingOrderItem $item, array $data, User $actor, string $pageKey = 'B7.3'): ImagingReport
    {
        return DB::transaction(function () use ($item, $data, $actor, $pageKey) {
            // V-9 — serialize report writes on the order line: a second
            // writer blocks here, then sees the committed state below.
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! in_array($item->status, ['performed', 'reported'], true)) {
                throw ValidationException::withMessages([
                    'report' => "This study is {$item->status} — only a performed study can be reported.",
                ]);
            }

            $report = $item->currentReport();
            if ($report && ! $report->isDraft()) {
                throw ValidationException::withMessages([
                    'report' => 'This report is already submitted — corrections go through Amend.',
                ]);
            }
            if ($report && $report->reported_by !== $actor->id) {
                throw ValidationException::withMessages([
                    'report' => "Only {$report->reportedBy?->name} (who dictated it) can revise this draft.",
                ]);
            }

            $fields = [
                'technique' => $this->clean($data['technique'] ?? null),
                'findings' => $this->clean($data['findings'] ?? null),
                'impression' => $this->clean($data['impression'] ?? null),
                'notes' => $this->clean($data['notes'] ?? null, 500),
            ];
            if (($fields['findings'] ?? '') === '' && ($fields['impression'] ?? '') === '') {
                throw ValidationException::withMessages([
                    'findings' => 'Enter findings or an impression — an empty report is not a report.',
                ]);
            }

            if ($report) {
                // Author's own draft — rewrite in place; audit the
                // replaced sections (U-1).
                $old = [
                    'technique' => $report->technique,
                    'findings' => $report->findings,
                    'impression' => $report->impression,
                    'notes' => $report->notes,
                ];
                $report->update($fields + ['rejected_reason' => null]);
                $action = 'update';
            } else {
                $report = ImagingReport::create($fields + [
                    'imaging_order_item_id' => $item->id,
                    'version' => 1,
                    'status' => 'draft',
                    'reported_by' => $actor->id,
                    'reported_at' => now(),
                ]);
                $action = 'create';
                $old = null;
            }

            AuditLogger::record($action, $report,
                old: $old ?? [],
                new: $fields + ['version' => $report->version, 'reported_by' => $actor->name],
                module: 'radiology', pageKey: $pageKey,
                reason: "Report dictated (v{$report->version}) for {$item->test?->name}");

            return $report;
        });
    }

    /** Submit for approval — draft → final; only the dictating author. */
    public function finalize(ImagingReport $report, User $actor, string $pageKey = 'B7.3'): ImagingReport
    {
        return DB::transaction(function () use ($report, $actor, $pageKey) {
            // Lock order: item row first, then report — every writer
            // takes them in the same sequence (no deadlock, V-9).
            $item = ImagingOrderItem::whereKey($report->imaging_order_item_id)->lockForUpdate()->firstOrFail();
            $report = ImagingReport::whereKey($report->id)->lockForUpdate()->firstOrFail();

            if ($report->reported_by !== $actor->id) {
                throw ValidationException::withMessages([
                    'report' => "Only {$report->reportedBy?->name} (who dictated it) can submit this report.",
                ]);
            }
            if (! $report->isDraft()) {
                throw ValidationException::withMessages([
                    'report' => "This report is {$report->status} — nothing to submit.",
                ]);
            }
            if (($report->impression ?? '') === '') {
                throw ValidationException::withMessages([
                    'impression' => 'An impression is required before submitting for approval.',
                ]);
            }

            $report->update(['status' => 'final']);

            $itemOld = $item->status;
            if ($itemOld === 'performed') {
                $item->update(['status' => 'reported']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'performed'], new: ['status' => 'reported'],
                    module: 'radiology', pageKey: $pageKey,
                    reason: "Report submitted (v{$report->version}) by {$actor->name}");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $report,
                old: ['status' => 'draft'], new: ['status' => 'final'],
                module: 'radiology', pageKey: $pageKey,
                reason: "Report v{$report->version} submitted for approval");

            return $report;
        });
    }

    /** Second signature — the approver cannot be the reporter (Z-4),
     *  unless the role holds the B7.3S self-approval override. */
    public function approve(ImagingReport $report, User $actor, string $pageKey = 'B7.3'): ImagingReport
    {
        // reported_by is immutable per version — the SoD check never
        // races, so it stays outside the lock.
        if ($report->reported_by === $actor->id
            && ! $actor->hasPermission('B7.3S', 'approve')) {
            throw ValidationException::withMessages([
                'report' => 'The radiologist who dictated a report cannot approve it — a second signature is required.',
            ]);
        }
        $selfApproved = $report->reported_by === $actor->id;

        return DB::transaction(function () use ($report, $actor, $pageKey, $selfApproved) {
            $item = ImagingOrderItem::whereKey($report->imaging_order_item_id)->lockForUpdate()->firstOrFail();
            $report = ImagingReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
            if (! $report->isFinal() || $report->isApproved()) {
                throw ValidationException::withMessages([
                    'report' => 'This report can no longer be approved — refresh the queue.',
                ]);
            }

            $report->update([
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $itemOld = $item->status;
            if ($itemOld === 'reported') {
                $item->update(['status' => 'approved']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'reported'], new: ['status' => 'approved'],
                    module: 'radiology', pageKey: $pageKey,
                    reason: "Report approved (v{$report->version}) by {$actor->name}");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $report,
                old: ['approved_at' => null],
                new: ['approved_at' => now()->toIso8601String(), 'approved_by' => $actor->name],
                module: 'radiology', pageKey: $pageKey,
                reason: 'Report approved'.($selfApproved ? ' (self — B7.3S override)' : ''));

            return $report;
        });
    }

    /** Bounce a submitted report back to the dictator's desk. */
    public function reject(ImagingReport $report, string $reason, User $actor, string $pageKey = 'B7.3'): ImagingReport
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($report, $reason, $actor, $pageKey) {
            $item = ImagingOrderItem::whereKey($report->imaging_order_item_id)->lockForUpdate()->firstOrFail();
            $report = ImagingReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
            if (! $report->isFinal() || $report->isApproved()) {
                throw ValidationException::withMessages([
                    'report' => "This report is {$report->status} — nothing awaiting approval to reject.",
                ]);
            }

            $report->update(['status' => 'draft', 'rejected_reason' => $reason]);

            $itemOld = $item->status;
            if ($itemOld === 'reported') {
                $item->update(['status' => 'performed']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'reported'], new: ['status' => 'performed'],
                    module: 'radiology', pageKey: $pageKey,
                    reason: "Report rejected — back to dictation");
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $report,
                old: ['status' => 'final'],
                new: ['status' => 'draft', 'rejected_reason' => $reason],
                module: 'radiology', pageKey: $pageKey,
                reason: "Report v{$report->version} rejected: {$reason}");

            return $report;
        });
    }

    /** Post-approval correction — the approved version is preserved
     *  as `amended`; a fresh draft re-runs the finalize→approve chain. */
    public function amend(ImagingReport $report, string $reason, User $actor, string $pageKey = 'B7.3'): ImagingReport
    {
        if (! $report->isApproved()) {
            throw ValidationException::withMessages([
                'report' => $report->isDraft()
                    ? 'A draft is revised from the report desk, not amended.'
                    : 'Only an approved report can be amended.',
            ]);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'An amendment reason is required (C-5).']);
        }

        return DB::transaction(function () use ($report, $reason, $actor, $pageKey) {
            // Lock order: item row first, then report (same as approve).
            $item = ImagingOrderItem::whereKey($report->imaging_order_item_id)->lockForUpdate()->firstOrFail();
            $amended = ImagingReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
            if (! $amended->isApproved()) {
                throw ValidationException::withMessages([
                    'report' => 'This report can no longer be amended — refresh the queue.',
                ]);
            }

            $amended->update(['status' => 'amended']);

            $new = ImagingReport::create([
                'imaging_order_item_id' => $item->id,
                // Version computed under the item lock; the unique index
                // on (imaging_order_item_id, version) is the backstop.
                'version' => $item->currentReport()->version + 1,
                'amends_id' => $amended->id,
                'amendment_reason' => $reason,
                'status' => 'draft',
                'technique' => $amended->technique,
                'findings' => $amended->findings,
                'impression' => $amended->impression,
                'reported_by' => $actor->id,
                'reported_at' => now(),
                'notes' => $amended->notes,
            ]);

            // The item reopens to `reported` — a corrected report is
            // in flight awaiting its own approval (C-5).
            if ($item->status === 'approved') {
                $item->update(['status' => 'reported']);
            }
            $item->order?->syncFromItems($actor, $pageKey);

            AuditLogger::record('update', $amended,
                old: ['status' => 'final'],
                new: ['status' => 'amended', 'amended_by_version' => $new->version],
                module: 'radiology', pageKey: $pageKey,
                reason: "Amended → v{$new->version}: {$reason}");

            AuditLogger::record('create', $new,
                new: [
                    'version' => $new->version,
                    'amends' => $amended->id,
                    'amendment_reason' => $reason,
                    'reported_by' => $actor->name,
                ],
                module: 'radiology', pageKey: $pageKey,
                reason: "Amendment v{$new->version} for {$item->test?->name}");

            return $new;
        });
    }

    /** Record (or refresh) the contrast pre-checklist on a contrast
     *  study — desk verb, audited; the completed gates are what
     *  `perform` checks. */
    public function completeChecklist(ImagingOrderItem $item, array $data, User $actor, string $pageKey = 'B7.2'): ImagingContrastChecklist
    {
        ImagingScope::assertDesk($actor, $item, $pageKey);

        if (! $item->test?->uses_contrast) {
            throw ValidationException::withMessages([
                'item' => 'This study does not use contrast — no checklist needed.',
            ]);
        }
        if (! in_array($item->status, ['ordered', 'scheduled'], true)) {
            throw ValidationException::withMessages([
                'item' => "This study is {$item->status} — the checklist closes before performing.",
            ]);
        }

        return DB::transaction(function () use ($item, $data, $actor, $pageKey) {
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $checklist = $item->contrastChecklist()->firstOrNew([
                'imaging_order_item_id' => $item->id,
            ]);
            $old = $checklist->exists
                ? $checklist->only(['allergy_checked', 'renal_function_checked', 'consent_obtained', 'contrast_agent_id', 'dose'])
                : null;

            // A7.5 — the administered agent + dose: the form sends a
            // pick (defaulted from the study's catalogue agent); a
            // brand-new checklist with no pick falls back to the
            // catalogue default too.
            $agentId = array_key_exists('contrast_agent_id', $data)
                ? $data['contrast_agent_id']
                : ($checklist->contrast_agent_id ?? $item->test?->contrast_agent_id);

            $checklist->fill([
                'contrast_agent_id' => $agentId ?: null,
                'dose' => isset($data['dose']) ? mb_substr(trim((string) $data['dose']), 0, 60) : $checklist->dose,
                'allergy_checked' => (bool) ($data['allergy_checked'] ?? false),
                'renal_function_checked' => (bool) ($data['renal_function_checked'] ?? false),
                'consent_obtained' => (bool) ($data['consent_obtained'] ?? false),
                'notes' => isset($data['notes']) ? mb_substr(trim((string) $data['notes']), 0, 500) : null,
            ]);
            $checklist->completed_at = $checklist->isComplete() ? ($checklist->completed_at ?? now()) : null;
            $checklist->completed_by = $checklist->isComplete() ? ($checklist->completed_by ?? $actor->id) : null;
            $checklist->save();

            AuditLogger::record($checklist->wasRecentlyCreated ? 'create' : 'update', $checklist,
                old: $old ?? [],
                new: $checklist->only(['allergy_checked', 'renal_function_checked', 'consent_obtained', 'contrast_agent_id', 'dose', 'completed_at']),
                module: 'radiology', pageKey: $pageKey,
                reason: 'Contrast pre-checklist — '.$item->test?->name
                    .($checklist->isComplete() ? ' (complete)' : ' (partial)'));

            return $checklist;
        });
    }

    /** B7.4's other half — link a PACS study to the order line. Written
     *  by the `pacs`-scope integration endpoint or the manual link
     *  action; relinking rewrites uid+url with the old values audited. */
    public function linkPacs(ImagingOrderItem $item, string $studyUid, ?string $url, ?User $actor, string $provenance, string $pageKey = 'B7.4'): ImagingOrderItem
    {
        $studyUid = trim($studyUid);
        if ($studyUid === '') {
            throw ValidationException::withMessages(['study_uid' => 'A study instance UID is required.']);
        }
        if ($item->status === 'cancelled') {
            throw ValidationException::withMessages(['item' => 'A cancelled study cannot take a PACS link.']);
        }

        return DB::transaction(function () use ($item, $studyUid, $url, $actor, $provenance, $pageKey) {
            $item = ImagingOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $old = ['study_uid' => $item->pacs_study_uid, 'url' => $item->pacs_url];

            $item->update([
                'pacs_study_uid' => mb_substr($studyUid, 0, 128),
                'pacs_url' => $url ? mb_substr(trim($url), 0, 500) : null,
                'pacs_linked_at' => now(),
            ]);

            AuditLogger::record('update', $item,
                old: $old,
                new: ['study_uid' => $item->pacs_study_uid, 'url' => $item->pacs_url],
                module: 'radiology', pageKey: $pageKey,
                reason: "PACS link via {$provenance}",
                user: $actor);

            return $item;
        });
    }

    /** No second booking may overlap the room's slot window. */
    private function assertRoomFree(ImagingRoom $room, ImagingOrderItem $item, \Carbon\CarbonInterface $at): void
    {
        $minutes = max(1, (int) ($item->test?->duration_minutes ?? 30));
        $end = $at->copy()->addMinutes($minutes);

        $clash = ImagingOrderItem::query()
            ->where('imaging_room_id', $room->id)
            ->whereKeyNot($item->id)
            ->whereIn('status', ['scheduled', 'performed'])
            ->whereNotNull('scheduled_for')
            ->with('test:id,duration_minutes')
            ->get()
            ->first(function (ImagingOrderItem $other) use ($at, $end) {
                $oStart = $other->scheduled_for;
                $oEnd = $oStart->copy()->addMinutes(max(1, (int) ($other->test?->duration_minutes ?? 30)));

                return $oStart < $end && $at < $oEnd;   // half-open overlap
            });

        if ($clash) {
            throw ValidationException::withMessages([
                'room_id' => "{$room->name} is booked {$clash->scheduled_for?->format('d/m H:i')} — pick another slot or room.",
            ]);
        }
    }

    private function parseWhen(string $when): \Carbon\CarbonInterface
    {
        try {
            return \Carbon\Carbon::parse($when);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['scheduled_for' => 'Not a recognisable date/time.']);
        }
    }

    private function clean(?string $text, int $max = 10000): ?string
    {
        $t = $text === null ? null : trim(mb_substr($text, 0, $max));

        return $t === '' ? null : $t;
    }
}
