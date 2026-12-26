<?php

namespace App\Services;

use App\Models\ContrastAgent;
use App\Models\Encounter;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Patient;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.8 — the imaging requisition's write paths, all audited under
 *  B5.8. Same contract as the lab requisition, plus the safety stamps
 *  radiology needs at protocol time:
 *    create      — order + study lines in one atomic write; each line
 *                  starts `ordered`, the radiology pipeline (B7) owns
 *                  the rest. `uses_contrast` + a contrast/iodine
 *                  allergy → `contrast_flag`; ionizing modality + an
 *                  active pregnancy condition → `pregnancy_flag`.
 *                  Flags warn the radiographer — they are stamps, not
 *                  hard stops (the contrast decision is radiology's).
 *    cancelItem  — a line withdraws only while `ordered`; once
 *                  scheduled it belongs to the radiology desk.
 *    cancelOrder — the whole requisition while every line is pending.
 *  A requisition goes straight to `ordered` — no draft/sign step; the
 *  ordering clinician is stamped for C-9. */
class ImagingOrderService
{
    public function __construct(protected ChargeService $charges) {}

    /** Atomic: one requisition + its study lines. The same study on the
     *  same side can't repeat on one requisition — a left and right
     *  knee X-ray are legitimately two lines, two identical lines are
     *  a slip. */
    public function create(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.8', string $module = 'consultations'): ImagingOrder
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'tests' => 'The encounter is closed — orders are final.',
            ]);
        }

        $lines = collect($data['tests'] ?? []);
        $keys = $lines->map(fn ($t) => ($t['imaging_test_id'] ?? '').':'.($t['side'] ?? ''));
        if ($keys->filter(fn ($k) => $k !== ':')->isEmpty()) {
            throw ValidationException::withMessages(['tests' => 'Pick at least one study.']);
        }
        if ($keys->count() !== $keys->unique()->count()) {
            throw ValidationException::withMessages(
                ['tests' => 'The same study on the same side can appear only once per order.']
            );
        }

        foreach ($lines as $t) {
            if (! empty($t['diagnosis_id'])
                && ! $encounter->diagnoses()->where('id', $t['diagnosis_id'])->exists()) {
                throw ValidationException::withMessages([
                    'tests' => "A linked diagnosis doesn't belong to this encounter.",
                ]);
            }
        }

        $patient = $encounter->visit?->patient;
        $contrastAllergy = $patient ? $this->hasContrastAllergy($patient) : false;
        $pregnant = $patient ? $this->isPregnant($patient) : false;

        return DB::transaction(function () use ($encounter, $actor, $data, $lines, $contrastAllergy, $pregnant, $pageKey, $module) {
            $order = ImagingOrder::create([
                'encounter_id' => $encounter->id,
                'ordered_by' => $actor->id,
                'ordered_at' => now(),
                'priority' => $data['priority'],
                'clinical_note' => isset($data['clinical_note']) ? (trim($data['clinical_note']) ?: null) : null,
                // B7.6 — an anonymous walk-in's captured buyer (a
                // registered patient stays null — the file carries it).
                'buyer_first_name' => isset($data['buyer_first_name']) ? (trim($data['buyer_first_name']) ?: null) : null,
                'buyer_middle_name' => isset($data['buyer_middle_name']) ? (trim($data['buyer_middle_name']) ?: null) : null,
                'buyer_last_name' => isset($data['buyer_last_name']) ? (trim($data['buyer_last_name']) ?: null) : null,
                'buyer_age' => $data['buyer_age'] ?? null,
                'buyer_gender_id' => $data['buyer_gender_id'] ?? null,
                'buyer_name' => $data['buyer_name'] ?? null,
            ]);

            $names = [];
            foreach ($lines as $t) {
                $test = ImagingTest::findOrFail($t['imaging_test_id']);
                $item = $order->items()->create([
                    'imaging_test_id' => $test->id,
                    'side' => $t['side'] ?? null,
                    'contrast_flag' => $test->uses_contrast && $contrastAllergy,
                    'pregnancy_flag' => (bool) $test->modality?->ionizing && $pregnant,
                    'diagnosis_id' => $t['diagnosis_id'] ?? null,
                ]);
                $names[] = ($item->test?->name ?? "#{$item->imaging_test_id}")
                    .($item->side ? " ({$item->side})" : '');
            }

            AuditLogger::record('create', $order,
                new: [
                    'priority' => $order->priority,
                    'studies' => $names,
                    'clinical_note' => $order->clinical_note,
                ],
                module: $module, pageKey: $pageKey,
                reason: "Imaging order #{$order->id}: ".implode(', ', $names));

            // B5.8↔B9 — the imaging bill posts inside the same
            // transaction (I-4): the patient settles it at Payments,
            // and the desk gate holds every booking/run until it
            // clears.
            $this->charges->billImagingOrder($order->fresh(), $actor);

            return $order;
        });
    }

    /** Withdraw one study — only while radiology hasn't scheduled it. */
    public function cancelItem(ImagingOrderItem $item, User $actor, ?string $reason, string $pageKey = 'B5.8'): ImagingOrderItem
    {
        if (! $item->isOrdered()) {
            throw ValidationException::withMessages([
                'item' => "This study is already {$item->status} — only radiology can change it now.",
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
                reason: "{$item->test?->name} removed from imaging order #{$item->imaging_order_id}");

            $item->order?->syncFromItems($actor, $pageKey);

            // F-3 — reverse this line's charge on the order's bill.
            // The whole order dying here cancels an untouched bill
            // outright; a paid/claimed bill keeps the credit as
            // refundable balance for B9.7.
            $order = $item->order;
            $bill = $order ? $this->charges->imagingBill($order) : null;
            if ($bill && $bill->status !== 'cancelled') {
                if ($order->status === 'cancelled'
                    && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                    $this->charges->cancelInvoice($bill, "Imaging order #{$order->id} cancelled", $actor);
                } else {
                    $this->charges->creditImagingItem($bill, $item, $actor);
                }
            }

            return $item;
        });
    }

    /** Withdraw the whole requisition — refused the moment any study is
     *  past `ordered` (a slot means radiology owns it now). The
     *  encounter-open guard is consult-side finality; a desk-owned
     *  (walk-in) order outlives its shell encounter, so B7.6 cancels
     *  pass `$requireOpenEncounter = false`. */
    public function cancelOrder(ImagingOrder $order, User $actor, ?string $reason, string $pageKey = 'B5.8', string $module = 'consultations', bool $requireOpenEncounter = true): ImagingOrder
    {
        if (! $order->isOrdered()) {
            throw ValidationException::withMessages([
                'order' => "This order is {$order->status} already.",
            ]);
        }
        if (! $order->allItemsPending()) {
            throw ValidationException::withMessages([
                'order' => 'Radiology has started on this order — call the desk to stop it.',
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
                reason: "Imaging order #{$order->id} cancelled");

            // An untouched imaging bill dies with the order; a paid
            // or claimed bill stays — the money path (B9.7 refund /
            // B9.4 claim) owns it, same as a cancelled lab order.
            $bill = $this->charges->imagingBill($order);
            if ($bill && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                $this->charges->cancelInvoice($bill, "Imaging order #{$order->id} cancelled", $actor);
            }

            return $order;
        });
    }

    /** Contrast allergy = a drug-category allergen whose catalogue
     *  name/code or free-text mentions contrast, or a registered
     *  agent's name/class (A7.5 — "Omnipaque", "gadolinium"…). */
    private function hasContrastAllergy(Patient $patient): bool
    {
        return $patient->activeDrugAllergies->contains(function ($allergy) {
            $hay = strtolower(
                ($allergy->allergen?->name ?? '').' '
                    .($allergy->allergen?->code ?? '').' '
                    .($allergy->other_allergen ?? '')
            );

            foreach ($this->contrastTokens() as $token) {
                if ($token !== '' && str_contains($hay, $token)) {
                    return true;
                }
            }

            return false;
        });
    }

    /** The allergy-matcher's vocabulary: generic contrast tokens plus
     *  every registered agent's name and class (A7.5). */
    private function contrastTokens(): array
    {
        $tokens = ['contrast', 'iodin'];
        foreach (ContrastAgent::withoutGlobalScopes()
                ->where('company_id', TenantContext::companyId())
                ->where('active', true)->get(['name', 'agent_type']) as $agent) {
            $tokens[] = strtolower($agent->name);
            // Class tokens bind the allergy match ('iodinated',
            // 'gadolinium'…) — except 'other', which would
            // false-positive on any free text containing the word.
            if ($agent->agent_type !== 'other') {
                $tokens[] = strtolower($agent->agent_type);
            }
        }

        return $tokens;
    }

    private function isPregnant(Patient $patient): bool
    {
        return $patient->currentConditions->contains(
            fn ($c) => preg_match('/pregnan/i', (string) $c->name)
                || preg_match('/^(O\d|Z3[3-6])/i', (string) $c->code)
        );
    }
}
