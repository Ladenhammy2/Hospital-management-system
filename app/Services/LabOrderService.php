<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\User;
use App\Support\RestrictedLab;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.7 — the lab requisition's write paths, all audited under B5.7:
 *   create      — order + test lines in one atomic write; each line
 *                 starts `ordered`, the lab pipeline (B6) owns the rest.
 *   cancelItem  — a line can only be withdrawn while `ordered`; past
 *                 collection it belongs to the lab (call them instead).
 *   cancelOrder — the whole requisition while every line is pending.
 *  A requisition goes straight to `ordered` — no draft/sign step; the
 *  ordering clinician is stamped for C-9. */
class LabOrderService
{
    public function __construct(protected ChargeService $charges) {}

    /** Atomic: one requisition + its test lines. Duplicate tests on the
     *  same requisition are blocked at validation and by the table's
     *  unique key — belt and braces. */
    public function create(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.7'): LabOrder
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'tests' => 'The encounter is closed — orders are final.',
            ]);
        }

        $testIds = collect($data['tests'] ?? [])->pluck('lab_test_id')->filter();
        if ($testIds->isEmpty()) {
            throw ValidationException::withMessages(['tests' => 'Pick at least one test.']);
        }
        if ($testIds->count() !== $testIds->unique()->count()) {
            throw ValidationException::withMessages(['tests' => 'A test can appear only once per order.']);
        }

        // The indication link must live on this same encounter.
        foreach ($data['tests'] as $t) {
            if (! empty($t['diagnosis_id'])
                && ! $encounter->diagnoses()->where('id', $t['diagnosis_id'])->exists()) {
                throw ValidationException::withMessages([
                    'tests' => "A linked diagnosis doesn't belong to this encounter.",
                ]);
            }
        }

        return DB::transaction(function () use ($encounter, $actor, $data, $pageKey) {
            $order = LabOrder::create([
                'encounter_id' => $encounter->id,
                'ordered_by' => $actor->id,
                'ordered_at' => now(),
                'priority' => $data['priority'],
                'clinical_note' => isset($data['clinical_note']) ? (trim($data['clinical_note']) ?: null) : null,
            ]);

            $names = [];
            $placed = [];   // lab_test_id → true — the table's unique
                            // (order, test) key: a component picked
                            // directly or by an earlier panel is not
                            // written twice.
            foreach ($data['tests'] as $t) {
                $test = LabTest::find($t['lab_test_id']);

                // A6.3 — a panel isn't performed itself; it expands
                // into its components. Empty panels and nested panels
                // are catalogue defects — refuse the pick.
                if ($test?->is_panel) {
                    if ($test->consent_required && empty($t['consent_obtained'])) {
                        throw ValidationException::withMessages([
                            'tests' => "{$test->name} requires a recorded consent flag (C-11).",
                        ]);
                    }
                    $components = $test->components;
                    if ($components->isEmpty()) {
                        throw ValidationException::withMessages([
                            'tests' => "{$test->name} is a panel with no components — define them in Lab Panels first.",
                        ]);
                    }
                    foreach ($components as $component) {
                        if ($component->is_panel) {
                            throw ValidationException::withMessages([
                                'tests' => "{$test->name} contains another panel ({$component->name}) — panels can't nest.",
                            ]);
                        }
                        if ($component->consent_required && empty($t['consent_obtained'])) {
                            throw ValidationException::withMessages([
                                'tests' => "{$component->name} (in {$test->name}) requires a recorded consent flag (C-11).",
                            ]);
                        }
                        if (isset($placed[$component->id])) {
                            continue;
                        }
                        $item = $order->items()->create([
                            'lab_test_id' => $component->id,
                            'panel_test_id' => $test->id,
                            'diagnosis_id' => $t['diagnosis_id'] ?? null,
                            'consent_obtained' => ! empty($t['consent_obtained']),
                            'consent_note' => ! empty($t['consent_obtained']) && ! empty($t['consent_note'])
                                ? mb_substr(trim((string) $t['consent_note']), 0, 300) : null,
                        ]);
                        $placed[$component->id] = true;
                        $names[] = RestrictedLab::auditName($component);
                    }
                    continue;
                }

                // C-11 — a test configured consent-required cannot be
                // ordered without the recorded flag.
                if ($test?->consent_required && empty($t['consent_obtained'])) {
                    throw ValidationException::withMessages([
                        'tests' => "{$test->name} requires a recorded consent flag (C-11).",
                    ]);
                }

                $item = $order->items()->create([
                    'lab_test_id' => $t['lab_test_id'],
                    'diagnosis_id' => $t['diagnosis_id'] ?? null,
                    'consent_obtained' => ! empty($t['consent_obtained']),
                    'consent_note' => ! empty($t['consent_obtained']) && ! empty($t['consent_note'])
                        ? mb_substr(trim((string) $t['consent_note']), 0, 300) : null,
                ]);
                $placed[$item->lab_test_id] = true;
                // S-12 — restricted names stay out of audit free-text.
                $names[] = RestrictedLab::auditName($item->test);
            }

            AuditLogger::record('create', $order,
                new: [
                    'priority' => $order->priority,
                    'tests' => $names,
                    'clinical_note' => $order->clinical_note,
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: "Lab order #{$order->id}: ".implode(', ', $names));

            // B5.7↔B9 — the lab bill posts inside the same transaction
            // (I-4): the patient settles it at Payments, and the
            // collect gate holds every draw until it clears.
            $this->charges->billLabOrder($order->fresh(), $actor);

            return $order;
        });
    }

    /** Withdraw one line — only while the lab hasn't touched it. */
    public function cancelItem(LabOrderItem $item, User $actor, ?string $reason, string $pageKey = 'B5.7'): LabOrderItem
    {
        if (! $item->isOrdered()) {
            throw ValidationException::withMessages([
                'item' => "This test is already {$item->status} — only the lab can change it now.",
            ]);
        }
        if (! $item->order?->encounter?->isOpen()) {
            throw ValidationException::withMessages(['item' => 'The encounter is closed.']);
        }

        return DB::transaction(function () use ($item, $actor, $reason, $pageKey) {
            $item->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason ? trim($reason) : null,
            ]);

            AuditLogger::record('update', $item,
                old: ['status' => 'ordered'],
                new: ['status' => 'cancelled', 'reason' => $item->cancelled_reason],
                module: 'consultations', pageKey: $pageKey,
                reason: RestrictedLab::auditName($item->test)." removed from lab order #{$item->lab_order_id}");

            $item->order?->syncFromItems($actor, $pageKey);

            // F-3 — reverse this line's charge on the order's bill.
            // The whole order dying here cancels an untouched bill
            // outright; a paid/claimed bill keeps the credit as
            // refundable balance for B9.7.
            $order = $item->order;
            $bill = $order ? $this->charges->labBill($order) : null;
            if ($bill && $bill->status !== 'cancelled') {
                if ($order->status === 'cancelled'
                    && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                    $this->charges->cancelInvoice($bill, "Lab order #{$order->id} cancelled", $actor);
                } else {
                    $this->charges->creditLabItem($bill, $item, $actor);
                }
            }

            return $item;
        });
    }

    /** Withdraw the whole requisition — refused the moment any line is
     *  past `ordered` (collection means the lab owns it now). */
    public function cancelOrder(LabOrder $order, User $actor, ?string $reason, string $pageKey = 'B5.7'): LabOrder
    {
        if (! $order->isOpen()) {
            throw ValidationException::withMessages([
                'order' => "This order is {$order->status} already.",
            ]);
        }
        if (! $order->allItemsPending()) {
            throw ValidationException::withMessages([
                'order' => 'The lab has started on this order — call them to stop it.',
            ]);
        }
        if (! $order->encounter?->isOpen()) {
            throw ValidationException::withMessages(['order' => 'The encounter is closed.']);
        }

        return DB::transaction(function () use ($order, $actor, $reason, $pageKey) {
            foreach ($order->items()->where('status', 'ordered')->get() as $item) {
                $item->update([
                    'status' => 'cancelled',
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => now(),
                    'cancelled_reason' => $reason ? trim($reason) : null,
                ]);
            }

            $order->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason ? trim($reason) : null,
            ]);

            AuditLogger::record('update', $order,
                old: ['status' => 'ordered'],
                new: ['status' => 'cancelled', 'reason' => $order->cancelled_reason],
                module: 'consultations', pageKey: $pageKey,
                reason: "Lab order #{$order->id} cancelled");

            // An untouched lab bill dies with the order; a paid or
            // claimed bill stays — the money path (B9.7 refund /
            // B9.4 claim) owns it, same as a cancelled signed Rx.
            $bill = $this->charges->labBill($order);
            if ($bill && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                $this->charges->cancelInvoice($bill, "Lab order #{$order->id} cancelled", $actor);
            }

            return $order;
        });
    }
}
