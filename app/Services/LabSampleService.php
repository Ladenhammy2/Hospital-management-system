<?php

namespace App\Services;

use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabSample;
use App\Models\NumberSequence;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B6.2–B6.4 — the tube's write paths, all audited under their own
 *  page keys:
 *   collect — mints the LAB- accession (D-10, in-transaction row lock),
 *             stamps the phlebotomist, flips covered items to
 *             `collected`. One draw = items sharing one specimen type
 *             (two tubes = two collects).
 *   receive — accession accepted at the bench; stamps the receiver,
 *             items → `received` (the TAT clock stops here).
 *   reject  — the A6.16 reason is mandatory; the tube dies but its
 *             items roll back to `ordered` for a fresh draw.
 *  Every covered item's status moves with the tube — the order side
 *  and the bench never disagree. */
class LabSampleService
{
    public function __construct(protected ChargeService $charges) {}

    /** Draw one tube covering the picked items. */
    public function collect(LabOrder $order, array $itemIds, User $actor, array $data, string $pageKey = 'B6.2'): LabSample
    {
        if (! $order->isOpen()) {
            throw ValidationException::withMessages([
                'collect' => "This order is {$order->status} — nothing to collect.",
            ]);
        }

        $items = $order->items()->whereIn('id', $itemIds)->get();
        if ($items->isEmpty() || $items->count() !== count($itemIds)) {
            throw ValidationException::withMessages(['collect' => 'Some picked tests are not on this order.']);
        }
        // §3.2 phase-2 — section scoping: the draw covers every picked
        // item, so one out-of-section test refuses the whole pick
        // (audited-denied, outside the tx).
        \App\Support\LabScope::assertDeskItems($actor, $items, $pageKey);
        if ($items->contains(fn ($i) => ! $i->isOrdered())) {
            throw ValidationException::withMessages([
                'collect' => 'A picked test is already moving through the lab — refresh the list.',
            ]);
        }

        // One tube, one specimen type — a mixed draw is two samples.
        $specimens = $items->map(fn ($i) => $i->test?->specimen_type_id)->unique();
        if ($specimens->count() > 1) {
            throw ValidationException::withMessages([
                'collect' => 'These tests need different specimens — collect them in separate tubes.',
            ]);
        }

        // Tube defaults to the tests' shared default container.
        $containerId = $data['container_id'] ?? null;
        if (! $containerId) {
            $containers = $items->map(fn ($i) => $i->test?->default_container_id)->unique();
            $containerId = $containers->count() === 1 ? $containers->first() : null;
        }

        // B5.7↔B9 — the lab bill must exist before the gate can hold
        // the draw; billing runs in its own transaction so an
        // unbilled (legacy) order leaves a payable invoice behind
        // when the gate refuses below.
        $this->charges->billLabOrder($order->fresh(), $actor);

        return DB::transaction(function () use ($order, $items, $actor, $data, $specimens, $containerId, $pageKey) {
            // V-9 — serialize draws on the item rows: a second collector
            // blocks here, then fails the moved-item check below.
            $locked = LabOrderItem::where('lab_order_id', $order->id)
                ->whereIn('id', $items->pluck('id'))->orderBy('id')->lockForUpdate()->get();
            if ($locked->count() !== $items->count()
                || $locked->contains(fn ($i) => ! $i->isOrdered())) {
                throw ValidationException::withMessages([
                    'collect' => 'A picked test is already moving through the lab — refresh the list.',
                ]);
            }
            $items = $locked;

            // Pay-before-collect — the patient settles the lab bill
            // at Payments first; only then does a tube leave the
            // tray (same gate as dispensing's assertRxBillSettled).
            $this->charges->assertLabBillSettled($order);

            $sample = LabSample::create([
                'accession_number' => NumberSequence::next($order->company_id, 'LAB'),
                'lab_order_id' => $order->id,
                'specimen_type_id' => $specimens->first(),
                'container_id' => $containerId,
                'collection_method_id' => $data['collection_method_id'] ?? null,
                'status' => 'collected',
                'collected_by' => $actor->id,
                'collected_at' => now(),
            ]);

            $names = [];
            foreach ($items as $item) {
                $sample->items()->attach($item->id);
                $item->update(['status' => 'collected']);
                // S-12 — restricted names stay out of audit free-text.
                $names[] = \App\Support\RestrictedLab::auditName($item->test);

                AuditLogger::record('update', $item,
                    old: ['status' => 'ordered'], new: ['status' => 'collected'],
                    module: 'laboratory', pageKey: $pageKey,
                    reason: "Collected on {$sample->accession_number}");
            }

            AuditLogger::record('create', $sample,
                new: [
                    'accession_number' => $sample->accession_number,
                    'specimen' => $sample->specimenType?->name,
                    'container' => $sample->container?->name,
                    'method' => $sample->collectionMethod?->name,
                    'tests' => $names,
                    'collected_by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "{$sample->accession_number} drawn for order #{$order->id}");

            $order->syncFromItems($actor, $pageKey);

            return $sample;
        });
    }

    /** The tube lands at the bench — stamps receiver, items → received. */
    public function receive(LabSample $sample, User $actor, string $pageKey = 'B6.3'): LabSample
    {
        // §3.2 phase-2 — receiving the tube is bench work on every
        // covered item's section.
        \App\Support\LabScope::assertDeskItems($actor, $sample->items()->with('test')->get(), $pageKey);

        return DB::transaction(function () use ($sample, $actor, $pageKey) {
            // V-9 — lock the tube row, then decide on fresh state.
            $sample = LabSample::whereKey($sample->id)->lockForUpdate()->firstOrFail();
            if (! $sample->isCollected()) {
                throw ValidationException::withMessages([
                    'accession_number' => "Sample {$sample->accession_number} is {$sample->status} — it can't be received.",
                ]);
            }

            $sample->update([
                'status' => 'received',
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            foreach ($sample->items()->where('status', 'collected')->get() as $item) {
                $item->update(['status' => 'received']);
                AuditLogger::record('update', $item,
                    old: ['status' => 'collected'], new: ['status' => 'received'],
                    module: 'laboratory', pageKey: $pageKey,
                    reason: "Received on {$sample->accession_number}");
            }

            AuditLogger::record('update', $sample,
                old: ['status' => 'collected'],
                new: ['status' => 'received', 'received_by' => $actor->name],
                module: 'laboratory', pageKey: $pageKey,
                reason: "{$sample->accession_number} accepted at the bench");

            $sample->order?->syncFromItems($actor, $pageKey);

            return $sample;
        });
    }

    /** Refuse the tube — the reason is mandatory (A6.16); covered items
     *  roll back to `ordered` so phlebotomy draws a fresh one. */
    public function reject(LabSample $sample, int $reasonId, ?string $note, User $actor, string $pageKey = 'B6.4'): LabSample
    {
        return DB::transaction(function () use ($sample, $reasonId, $note, $actor, $pageKey) {
            // V-9 — lock the tube row, then decide on fresh state.
            $sample = LabSample::whereKey($sample->id)->lockForUpdate()->firstOrFail();
            if (! $sample->canReject()) {
                throw ValidationException::withMessages([
                    'reject' => $sample->isRejected()
                        ? "Sample {$sample->accession_number} is already rejected."
                        : "Results are already in progress — this sample can't be rejected now.",
                ]);
            }
            $oldStatus = $sample->status;

            $sample->update([
                'status' => 'rejected',
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason_id' => $reasonId,
                'rejection_note' => $note ? trim($note) : null,
            ]);

            foreach ($sample->items()->whereIn('status', ['collected', 'received'])->get() as $item) {
                $itemOld = $item->status;
                $item->update(['status' => 'ordered']);

                AuditLogger::record('update', $item,
                    old: ['status' => $itemOld],
                    new: ['status' => 'ordered'],
                    module: 'laboratory', pageKey: $pageKey,
                    reason: "Recollect — {$sample->accession_number} rejected ({$sample->rejectionReason?->name})");
            }

            AuditLogger::record('update', $sample,
                old: ['status' => $oldStatus],
                new: [
                    'status' => 'rejected',
                    'reason' => $sample->rejectionReason?->name,
                    'note' => $sample->rejection_note,
                    'rejected_by' => $actor->name,
                ],
                module: 'laboratory', pageKey: $pageKey,
                reason: "{$sample->accession_number} rejected: {$sample->rejectionReason?->name}");

            $sample->order?->syncFromItems($actor, $pageKey);

            return $sample;
        });
    }
}
