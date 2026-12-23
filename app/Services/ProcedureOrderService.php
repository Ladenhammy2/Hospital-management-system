<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.9 — the procedure requisition's write paths, audited under
 *  B5.9. Same contract as the lab/imaging requisitions:
 *    create      — order + procedure lines in one atomic write; each
 *                  line starts `ordered`, the procedure room's pipeline
 *                  (scheduled → in_progress → done) owns the rest.
 *                  `site` names the anatomical spot; `anesthesia` is
 *                  the class the doctor requests.
 *    cancelItem  — a line withdraws only while `ordered`; once
 *                  scheduled it belongs to the procedure room.
 *    cancelOrder — the whole requisition while every line is pending.
 *  A requisition goes straight to `ordered` — no draft/sign step; the
 *  ordering clinician is stamped for C-9. */
class ProcedureOrderService
{
    public function __construct(protected ChargeService $charges) {}

    /** Atomic: one requisition + its procedure lines. The same
     *  procedure at the same site can't repeat on one requisition. */
    public function create(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.9', string $module = 'consultations'): ProcedureOrder
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'procedures' => 'The encounter is closed — orders are final.',
            ]);
        }

        $lines = collect($data['procedures'] ?? []);
        $keys = $lines->map(fn ($p) => ($p['procedure_id'] ?? '').':'.mb_strtolower(trim((string) ($p['site'] ?? ''))));
        if ($keys->filter(fn ($k) => $k !== ':')->isEmpty()) {
            throw ValidationException::withMessages(['procedures' => 'Pick at least one procedure.']);
        }
        if ($keys->count() !== $keys->unique()->count()) {
            throw ValidationException::withMessages(
                ['procedures' => 'The same procedure at the same site can appear only once per order.']
            );
        }

        foreach ($lines as $p) {
            if (! empty($p['diagnosis_id'])
                && ! $encounter->diagnoses()->where('id', $p['diagnosis_id'])->exists()) {
                throw ValidationException::withMessages([
                    'procedures' => "A linked diagnosis doesn't belong to this encounter.",
                ]);
            }
        }

        return DB::transaction(function () use ($encounter, $actor, $data, $lines, $pageKey, $module) {
            $order = ProcedureOrder::create([
                'encounter_id' => $encounter->id,
                'ordered_by' => $actor->id,
                'ordered_at' => now(),
                'priority' => $data['priority'],
                'requested_for' => $data['requested_for'] ?? null,
                'clinical_note' => isset($data['clinical_note']) ? (trim($data['clinical_note']) ?: null) : null,
                // B4.7 — an anonymous walk-in's captured buyer (a
                // registered patient stays null — the file carries it).
                'buyer_first_name' => isset($data['buyer_first_name']) ? (trim($data['buyer_first_name']) ?: null) : null,
                'buyer_middle_name' => isset($data['buyer_middle_name']) ? (trim($data['buyer_middle_name']) ?: null) : null,
                'buyer_last_name' => isset($data['buyer_last_name']) ? (trim($data['buyer_last_name']) ?: null) : null,
                'buyer_age' => $data['buyer_age'] ?? null,
                'buyer_gender_id' => $data['buyer_gender_id'] ?? null,
                'buyer_name' => $data['buyer_name'] ?? null,
            ]);

            $names = [];
            foreach ($lines as $p) {
                $item = $order->items()->create([
                    'procedure_id' => $p['procedure_id'],
                    'site' => isset($p['site']) ? (trim($p['site']) ?: null) : null,
                    'anesthesia' => $p['anesthesia'] ?? null,
                    'diagnosis_id' => $p['diagnosis_id'] ?? null,
                ]);
                $names[] = ($item->procedure?->name ?? "#{$item->procedure_id}")
                    .($item->site ? " ({$item->site})" : '');
            }

            AuditLogger::record('create', $order,
                new: [
                    'priority' => $order->priority,
                    'requested_for' => $order->requested_for?->toDateString(),
                    'procedures' => $names,
                    'clinical_note' => $order->clinical_note,
                ],
                module: $module, pageKey: $pageKey,
                reason: "Procedure order #{$order->id}: ".implode(', ', $names));

            // B5.9↔B9 — the procedure bill posts inside the same
            // transaction (I-4): the patient settles it at Payments,
            // and the room gate holds every procedure until it clears.
            $this->charges->billProcedureOrder($order->fresh(), $actor);

            return $order;
        });
    }

    /** Withdraw one line — only while the room hasn't scheduled it. */
    public function cancelItem(ProcedureOrderItem $item, User $actor, ?string $reason, string $pageKey = 'B5.9'): ProcedureOrderItem
    {
        if (! $item->isOrdered()) {
            throw ValidationException::withMessages([
                'item' => "This procedure is already {$item->status} — only the procedure room can change it now.",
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
                reason: "{$item->procedure?->name} removed from procedure order #{$item->procedure_order_id}");

            // F-3 — reverse this line's charge on the order's bill.
            // The whole order dying here cancels an untouched bill
            // outright; a paid/claimed bill keeps the credit as
            // refundable balance for B9.7.
            $order = $item->order;
            $bill = $order ? $this->charges->procedureBill($order) : null;
            if ($bill && $bill->status !== 'cancelled') {
                if ($order->status === 'cancelled'
                    && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                    $this->charges->cancelInvoice($bill, "Procedure order #{$order->id} cancelled", $actor);
                } else {
                    $this->charges->creditProcedureItem($bill, $item, $actor);
                }
            }

            return $item;
        });
    }

    /** Withdraw the whole requisition — refused the moment any line is
     *  past `ordered` (a slot means the room owns it now). A walk-in
     *  desk cancel passes `requireOpenEncounter: false` — the shell's
     *  closed encounter is consult-side finality, not the desk's. */
    public function cancelOrder(ProcedureOrder $order, User $actor, ?string $reason, string $pageKey = 'B5.9', string $module = 'consultations', bool $requireOpenEncounter = true): ProcedureOrder
    {
        if (! $order->isOrdered()) {
            throw ValidationException::withMessages([
                'order' => "This order is {$order->status} already.",
            ]);
        }
        if (! $order->allItemsPending()) {
            throw ValidationException::withMessages([
                'order' => 'The procedure room has started on this order — call them to stop it.',
            ]);
        }
        if ($requireOpenEncounter && ! $order->encounter?->isOpen()) {
            throw ValidationException::withMessages(['order' => 'The encounter is closed.']);
        }

        return DB::transaction(function () use ($order, $actor, $reason, $pageKey, $module) {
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
                module: $module, pageKey: $pageKey,
                reason: "Procedure order #{$order->id} cancelled");

            // An untouched procedure bill dies with the order; a paid
            // or claimed bill stays — the money path (B9.7 refund /
            // B9.4 claim) owns it, same as a cancelled lab order.
            $bill = $this->charges->procedureBill($order);
            if ($bill && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                $this->charges->cancelInvoice($bill, "Procedure order #{$order->id} cancelled", $actor);
            }

            return $order;
        });
    }
}
