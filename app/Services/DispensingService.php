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
use App\Models\Setting;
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
 *  Flow choice (configured `pharmacy.dispense_flow`, default
 *  dispense_first):
 *    dispense_first — invoice posts unpaid; cashier settles it later.
 *    pay_first      — dispense call must carry a payment covering the
 *                     invoice total; both post atomically. */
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
            ->with(['encounter.visit.patient:id,mrn,name,surname,phone',
                'prescriber:id,name', 'items.drug:id,name,strength,dosage_form_id,controlled'])
            ->orderBy('signed_at')
            ->get();
    }

    /** B8.2 — dispense lines of a signed prescription.
     *
     *  $lines: [[rx_item_id, quantity, batches?:[{batch_id,quantity}],
     *            pick_reason?, counselling_note?], ...]
     *  $opts:  [witness_id, witness_password, payment:[amount,method]]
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

        return DB::transaction(function () use ($rx, $lines, $opts, $actor) {
            // V-9 — lock the prescription; cancellation races lose.
            $rx = Prescription::whereKey($rx->id)->lockForUpdate()->firstOrFail();
            if (! in_array($rx->status, ['signed', 'part_dispensed'], true)) {
                throw ValidationException::withMessages(['rx' => "Prescription is {$rx->status} — only signed prescriptions dispense."]);
            }

            $store = Store::pharmacyForBranch($rx->branch_id);
            if (! $store) {
                throw ValidationException::withMessages(['store' => 'No active pharmacy store configured for this branch (A2.8).']);
            }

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
            $this->settlePayment($disp, $opts, $actor, 'B8.2');

            AuditLogger::record('create', $disp, new: [
                'number' => $disp->dispensation_number, 'rx' => $rx->id,
                'items' => count($linesData), 'store' => $store->name,
                'witness' => $witness?->name, 'by' => $actor->name,
            ], module: 'pharmacy', pageKey: 'B8.2', reason: "Dispensed {$disp->dispensation_number}");

            return $disp->load('items.batchPicks.batch', 'invoice');
        });
    }

    /** B8.3 — counter sale: no prescription, optional patient,
     *  free-text buyer name allowed. Same stock+charge machinery. */
    public function counterSale(Store $store, array $lines, ?Patient $patient, ?string $buyerName, array $opts, User $actor): Dispensation
    {
        if (empty($lines)) {
            throw ValidationException::withMessages(['lines' => 'Sale needs at least one line.']);
        }

        // Pre-verify the witness outside the transaction (denied audit
        // must persist — see dispensePrescription).
        $drugIds = array_filter(array_map(fn ($l) => (int) ($l['drug_id'] ?? 0), $lines));
        $this->verifyWitness(
            Drug::whereIn('id', $drugIds)->get()->map(fn ($d) => ['drug' => $d])->all(),
            $opts, $actor
        );

        return DB::transaction(function () use ($store, $lines, $patient, $buyerName, $opts, $actor) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail(); // V-9

            $linesData = [];
            foreach ($lines as $line) {
                $drug = isset($line['drug_id']) ? Drug::findOrFail($line['drug_id']) : null;
                $qty = (float) ($line['quantity'] ?? 0);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Quantity must be positive.']);
                }
                $linesData[] = [
                    'rx_item' => null,
                    'drug' => $drug,
                    'other_drug' => $drug ? null : (trim((string) ($line['other_drug'] ?? '')) ?: null),
                    'quantity' => $qty,
                    'quantity_unit' => $line['quantity_unit'] ?? 'unit',
                    'picks' => $this->resolvePicks($store, $drug, $line, $qty),
                    'pick_reason' => $line['pick_reason'] ?? null,
                    'counselling_note' => $line['counselling_note'] ?? null,
                ];
            }

            $witness = $this->verifyWitness($linesData, $opts, $actor);

            $disp = Dispensation::create([
                'store_id' => $store->id,
                'dispensation_number' => NumberSequence::next($store->company_id, 'DSP'),
                'patient_id' => $patient?->id,
                'buyer_name' => $patient ? null : ($buyerName ?: null),
                'pharmacist_id' => $actor->id,
                'witness_id' => $witness?->id,
                'status' => 'completed',
            ]);

            $categoryId = $patient?->patient_category_id;
            foreach ($linesData as $line) {
                $this->postItem($disp, $line, null, $store, $actor, $witness, $categoryId);
            }

            $this->settlePayment($disp, $opts, $actor, 'B8.3');

            AuditLogger::record('create', $disp, new: [
                'number' => $disp->dispensation_number, 'sale' => true,
                'items' => count($linesData), 'buyer' => $patient?->mrn ?? $buyerName,
                'witness' => $witness?->name, 'by' => $actor->name,
            ], module: 'pharmacy', pageKey: 'B8.3', reason: "Counter sale {$disp->dispensation_number}");

            return $disp->load('items.batchPicks.batch', 'invoice');
        });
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
                    foreach ($item->batchPicks()->orderBy('id')->get() as $pick) {
                        if ($left <= 0) break;
                        $take = min($left, (float) $pick->quantity);
                        $this->stock->postLocked($store, $item->drug, 'return_in', $take, $actor, [
                            'pharmacy_batch_id' => $pick->pharmacy_batch_id,
                            'return_reason_id' => $reason->id,
                            'source_type' => 'dispensation_item', 'source_id' => $item->id,
                        ]);
                        $left -= $take;
                    }
                } else {
                    $this->stock->postLocked($store, $item->drug, 'return_writeoff', $qty, $actor, [
                        'pharmacy_batch_id' => $item->batchPicks()->orderBy('id')->first()?->pharmacy_batch_id,
                        'return_reason_id' => $reason->id,
                        'source_type' => 'dispensation_item', 'source_id' => $item->id,
                    ]);
                }
            }

            $item->returned_qty = (float) $item->returned_qty + $qty;
            if ($item->returned_qty + 0.005 >= (float) $item->quantity) {
                $item->status = 'returned';
            }
            $item->save();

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
                    ]);
                    $left -= $take;
                }
                // Roll the Rx line back so it can be dispensed again.
                if ($item->prescription_item_id) {
                    $rxItem = PrescriptionItem::whereKey($item->prescription_item_id)->lockForUpdate()->first();
                    if ($rxItem) {
                        $rxItem->dispensed_qty = max(0, (float) $rxItem->dispensed_qty - $restorable);
                        $rxItem->save();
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
    public function controlledRegister(Store $store)
    {
        return ControlledDrugRegister::where('store_id', $store->id)
            ->with(['drug:id,name,strength,dosage_form_id', 'patient:id,mrn,name,surname',
                'prescriber:id,name', 'pharmacist:id,name', 'witness:id,name'])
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
            $movement = $this->stock->postLocked($store, $drug, 'dispense', $pick['quantity'], $actor, [
                'batch' => $pick['batch'],
                'source_type' => 'dispensation_item',
                'source_id' => $item->id,
            ]);

            if ($drug->controlled) { // I-10 register row, running balance.
                $balanceAfter = (float) \App\Models\PharmacyStockMovement::where('pharmacy_batch_id', $pick['batch']->id)->sum('quantity');
                ControlledDrugRegister::create([
                    'store_id' => $store->id,
                    'drug_id' => $drug->id,
                    'pharmacy_batch_id' => $pick['batch']->id,
                    'dispensation_item_id' => $item->id,
                    'pharmacy_stock_movement_id' => $movement->id,
                    'patient_id' => $disp->patient_id,
                    'prescriber_id' => $rx?->prescriber_id,
                    'pharmacist_id' => $actor->id,
                    'witness_id' => $witness?->id,
                    'type' => 'dispense',
                    'quantity' => -$pick['quantity'],
                    'balance_after' => $balanceAfter,
                ]);
            }
        }

        if ($line['substitution_reason'] ?? null) { // B8.4 — old→new audited.
            AuditLogger::record('update', $item, new: [
                'prescribed' => $rxItem?->drug?->label() ?? $rxItem?->other_drug,
                'dispensed' => $drug?->label(), 'reason' => $line['substitution_reason'],
            ], module: 'pharmacy', pageKey: 'B8.4', reason: 'Drug substituted at dispensing');
        }

        // Price + charge — snapshot at post time; unresolved → 0 flagged.
        $unitPrice = $drug ? $this->charges->priceFor($drug, $categoryId) : null;
        $item->unit_price = $unitPrice ?? 0;
        $item->line_total = $unitPrice !== null ? round($unitPrice * $item->quantity, 2) : 0;
        $item->save();
        $this->charges->postLine($disp, $item, $unitPrice);

        // Rx counter.
        if ($rxItem) {
            $rxItem->dispensed_qty = (float) $rxItem->dispensed_qty + $item->quantity;
            $rxItem->save();
        }
    }

    /** Pay-first enforcement + optional same-shot payment (the flow
     *  choice): if pharmacy.dispense_flow='pay_first' a payment covering
     *  the full invoice total is mandatory. */
    protected function settlePayment(Dispensation $disp, array $opts, User $actor, string $pageKey): void
    {
        $flow = Setting::get('pharmacy.dispense_flow', 'dispense_first');
        $pay = $opts['payment'] ?? null;
        $invoice = $disp->invoice()->first();
        if (! $invoice) {
            return;
        }

        if ($flow === 'pay_first' && ! $pay) {
            throw ValidationException::withMessages([
                'payment' => 'This facility runs pay-first dispensing — a payment is required with the dispense.',
            ]);
        }
        if ($pay) {
            $this->charges->recordPayment(
                $invoice,
                (float) ($pay['amount'] ?? 0),
                (string) ($pay['method'] ?? 'cash'),
                $actor
            );
            if ($flow === 'pay_first' && $invoice->fresh()->status !== 'paid') {
                throw ValidationException::withMessages([
                    'payment' => 'Pay-first flow needs the invoice fully covered.',
                ]);
            }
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
