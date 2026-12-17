<?php

namespace App\Services;

use App\Models\Encounter;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Patient;
use App\Models\User;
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
    /** Atomic: one requisition + its study lines. The same study on the
     *  same side can't repeat on one requisition — a left and right
     *  knee X-ray are legitimately two lines, two identical lines are
     *  a slip. */
    public function create(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.8'): ImagingOrder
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

        return DB::transaction(function () use ($encounter, $actor, $data, $lines, $contrastAllergy, $pregnant, $pageKey) {
            $order = ImagingOrder::create([
                'encounter_id' => $encounter->id,
                'ordered_by' => $actor->id,
                'ordered_at' => now(),
                'priority' => $data['priority'],
                'clinical_note' => isset($data['clinical_note']) ? (trim($data['clinical_note']) ?: null) : null,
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
                module: 'consultations', pageKey: $pageKey,
                reason: "Imaging order #{$order->id}: ".implode(', ', $names));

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

            return $item;
        });
    }

    /** Withdraw the whole requisition — refused the moment any study is
     *  past `ordered` (a slot means radiology owns it now). */
    public function cancelOrder(ImagingOrder $order, User $actor, ?string $reason, string $pageKey = 'B5.8'): ImagingOrder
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
                reason: "Imaging order #{$order->id} cancelled");

            return $order;
        });
    }

    /** Contrast allergy = a drug-category allergen whose catalogue
     *  name/code or free-text mentions contrast or iodine. */
    private function hasContrastAllergy(Patient $patient): bool
    {
        return $patient->activeDrugAllergies->contains(function ($allergy) {
            $hay = strtolower(
                ($allergy->allergen?->name ?? '').' '
                    .($allergy->allergen?->code ?? '').' '
                    .($allergy->other_allergen ?? '')
            );

            return str_contains($hay, 'contrast') || str_contains($hay, 'iodin');
        });
    }

    private function isPregnant(Patient $patient): bool
    {
        return $patient->currentConditions->contains(
            fn ($c) => preg_match('/pregnan/i', (string) $c->name)
                || preg_match('/^(O\d|Z3[3-6])/i', (string) $c->code)
        );
    }
}
