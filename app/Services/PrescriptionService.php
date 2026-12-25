<?php

namespace App\Services;

use App\Models\Drug;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.6 — the prescription's write paths, all audited under B5.6:
 *   addItem    — onto the actor's running draft on the open encounter;
 *                duplicate drugs blocked; C-2 flags stamped at add
 *                (allergy_conflict / pregnancy_flag / unchecked).
 *   removeItem — draft only, soft-deleted (D-7 trail).
 *   sign       — draft → signed; every flagged item demands a
 *                reasoned override (C-2: hard stop otherwise).
 *   cancel     — signed → cancelled, reason stamped; a dispensed Rx
 *                can never be cancelled.
 *  Prescriber ownership: a draft belongs to the user who opened it —
 *  the signer owns the signature (record-ownership rule). Signing also
 *  posts the meds bill (B8.2↔B9) — dispensing is gated on its
 *  settlement, not on the prescription itself. */
class PrescriptionService
{
    public function __construct(protected ChargeService $charges) {}

    /** The actor's running draft on this encounter (one draft per
     *  prescriber per encounter — firstOrCreate keeps it idempotent). */
    public function draftFor(Encounter $encounter, User $actor): Prescription
    {
        return Prescription::firstOrCreate(
            ['encounter_id' => $encounter->id, 'prescriber_id' => $actor->id, 'status' => 'draft'],
            []
        );
    }

    public function addItem(Encounter $encounter, User $actor, array $data, string $pageKey = 'B5.6'): PrescriptionItem
    {
        if (! $encounter->isOpen()) {
            throw ValidationException::withMessages([
                'drug' => 'The encounter is closed — prescriptions are final.',
            ]);
        }

        $rx = $this->draftFor($encounter, $actor);

        // Duplicate therapy on the same document — C-2 class.
        if (! empty($data['drug_id'])
            && $rx->items()->where('drug_id', $data['drug_id'])->exists()) {
            throw ValidationException::withMessages([
                'drug' => 'This drug is already on the prescription.',
            ]);
        }

        // The indication link must live on this same encounter.
        if (! empty($data['diagnosis_id'])
            && ! $encounter->diagnoses()->where('id', $data['diagnosis_id'])->exists()) {
            throw ValidationException::withMessages([
                'diagnosis_id' => "That diagnosis doesn't belong to this encounter.",
            ]);
        }

        // Stock gate — can't write a quantity the branch pharmacy
        // doesn't hold (the dispenser's store, not the prescriber's).
        // Skipped for unlisted drugs and when no store is configured —
        // availability is unknowable there, and part-dispensing covers
        // any residual shortfall at the pharmacy end anyway.
        if (! empty($data['drug_id'])) {
            $store = \App\Models\Store::pharmacyForBranch($encounter->branch_id);
            if ($store) {
                $available = (float) \App\Models\PharmacyStockMovement::where('store_id', $store->id)
                    ->where('drug_id', $data['drug_id'])->sum('quantity');
                if ((float) $data['quantity'] > $available) {
                    throw ValidationException::withMessages([
                        'quantity' => "Only {$available} in stock at {$store->name} — reduce the quantity or prescribe an alternative.",
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($rx, $encounter, $actor, $data, $pageKey) {
            $patient = $encounter->visit?->patient;
            $drug = ! empty($data['drug_id']) ? Drug::with('allergens')->find($data['drug_id']) : null;

            $item = PrescriptionItem::create([
                'prescription_id' => $rx->id,
                'drug_id' => $drug?->id,
                'other_drug' => $drug ? null : trim($data['other_drug']),
                'dose_amount' => $data['dose_amount'],
                'dose_unit' => $data['dose_unit'],
                'frequency_id' => $data['frequency_id'],
                'duration_days' => $data['duration_days'],
                'quantity' => $data['quantity'],
                'quantity_unit' => $data['quantity_unit'],
                'route_id' => $data['route_id'],
                'sig' => isset($data['sig']) ? (trim($data['sig']) ?: null) : null,
                'diagnosis_id' => $data['diagnosis_id'] ?? null,
                // C-2 — stamped now, enforced at sign.
                'allergy_conflict' => $this->hasAllergyConflict($drug, $patient),
                'pregnancy_flag' => (bool) $drug?->pregnancy_caution && $this->isPregnant($patient),
                'unchecked' => $drug === null,
                // A8.15/A8.16 — pair + condition scans (generic-keyed).
                ...$this->safetyScan($drug, $rx, $patient),
            ]);

            $flags = implode(', ', $item->flagLabels());

            AuditLogger::record('create', $item,
                new: [
                    'rx' => $rx->id,
                    'drug' => $item->drugLabel(),
                    'dose' => $item->doseLine(),
                    'flags' => $flags ?: 'none',
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: ($flags ? "{$flags} — " : '')
                    ."{$item->drugLabel()} added to Rx #{$rx->id}");

            return $item;
        });
    }

    /** Removing a draft line — soft delete keeps the trail (D-7). */
    public function removeItem(PrescriptionItem $item, User $actor, string $pageKey = 'B5.6'): void
    {
        $rx = $item->prescription;
        $this->assertDraftOwnedBy($rx, $actor);
        if (! $rx->encounter?->isOpen()) {
            throw ValidationException::withMessages([
                'item' => 'The encounter is closed.',
            ]);
        }

        DB::transaction(function () use ($item, $rx, $pageKey) {
            $item->delete();

            AuditLogger::record('delete', $item,
                old: ['drug' => $item->drugLabel(), 'dose' => $item->doseLine()],
                module: 'consultations', pageKey: $pageKey,
                reason: "{$item->drugLabel()} removed from Rx #{$rx->id}");
        });
    }

    /** C-2 gate — sign runs the checks: every item stamped with a
     *  safety flag must carry a reasoned override or the sign stops
     *  dead. Overrides are stamped on the item and echoed in the
     *  audit entry — the "reported" half of the rule. */
    public function sign(Prescription $rx, User $actor, array $overrides = [], string $pageKey = 'B5.6'): Prescription
    {
        $this->assertDraftOwnedBy($rx, $actor);
        if (! $rx->encounter?->isOpen()) {
            throw ValidationException::withMessages([
                'sign' => 'The encounter is closed.',
            ]);
        }

        $items = $rx->items()->with('drug')->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'sign' => 'Nothing to sign — add at least one item first.',
            ]);
        }

        // A8.15/A8.16 — re-scan at sign: the add-time stamps can go
        // stale (a partner item removed, a condition recorded since).
        $patient = $rx->encounter?->visit?->patient;
        foreach ($items as $i) {
            $fresh = $this->safetyScan($i->drug, $rx, $patient, $i->id);
            if ($i->interaction_flag !== $fresh['interaction_flag']
                || $i->contraindication_flag !== $fresh['contraindication_flag']
                || $i->interaction_note !== $fresh['interaction_note']
                || $i->contraindication_note !== $fresh['contraindication_note']) {
                $i->forceFill($fresh)->save();
            }
        }

        // The hard stop: flagged items without a reason.
        $flagged = $items->filter(fn (PrescriptionItem $i) => $i->needsOverride());
        $missing = $flagged->filter(fn (PrescriptionItem $i) =>
            trim((string) ($overrides[$i->id] ?? '')) === '');

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'sign' => 'Override reason required for: '
                    .$missing->map(fn ($i) => $i->drugLabel())->implode(', ')
                    .' — safety flags must be answered, not skipped.',
            ]);
        }

        return DB::transaction(function () use ($rx, $actor, $items, $overrides, $pageKey) {
            foreach ($rx->items()->whereIn('id', array_map('intval', array_keys($overrides)))->get() as $item) {
                $item->forceFill(['override_reason' => trim($overrides[$item->id])])->save();
            }

            $rx->update([
                'status' => 'signed',
                'signed_by' => $actor->id,
                'signed_at' => now(),
            ]);

            $overridden = $items->filter(fn ($i) => trim((string) ($overrides[$i->id] ?? '')) !== '')
                ->map(fn ($i) => "{$i->drugLabel()} ({$overrides[$i->id]})")->all();

            AuditLogger::record('update', $rx,
                old: ['status' => 'draft'],
                new: [
                    'status' => 'signed',
                    'signed_by' => $actor->name,
                    'items' => $items->count(),
                    'overrides' => $overridden ?: 'none',
                ],
                module: 'consultations', pageKey: $pageKey,
                reason: 'Prescription signed — ready for dispensing'
                    .($overridden ? ' with '.count($overridden).' override(s)' : ''));

            // B8.2↔B9 — signing raises the meds bill; the pharmacy
            // gate holds dispensing until it settles.
            $this->charges->billPrescription($rx->fresh(), $actor);

            return $rx;
        });
    }

    /** signed → cancelled: the pharmacy must not dispense. */
    public function cancel(Prescription $rx, User $actor, ?string $reason, string $pageKey = 'B5.6'): Prescription
    {
        if (! $rx->isSigned()) {
            throw ValidationException::withMessages([
                'cancel' => "Only a signed prescription can be cancelled — this one is {$rx->status}.",
            ]);
        }

        return DB::transaction(function () use ($rx, $actor, $reason, $pageKey) {
            $rx->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason ? trim($reason) : null,
            ]);

            // An untouched meds bill dies with the Rx; a paid or
            // claimed bill stays — the money path (B9.7 refund /
            // B9.4 claim) owns it.
            $bill = $this->charges->rxBill($rx);
            if ($bill && (float) $bill->paid_total <= 0 && ! $bill->claim()->exists()) {
                $this->charges->cancelInvoice($bill, "Prescription #{$rx->id} cancelled", $actor);
            }

            AuditLogger::record('update', $rx,
                old: ['status' => 'signed'],
                new: ['status' => 'cancelled', 'reason' => $rx->cancelled_reason],
                module: 'consultations', pageKey: $pageKey,
                reason: "Prescription #{$rx->id} cancelled");

            return $rx;
        });
    }

    /** C-2 allergy check — the drug's allergen links ∩ the patient's
     *  active drug allergies; free-text allergies match on name. */
    protected function hasAllergyConflict(?Drug $drug, ?Patient $patient): bool
    {
        if (! $drug || ! $patient) {
            return false;
        }

        $drugAllergenIds = $drug->allergens->pluck('id');
        $drugName = mb_strtolower($drug->name);

        return $patient->activeDrugAllergies->contains(
            fn ($a) => ($a->allergen_id && $drugAllergenIds->contains($a->allergen_id))
                || ($a->other_allergen && $drugName !== ''
                    && str_contains($drugName, mb_strtolower(trim($a->other_allergen))))
        );
    }

    protected function isPregnant(?Patient $patient): bool
    {
        if (! $patient) {
            return false;
        }

        return $patient->currentConditions->contains(fn ($c) =>
            preg_match('/pregnan/i', (string) $c->name) === 1
            || preg_match('/^(O\d|Z3[3-6])/i', (string) $c->code) === 1);
    }

    /** A8.15 + A8.16 — the generic-keyed scans. The drug's GENERIC is
     *  the clinical identity: no `generic_name_id` → nothing to check.
     *
     *  Interactions run the new drug's generic against (a) every other
     *  item's generic on the same Rx and (b) generics on the patient's
     *  still-running signed prescriptions — a course counts as running
     *  until signed_at + duration_days (30 days when the item had no
     *  duration). Contraindications match the patient's current
     *  conditions on name substring or ICD-code prefix.
     *
     *  `moderate`/`major` severity flags the line (override required at
     *  sign); `minor` leaves the note without flagging. $exceptItemId
     *  keeps a re-scanned item from pairing with itself. */
    protected function safetyScan(?Drug $drug, Prescription $rx, ?Patient $patient, ?int $exceptItemId = null): array
    {
        $out = [
            'interaction_flag' => false, 'interaction_note' => null,
            'contraindication_flag' => false, 'contraindication_note' => null,
        ];
        $genericId = $drug?->generic_name_id;
        if (! $genericId) {
            return $out;
        }

        // --- A8.15 — interaction partners on this Rx + running meds ---
        // Same-Rx partners are only EARLIER items (id < this item): the
        // newer line of the pair is the one that flagged when added —
        // flagging the older line too would double the override burden.
        $partners = $rx->items()->whereNotNull('drug_id')
            ->when($exceptItemId, fn ($q) => $q->where('id', '<', $exceptItemId))
            ->with('drug:id,name,generic_name_id')
            ->get()
            ->map(fn ($i) => $i->drug)
            ->filter()
            ->pluck('generic_name_id', 'id')->filter()->all();

        if ($patient) {
            PrescriptionItem::whereHas('prescription', fn ($q) => $q
                    ->where('status', 'signed')
                    ->whereHas('encounter.visit', fn ($v) => $v->where('patient_id', $patient->id)))
                ->whereNotNull('drug_id')
                ->where('prescription_id', '!=', $rx->id)
                ->with(['drug:id,name,generic_name_id', 'prescription:id,signed_at'])
                ->get()
                ->filter(fn ($i) => $i->prescription?->signed_at !== null
                    && $i->prescription->signed_at->copy()->addDays($i->duration_days ?? 30)->isFuture())
                ->each(fn ($i) => $partners += [$i->drug->generic_name_id => $i->drug->generic_name_id]);
        }

        foreach (array_unique($partners) as $partnerGeneric) {
            if ($hit = \App\Models\DrugInteraction::between($genericId, $partnerGeneric)) {
                $partner = $hit->generic_a_id === $genericId ? $hit->genericB : $hit->genericA;
                $out['interaction_note'] = '× '.$partner?->name." ({$hit->severity})"
                    .($hit->description ? ' — '.$hit->description : '');
                if ($hit->severity !== 'minor') {
                    $out['interaction_flag'] = true;
                }
                break; // first hit flags the line — the note says which pair
            }
        }

        // --- A8.16 — contraindications vs current conditions ---
        if ($patient) {
            $rules = \App\Models\DrugContraindication::where('generic_name_id', $genericId)->get();
            foreach ($patient->currentConditions as $condition) {
                $hit = $rules->first(fn ($r) => $r->matches($condition));
                if ($hit) {
                    $out['contraindication_note'] = $condition->name
                        .($hit->warning ? ' — '.$hit->warning : '');
                    if ($hit->severity !== 'minor') {
                        $out['contraindication_flag'] = true;
                    }
                    break;
                }
            }
        }

        return $out;
    }

    /** A draft prescription belongs to the prescriber who opened it —
     *  nobody else edits or signs it (record-ownership rule). */
    protected function assertDraftOwnedBy(Prescription $rx, User $actor): void
    {
        if (! $rx->isDraft()) {
            throw ValidationException::withMessages([
                'sign' => "This prescription is {$rx->status} — it's no longer a draft.",
            ]);
        }
        if ($rx->prescriber_id !== $actor->id) {
            throw ValidationException::withMessages([
                'sign' => 'Only the prescriber can change or sign this prescription.',
            ]);
        }
    }
}
