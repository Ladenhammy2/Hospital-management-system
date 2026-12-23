<?php

namespace App\Services;

use App\Models\ControlledDrugRegister;
use App\Models\Dispensation;
use App\Models\DispensationItem;
use App\Models\DispensationItemBatch;
use App\Models\Drug;
use App\Models\NumberSequence;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\StockReturnReason;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** B8 — dispensing. The critical path, all inside one DB transaction
 *  (V-9 / I-4): lock Rx → resolve branch pharmacy store server-side
 *  (S-2) → controlled lines force a verified second signature → per
 *  line FEFO picks → stock movements → I-10 register → invoice lines →
 *  Rx status rollup. Every write is audited (U-1/U-2).
 *
 *  Payment: NO inline payments anywhere in B8 — invoices always post
 *  unpaid and the cashier collects at B9.3 /payments. A zero-total
 *  counter-sale invoice self-settles so it can't clog the desk. */
class DispensingService
{
    public function __construct(
        protected PharmacyStockService $stock,
        protected ChargeService $charges,
    ) {}

    /** B8.1 — the queue this branch's pharmacy works from. */
    public function queue(int $branchId): Collection
    {
        return Prescription::where('branch_id', $branchId)
            ->whereIn('status', ['signed', 'part_dispensed'])
            ->with(['encounter.visit.patient:id,mrn,first_name,middle_name,last_name,phone',
                'prescriber:id,name', 'items.drug:id,name,strength,dosage_form_id,controlled',
                'invoice:id,source_id,source_type,invoice_number,status,payer,total'])
            ->orderBy('signed_at')
            ->get();
    }

    /** B8.2 — dispense lines of a signed prescription.
     *
     *  $lines: [[rx_item_id, quantity, batches?:[{batch_id,quantity}],
     *            pick_reason?, counselling_note?], ...]
     *  $opts:  [witness_id, witness_password]
     */
    public function dispensePrescription(Prescription $rx, array $lines, array $opts, User $actor): Dispensation
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'Nothing to dispense.']);
        }

        // Pre-verify the witness outside the transaction — a denied
        // audit must survive the rollback of a failed attempt (rule 6).
        $rxItems = PrescriptionItem::where('prescription_id', $rx->id)
            ->whereIn('id', array_filter(array_map(
                fn ($l) => (int) ($l['rx_item_id'] ?? 0), $lines)))
            ->with('drug:id,controlled')->get();
        $subIds = array_filter(array_map(fn ($l) => (int) ($l['substitute_drug_id'] ?? 0), $lines));
        $drugs = $rxItems->map(fn ($i) => $i->drug)
            ->merge($subIds ? Drug::whereIn('id', $subIds)->get() : []);
        $this->verifyWitness($drugs->map(fn ($d) => ['drug' => $d])->all(), $opts, $actor);

        // B8.2↔B9 — the meds bill must exist before the gate can hold
        // the dispense; billing runs in its own transaction so an
        // unbilled (legacy) Rx leaves a payable invoice behind when
        // the gate refuses below.
        $this->charges->billPrescription($rx, $actor);

        return DB::transaction(function () use ($rx, $lines, $opts, $actor) {
            // V-9 — lock the prescription; cancellation races lose.
            $rx = Prescription::whereKey($rx->id)->lockForUpdate()->firstOrFail();
            if (! in_array($rx->status, ['signed', 'part_dispensed'], true)) {
                throw ValidationException::withMessages(['rx' => "Prescription is {$rx->status} — only signed prescriptions dispense."]);
            }

            // Pay-before-dispense — the patient settles the meds bill
            // at Payments first; only then does stock move.
            $this->charges->assertRxBillSettled($rx);

            // I-9 (strict) — resolve the store the ACTOR is assigned to;
            // an unassigned pharmacist can't dispense even though the
            // branch has a store configured.
            $store = Store::pharmacyForUser($actor);
            if (! $store) {
                throw ValidationException::withMessages(['store' => Store::pharmacyForBranch($actor->branch_id)
                    ? 'You are not assigned to a pharmacy store (I-9) — ask an administrator to grant access.'
                    : 'No active pharmacy store configured for this branch (A2.8).']);
            }
            // V-9 — serialize stock writes per store; without this the
            // I-3 balance checks in postLocked run on unlocked snapshots.
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();

            $patient = $rx->encounter?->visit?->patient;
            $linesData = $this->resolveLines($rx, $lines, $store);

            // Controlled lines → verified second signature on the whole doc.
            $witness = $this->verifyWitness($linesData, $opts, $actor);

            $disp = Dispensation::create([
                'store_id' => $store->id,
                'dispensation_number' => NumberSequence::next($rx->company_id, 'DSP'),
                'prescription_id' => $rx->id,
                'patient_id' => $patient?->id,
                'encounter_id' => $rx->encounter_id,
                'pharmacist_id' => $actor->id,
                'witness_id' => $witness?->id,
                'status' => 'completed',
            ]);

            $categoryId = $patient?->patient_category_id;
            foreach ($linesData as $line) {
                $this->postItem($disp, $line, $rx, $store, $actor, $witness, $categoryId);
            }

            $this->syncPrescription($rx);

            AuditLogger::record('create', $disp, new: [
                'number' => $disp->dispensation_number, 'rx' => $rx->id,
                'items' => count($linesData), 'store' => $store->name,
                'witness' => $witness?->name, 'by' => $actor->name,
            ], module: 'pharmacy', pageKey: 'B8.2', reason: "Dispensed {$disp->dispensation_number}");

            return $disp->load('items.batchPicks.batch', 'invoice');
        });
    }

    /** B8.3 — counter sale, PHASE 1 (bill only): no prescription;
     *  the buyer is a registered patient OR a structured walk-in
     *  identity (first/second/last name + age + gender — `buyer_name`
     *  stays as the composed display string). Posts the pending
     *  dispensation + priced items + invoice — NO stock moves. The
     *  buyer settles the bill at B9.3 Payments, then `dispenseSale`
     *  hands the goods over. */
    public function counterSale(Store $store, array $lines, ?Patient $patient, array $buyer, array $opts, User $actor): Dispensation
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'Sale needs at least one line.']);
        }

        $buyerName = mb_substr(trim(implode(' ', array_filter([
            $buyer['first_name'] ?? null, $buyer['middle_name'] ?? null, $buyer['last_name'] ?? null,
        ], fn ($v) => $v !== null && trim((string) $v) !== ''))), 0, 150) ?: null;

        return DB::transaction(function () use ($store, $lines, $patient, $buyer, $buyerName, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            $disp = Dispensation::create([
                'store_id' => $store->id,
                'dispensation_number' => NumberSequence::next($store->company_id, 'DSP'),
                'patient_id' => $patient?->id,
                'buyer_name' => $patient ? null : $buyerName,
                'buyer_first_name' => $patient ? null : ($buyer['first_name'] ?? null),
                'buyer_middle_name' => $patient ? null : ($buyer['middle_name'] ?? null),
                'buyer_last_name' => $patient ? null : ($buyer['last_name'] ?? null),
                'buyer_age' => $patient ? null : ($buyer['age'] ?? null),
                'buyer_gender_id' => $patient ? null : ($buyer['gender_id'] ?? null),
                'pharmacist_id' => $actor->id,
                'status' => 'pending',
            ]);

            $categoryId = $patient?->patient_category_id;
            foreach ($lines as $line) {
                $drug = isset($line['drug_id']) ? Drug::findOrFail($line['drug_id']) : null;
                $qty = (float) ($line['quantity'] ?? 0);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Quantity must be positive.']);
                }

                $item = $disp->items()->create([
                    'drug_id' => $drug?->id,
                    'other_drug' => $drug ? null : (trim((string) ($line['other_drug'] ?? '')) ?: null),
                    'dose_amount' => $line['dose_amount'] ?? null,
                    'dose_unit' => $line['dose_unit'] ?? null,
                    'frequency_id' => $line['frequency_id'] ?? null,
                    'duration_days' => $line['duration_days'] ?? null,
                    'quantity' => $qty,
                    'quantity_unit' => $line['quantity_unit'] ?? 'unit',
                    'route_id' => $line['route_id'] ?? null,
                    'counselling_note' => $line['counselling_note'] ?? null,
                    'counselled_by' => ! empty($line['counselling_note']) ? $actor->id : null,
                    'counselled_at' => ! empty($line['counselling_note']) ? now() : null,
                ]);

                // Price snapshot at bill time; unresolved → 0 flagged.
                $unitPrice = $drug ? $this->charges->priceFor($drug, $categoryId) : null;
                $item->unit_price = $unitPrice ?? 0;
                $item->line_total = $unitPrice !== null ? round($unitPrice * $item->quantity, 2) : 0;
                $item->save();
                $this->charges->postLine($disp, $item, $unitPrice);
            }

            // Nothing chargeable (all lines price_unresolved) — a 0.00
            // bill self-settles so the handover can run.
            $invoice = $disp->invoice()->first();
            if ($invoice && (float) $invoice->total <= 0 && $invoice->status === 'unpaid') {
                $invoice->forceFill(['status' => 'paid'])->save();
            }

            AuditLogger::record('create', $disp, new: [
                'number' => $disp->dispensation_number, 'sale' => true,
                'items' => count($lines), 'buyer' => $patient?->mrn ?? $buyerName,
                'invoice' => $invoice?->invoice_number, 'by' => $actor->name,
            ], module: 'pharmacy', pageKey: 'B8.3', reason: "Counter sale {$disp->dispensation_number} billed");

            return $disp->load('items', 'invoice');
        });
    }

    /** B8.3 — counter sale, PHASE 2 (the handover): the bill must be
     *  settled first (pay-before-dispense), then FEFO picks + stock
     *  movements + the I-10 register post — flipping the sale to
     *  `completed`. Controlled lines force the second signature at
     *  THIS step — the signature verifies the physical handover. */
    public function dispenseSale(Dispensation $disp, array $opts, User $actor): Dispensation
    {
        if ($disp->status !== 'pending') {
            throw ValidationException::withMessages([
                'dispensation' => "Sale {$disp->dispensation_number} is {$disp->status} — only billed sales dispense.",
            ]);
        }

        // Pre-verify the witness outside the transaction (denied audit
        // must persist — see dispensePrescription).
        $disp->loadMissing('items.drug');
        $this->verifyWitness(
            $disp->items->map(fn ($i) => ['drug' => $i->drug])->all(), $opts, $actor
        );

        return DB::transaction(function () use ($disp, $opts, $actor) {
            $disp = Dispensation::whereKey($disp->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($disp->status !== 'pending') {
                throw ValidationException::withMessages([
                    'dispensation' => "Sale {$disp->dispensation_number} is {$disp->status} — only billed sales dispense.",
                ]);
            }

            // Pay-before-dispense — the buyer settles the bill at
            // Payments first; only then does stock move.
            $this->assertSaleBillSettled($disp);

            // I-9 (strict) — the handover actor must hold the store.
            $store = Store::pharmacyForUser($actor);
            if (! $store) {
                throw ValidationException::withMessages(['store' => Store::pharmacyForBranch($actor->branch_id)
                    ? 'You are not assigned to a pharmacy store (I-9) — ask an administrator to grant access.'
                    : 'No active pharmacy store configured for this branch (A2.8).']);
            }
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            $disp->load('items.drug');
            $witness = $this->verifyWitness(
                $disp->items->map(fn ($i) => ['drug' => $i->drug])->all(), $opts, $actor
            );

            foreach ($disp->items as $item) {
                $drug = $item->drug;
                if (! $drug) {
                    continue; // free-text lines carry no stock
                }
                // FEFO resolves NOW — the bill may have waited days;
                // fresh arrivals rightfully shift the pick.
                foreach ($this->stock->fefoPicks($store, $drug, (float) $item->quantity) as $pick) {
                    DispensationItemBatch::create([
                        'dispensation_item_id' => $item->id,
                        'pharmacy_batch_id' => $pick['batch']->id,
                        'quantity' => $pick['quantity'],
                        'expires_at' => $pick['batch']->expires_at,
                    ]);
                    // I-10 register row inside postLocked — the witness
                    // links to the controlled handover.
                    $this->stock->postLocked($store, $drug, 'dispense', $pick['quantity'], $actor, [
                        'batch' => $pick['batch'],
                        'source_type' => 'dispensation_item',
                        'source_id' => $item->id,
                        'register_item_id' => $item->id,
                        'register_patient_id' => $disp->patient_id,
                        'register_witness_id' => $witness?->id,
                    ]);
                }
            }

            $disp->forceFill([
                'status' => 'completed',
                'pharmacist_id' => $actor->id,
                'witness_id' => $witness?->id,
            ])->save();

            AuditLogger::record('update', $disp, old: ['status' => 'pending'], new: [
                'status' => 'completed', 'witness' => $witness?->name, 'by' => $actor->name,
            ], module: 'pharmacy', pageKey: 'B8.3', reason: "Counter sale {$disp->dispensation_number} dispensed");

            return $disp->load('items.batchPicks.batch', 'invoice');
        });
    }

    /** Pay-before-dispense gate for the counter-sale bill: a
     *  patient-papered bill must be fully paid; sponsor-papered =
     *  settled (the claim pays). A missing/cancelled bill means the
     *  sale itself is dead — dispense refuses. */
    protected function assertSaleBillSettled(Dispensation $disp): void
    {
        $invoice = $disp->invoice()->first();
        if (! $invoice || $invoice->status === 'cancelled') {
            throw ValidationException::withMessages([
                'invoice' => 'The sale has no live bill — it cannot be dispensed.',
            ]);
        }
        if ($invoice->payer !== 'patient') {
            return;
        }
        if ($invoice->status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => "Invoice {$invoice->invoice_number} is {$invoice->status} — "
                    .'the buyer must settle it at Payments before dispensing.',
            ]);
        }
    }

    /** B8.5 — patient return. The A8.23 reason decides: restock →
     *  return_in back to the original batch(es); otherwise write-off.
     *  qty ≤ dispensed − already returned. */
    public function returnFromPatient(DispensationItem $item, float $qty, int $reasonId, User $actor): DispensationItem
    {
        return DB::transaction(function () use ($item, $qty, $reasonId, $actor) {
            $item = DispensationItem::whereKey($item->id)->lockForUpdate()->firstOrFail(); // V-9
            $disp = $item->dispensation;
            $store = Store::whereKey($disp->store_id)->lockForUpdate()->firstOrFail();

            if ($disp->isCancelled()) {
                throw ValidationException::withMessages(['item' => 'The dispensation is cancelled.']);
            }
            if ($disp->status === 'pending') {
                throw ValidationException::withMessages(['item' => 'The sale is still awaiting payment — nothing has been handed over to return.']);
            }
            $remaining = (float) $item->quantity - (float) $item->returned_qty;
            if ($qty <= 0 || $qty > $remaining) {
                throw ValidationException::withMessages(['quantity' => "Only {$remaining} units returnable on this line."]);
            }

            $reason = StockReturnReason::where('active', true)->find($reasonId);
            if (! $reason) {
                throw ValidationException::withMessages(['return_reason_id' => 'A valid return reason is required (I-5).']);
            }

            if ($item->drug_id) {
                if ($reason->restock) {
                    // Re-shelf into the original pick batches, earliest first.
                    $left = $qty;
                    $registerCtx = [
                        'register_item_id' => $item->id,
                        'register_patient_id' => $disp->patient_id,
                        'register_prescriber_id' => $disp->prescription?->prescriber_id,
                    ];
                    foreach ($item->batchPicks()->orderBy('id')->get() as $pick) {
                        if ($left <= 0) break;
                        $take = min($left, (float) $pick->quantity);
                        $this->stock->postLocked($store, $item->drug, 'return_in', $take, $actor, [
                            'pharmacy_batch_id' => $pick->pharmacy_batch_id,
                            'return_reason_id' => $reason->id,
                            'source_type' => 'dispensation_item', 'source_id' => $item->id,
                        ] + $registerCtx);
                        $left -= $take;
                    }
                } else {
                    $this->stock->postLocked($store, $item->drug, 'return_writeoff', $qty, $actor, [
                        'pharmacy_batch_id' => $item->batchPicks()->orderBy('id')->first()?->pharmacy_batch_id,
                        'return_reason_id' => $reason->id,
                        'source_type' => 'dispensation_item', 'source_id' => $item->id,
                        'register_item_id' => $item->id,
                        'register_patient_id' => $disp->patient_id,
                        'register_prescriber_id' => $disp->prescription?->prescriber_id,
                        'note' => "Returned by patient — {$reason->name}",
                    ]);
                }
            }

            $item->returned_qty = (float) $item->returned_qty + $qty;
            if ($item->returned_qty + 0.005 >= (float) $item->quantity) {
                $item->status = 'returned';
            }
            $item->save();

            // B8.5↔B9 — the goods came back, so the bill drops too: a
            // credit line at the original charged price (paid invoices
            // stay 'paid' and over-paid — refund path is B9.7).
            $this->charges->creditLine($disp, $item, $qty, $reason->name);

            AuditLogger::record('update', $item,
                old: ['returned_qty' => (float) $item->returned_qty - $qty],
                new: ['returned_qty' => (float) $item->returned_qty, 'reason' => $reason->name,
                    'restock' => $reason->restock],
                module: 'pharmacy', pageKey: 'B8.5',
                reason: "Return {$qty} × {$item->drugLabel()} ({$reason->name})");

            return $item;
        });
    }

    /** Cancel a dispensation — counter-movements for every pick +
     *  invoice cancel, reason mandatory (U-2). */
    public function cancel(Dispensation $disp, string $reason, User $actor): Dispensation
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Cancellation reason is required (U-2).']);
        }

        return DB::transaction(function () use ($disp, $reason, $actor) {
            $disp = Dispensation::whereKey($disp->id)->lockForUpdate()->firstOrFail(); // V-9
            if ($disp->isCancelled()) {
                return $disp;
            }
            $store = Store::whereKey($disp->store_id)->lockForUpdate()->firstOrFail();

            foreach ($disp->items()->with('batchPicks')->get() as $item) {
                if (! $item->drug_id) {
                    continue;
                }
                $restorable = (float) $item->quantity - (float) $item->returned_qty;
                if ($restorable <= 0) {
                    continue;
                }
                // Return everything still held to its pick batches.
                $left = $restorable;
                foreach ($item->batchPicks as $pick) {
                    if ($left <= 0) break;
                    $take = min($left, (float) $pick->quantity);
                    $this->stock->postLocked($store, $item->drug, 'return_in', $take, $actor, [
                        'pharmacy_batch_id' => $pick->pharmacy_batch_id,
                        'note' => "Dispensation {$disp->dispensation_number} cancelled",
                        'source_type' => 'dispensation_item', 'source_id' => $item->id,
                        'register_item_id' => $item->id,
                        'register_patient_id' => $disp->patient_id,
                        'register_prescriber_id' => $disp->prescription?->prescriber_id,
                    ]);
                    $left -= $take;
                }
                // Roll the Rx line back so it can be dispensed again.
                if ($item->prescription_item_id) {
                    $rxItem = PrescriptionItem::whereKey($item->prescription_item_id)->lockForUpdate()->first();
                    if ($rxItem) {
                        $rxItem->dispensed_qty = max(0, (float) $rxItem->dispensed_qty - $restorable);
                        $rxItem->save();
                        // The Rx bill itself stays — the rolled-back
                        // remainder still belongs to the paying patient;
                        // only a substitution's delta pair unwinds.
                        if ($item->substitution_reason) {
                            $this->charges->reverseSubstitutionDelta($disp, $item, $rxItem);
                        }
                    }
                }
            }

            if ($rx = $disp->prescription) {
                $this->syncPrescription($rx->fresh());
            }
            $invoice = $disp->invoice()->first();
            if ($invoice && $invoice->status !== 'cancelled') {
                if ((float) $invoice->paid_total > 0) {
                    throw ValidationException::withMessages([
                        'invoice' => "Invoice {$invoice->invoice_number} already has payments — refund via B9.7 instead of cancelling.",
                    ]);
                }
                $this->charges->cancelInvoice($invoice, "Dispensation {$disp->dispensation_number} cancelled: {$reason}", $actor);
            }

            $old = $disp->status;
            $disp->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason,
            ])->save();

            AuditLogger::record('update', $disp, old: ['status' => $old], new: ['status' => 'cancelled'],
                module: 'pharmacy', pageKey: 'B8.2', reason: $reason);

            return $disp;
        });
    }

    /** The controlled-drug register for one store — I-10 view feed. */
    public function controlledRegister(Store $store, ?string $from = null, ?string $to = null)
    {
        return ControlledDrugRegister::where('store_id', $store->id)
            ->with(['drug:id,name,strength,dosage_form_id', 'patient:id,mrn,first_name,middle_name,last_name',
                'prescriber:id,name', 'pharmacist:id,name', 'witness:id,name'])
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')
            ->limit(1000)
            ->get();
    }

    // -----------------------------------------------------------------

    /** Prescription line resolution: lock items, check remainders. */
    protected function resolveLines(Prescription $rx, array $lines, Store $store): array
    {
        $resolved = [];
        foreach ($lines as $line) {
            $rxItem = PrescriptionItem::where('prescription_id', $rx->id)
                ->whereKey($line['rx_item_id'] ?? 0)
                ->lockForUpdate()
                ->first();
            if (! $rxItem) {
                throw ValidationException::withMessages(['rx_item_id' => 'Line does not belong to this prescription.']);
            }
            $qty = (float) ($line['quantity'] ?? 0);
            $remaining = (float) $rxItem->quantity - (float) $rxItem->dispensed_qty;
            if ($qty <= 0 || $qty > $remaining + 0.005) {
                throw ValidationException::withMessages([
                    'quantity' => "Line {$rxItem->id}: only {$remaining} units remaining.",
                ]);
            }
            // B8.4 — substitution: dispensing a different drug than
            // prescribed requires an explicit reason (audited old→new).
            $subDrug = null;
            if (! empty($line['substitute_drug_id'])) {
                $subDrug = Drug::where('active', true)->find($line['substitute_drug_id']);
                if (! $subDrug) {
                    throw ValidationException::withMessages(['substitute_drug_id' => 'Unknown substitute drug.']);
                }
                if (trim((string) ($line['substitution_reason'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'substitution_reason' => 'Substitution needs a reason (B8.4).',
                    ]);
                }
            }
            $resolved[] = [
                'rx_item' => $rxItem,
                'drug' => $subDrug ?? $rxItem->drug,
                'substitution_reason' => $subDrug ? trim((string) $line['substitution_reason']) : null,
                'other_drug' => ($subDrug || $rxItem->drug_id) ? null : $rxItem->other_drug,
                'quantity' => $qty,
                'quantity_unit' => $rxItem->quantity_unit,
                'picks' => $this->resolvePicks($store, $subDrug ?? $rxItem->drug, $line, $qty),
                'pick_reason' => $line['pick_reason'] ?? null,
                'counselling_note' => $line['counselling_note'] ?? null,
            ];
        }
        return $resolved;
    }

    /** Explicit picks (need pick_reason — they override FEFO) or the
     *  automatic FEFO selection. Free-text drugs have no stock. */
    protected function resolvePicks(Store $store, ?Drug $drug, array $line, float $qty): array
    {
        if (! $drug) {
            return [];
        }

        $explicit = $line['batches'] ?? null;
        if (! $explicit) {
            return $this->stock->fefoPicks($store, $drug, $qty);
        }

        if (trim((string) ($line['pick_reason'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'pick_reason' => 'Manual batch picks bypass FEFO — a reason is required (I-2).',
            ]);
        }
        $picks = [];
        $sum = 0.0;
        foreach ($explicit as $pick) {
            $batch = \App\Models\PharmacyBatch::where('store_id', $store->id)
                ->where('drug_id', $drug->id)->findOrFail($pick['batch_id'] ?? 0);
            $pqty = (float) ($pick['quantity'] ?? 0);
            if ($pqty <= 0) {
                continue;
            }
            if (! $batch->isIssuable()) {
                throw ValidationException::withMessages([
                    'batches' => "Batch {$batch->batch_no} is not issuable (I-2).",
                ]);
            }
            $bal = (float) \App\Models\PharmacyStockMovement::where('pharmacy_batch_id', $batch->id)->sum('quantity');
            if ($bal < $pqty && ! $store->allow_negative) {
                throw ValidationException::withMessages([
                    'batches' => "Batch {$batch->batch_no} holds {$bal} — not enough (I-3).",
                ]);
            }
            $picks[] = ['batch' => $batch, 'quantity' => $pqty];
            $sum += $pqty;
        }
        if ($sum < $qty - 0.005) {
            throw ValidationException::withMessages(['batches' => 'Picked quantity is less than the line quantity.']);
        }
        return $picks;
    }

    /** Controlled items anywhere in the document require a second
     *  signature: a different active company user whose password must
     *  verify — a real signature, not just a name picked (decision). */
    protected function verifyWitness(array $linesData, array $opts, User $actor): ?User
    {
        $hasControlled = collect($linesData)->contains(
            fn ($l) => $l['drug']?->controlled === true
        );
        if (! $hasControlled) {
            return null;
        }

        $witness = isset($opts['witness_id']) ? User::find($opts['witness_id']) : null;
        $password = (string) ($opts['witness_password'] ?? '');
        if (! $witness) {
            throw ValidationException::withMessages([
                'witness_id' => 'Controlled drug on the document — a second signatory is required.',
            ]);
        }
        if ($witness->id === $actor->id) {
            throw ValidationException::withMessages([
                'witness_id' => 'The witness must be a different user (Z-4).',
            ]);
        }
        if ($witness->company_id !== $actor->company_id || ! $witness->isActive()) {
            throw ValidationException::withMessages([
                'witness_id' => 'Witness must be an active user of this company.',
            ]);
        }
        if (! Hash::check($password, $witness->password)) {
            AuditLogger::record('denied', null, new: ['witness' => $witness->id],
                module: 'pharmacy', pageKey: 'B8.2',
                reason: 'Witness password verification failed for controlled dispense');
            throw ValidationException::withMessages([
                'witness_password' => 'Witness password does not verify.',
            ]);
        }
        return $witness;
    }

    /** Post one dispensed line: item row + picks + movements + register
     *  + invoice line + Rx counter — all in the caller's transaction. */
    protected function postItem(Dispensation $disp, array $line, ?Prescription $rx, Store $store, User $actor, ?User $witness, ?int $categoryId): void
    {
        $rxItem = $line['rx_item'];
        $drug = $line['drug'];

        $item = $disp->items()->create([
            'prescription_item_id' => $rxItem?->id,
            'drug_id' => $drug?->id,
            'other_drug' => $line['other_drug'],
            'quantity' => $line['quantity'],
            'quantity_unit' => $line['quantity_unit'],
            'pick_reason' => $line['pick_reason'],
            'counselling_note' => $line['counselling_note'],
            'counselled_by' => $line['counselling_note'] ? $actor->id : null,
            'counselled_at' => $line['counselling_note'] ? now() : null,
            'substitution_reason' => $line['substitution_reason'] ?? null,
        ]);

        foreach ($line['picks'] as $pick) {
            DispensationItemBatch::create([
                'dispensation_item_id' => $item->id,
                'pharmacy_batch_id' => $pick['batch']->id,
                'quantity' => $pick['quantity'],
                'expires_at' => $pick['batch']->expires_at,
            ]);
            // I-10 register row is written inside postLocked — pass the
            // dispense context through so it carries patient/prescriber/
            // witness linkage.
            $this->stock->postLocked($store, $drug, 'dispense', $pick['quantity'], $actor, [
                'batch' => $pick['batch'],
                'source_type' => 'dispensation_item',
                'source_id' => $item->id,
                'register_item_id' => $item->id,
                'register_patient_id' => $disp->patient_id,
                'register_prescriber_id' => $rx?->prescriber_id,
                'register_witness_id' => $witness?->id,
            ]);
        }

        if ($line['substitution_reason'] ?? null) { // B8.4 — old→new audited.
            AuditLogger::record('update', $item, new: [
                'prescribed' => $rxItem?->drug?->label() ?? $rxItem?->other_drug,
                'dispensed' => $drug?->label(), 'reason' => $line['substitution_reason'],
            ], module: 'pharmacy', pageKey: 'B8.4', reason: 'Drug substituted at dispensing');
        }

        // Price + charge — snapshot at post time; unresolved → 0 flagged.
        if ($rx === null) {
            // B8.3 counter sale — the bill posts with the dispense.
            $unitPrice = $drug ? $this->charges->priceFor($drug, $categoryId) : null;
            $item->unit_price = $unitPrice ?? 0;
            $item->line_total = $unitPrice !== null ? round($unitPrice * $item->quantity, 2) : 0;
            $item->save();
            $this->charges->postLine($disp, $item, $unitPrice);
        } else {
            // B8.2 — the meds bill was raised at signing and settled at
            // the gate; only a substitution still moves money (delta
            // pair on the Rx bill). Same-drug lines carry the BILLED
            // price so later returns credit exactly what was paid.
            if ($line['substitution_reason'] ?? null) {
                $unitPrice = $drug ? $this->charges->priceFor($drug, $categoryId) : null;
                $item->unit_price = $unitPrice ?? 0;
                $item->line_total = $unitPrice !== null ? round($unitPrice * $item->quantity, 2) : 0;
                $item->save();
                $this->charges->postSubstitutionDelta($disp, $item, $rxItem, $unitPrice);
            } else {
                $item->unit_price = $this->charges->billedUnitPrice($rx, $rxItem) ?? 0;
                $item->line_total = round($item->unit_price * $item->quantity, 2);
                $item->save();
            }
        }

        // Rx counter.
        if ($rxItem) {
            $rxItem->dispensed_qty = (float) $rxItem->dispensed_qty + $item->quantity;
            $rxItem->save();
        }
    }

    /** Roll item counters up to the parent Rx status (D-9 transitions). */
    protected function syncPrescription(Prescription $rx): void
    {
        $items = $rx->items()->get();
        $allDispensed = $items->every(
            fn (PrescriptionItem $i) => (float) $i->dispensed_qty >= (float) $i->quantity
        );
        $anyDispensed = $items->contains(
            fn (PrescriptionItem $i) => (float) $i->dispensed_qty > 0
        );

        $status = $allDispensed ? 'dispensed' : ($anyDispensed ? 'part_dispensed' : 'signed');
        if ($rx->status !== $status && $rx->status !== 'cancelled') {
            $old = $rx->status;
            $rx->forceFill(['status' => $status])->save();
            AuditLogger::record('update', $rx, old: ['status' => $old], new: ['status' => $status],
                module: 'pharmacy', pageKey: 'B8.2', reason: 'Dispense rollup');
        }
    }
}
