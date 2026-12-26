<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Dispensation;
use App\Models\DispensationItem;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\DepositApplication;
use App\Models\DoctorProfile;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Models\InvoiceDiscount;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\NumberSequence;
use App\Models\PatientDeposit;
use App\Models\Payment;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Refund;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B9.1/B9.3 seed — the charge side of I-4. Dispensing posts an invoice
 *  in the SAME transaction as its stock movements; this service also
 *  records payments so a "pay-first" pharmacy flow can gate dispensing
 *  on invoice.status='paid'. Full cashier surfaces land with B9 —
 *  these primitives are already correct, scoped and audited. */
class ChargeService
{
    /** Resolve the chargeable unit price: latest approved effective row
     *  for the drug (+ patient category when present). NULL = no
     *  approved price — the line must still post (flagged), medication
     *  handover is never blocked by missing pricing. */
    public function priceFor(Drug $drug, ?int $patientCategoryId): ?float
    {
        $row = DrugPrice::resolve($drug->id, $patientCategoryId);

        return $row ? (float) $row->price : null;
    }

    /** The patient's active category id (drives category pricing). */
    public function patientCategoryId(?\App\Models\Patient $patient): ?int
    {
        return $patient?->patient_category_id;
    }

    /** Create/reuse the dispensation's invoice and post one line.
     *  Caller MUST hold the enclosing dispense transaction (I-4). */
    public function postLine(Dispensation $disp, DispensationItem $item, ?float $unitPrice): InvoiceItem
    {
        $invoice = $disp->invoice()->first();
        if (! $invoice) {
            $invoice = Invoice::create([
                'patient_id' => $disp->patient_id,
                'encounter_id' => $disp->encounter_id,
                'invoice_number' => NumberSequence::next($disp->company_id, 'INV'),
                'status' => 'unpaid',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'dispensation',
                'source_id' => $disp->id,
            ]);
        }

        $lineTotal = $unitPrice !== null ? round($unitPrice * (float) $item->quantity, 2) : 0.0;
        $line = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => $item->drugLabel(),
            'quantity' => $item->quantity,
            'unit_price' => $unitPrice ?? 0,
            'total' => $lineTotal,
            'source_type' => 'dispensation_item',
            'source_id' => $item->id,
            'price_unresolved' => $unitPrice === null,
        ]);

        $invoice->increment('total', $lineTotal);

        AuditLogger::record('create', $invoice, new: [
            'invoice' => $invoice->invoice_number, 'line' => $item->drugLabel(),
            'qty' => (float) $item->quantity, 'unit_price' => $unitPrice,
            'line_total' => $lineTotal, 'price_unresolved' => $unitPrice === null,
        ], module: 'pharmacy', pageKey: 'B8.2', reason: 'Dispense charge posted (I-4)');

        return $line;
    }

    /** Credit a returned dispensed line back onto the invoice (B8.5↔B9):
     *  posts a negative invoice item at the ORIGINAL charged unit price
     *  and recomputes status. An already-paid invoice stays 'paid' with
     *  paid_total > total — the refund leg lands with B9.7. */
    public function creditLine(Dispensation $disp, DispensationItem $item, float $qty, string $reasonName): ?InvoiceItem
    {
        $invoice = $disp->invoice()->first()
            ?? ($disp->prescription ? $this->rxBill($disp->prescription) : null);
        if (! $invoice || $invoice->status === 'cancelled') {
            return null;
        }

        $credit = round((float) $item->unit_price * $qty, 2);
        $line = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => "Return — {$item->drugLabel()} ({$reasonName})",
            'quantity' => -$qty,
            'unit_price' => (float) $item->unit_price,
            'total' => -$credit,
            'source_type' => 'dispensation_item',
            'source_id' => $item->id,
            'price_unresolved' => false,
        ]);

        $invoice->decrement('total', $credit);
        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $line, new: [
            'invoice' => $invoice->invoice_number, 'line' => $line->description,
            'qty' => -$qty, 'total' => -$credit, 'status' => $invoice->status,
        ], module: 'billing', pageKey: 'B8.5', reason: "Return credit {$qty} × {$item->drugLabel()}");

        return $line;
    }

    // ---------- B8.2↔B9 — the meds bill (pay-before-dispense) ----------

    /** The prescription's meds bill — posted at signing; dispensing is
     *  gated on it being settled. One bill per Rx (idempotent); every
     *  item bills a line — catalogue drugs at their approved effective
     *  price (+ patient category), free-text/unpriced at 0.00 flagged
     *  `price_unresolved` — the med is never blocked by missing pricing.
     *  A zero-total bill settles itself. Owns its own transaction so it
     *  can be raised ahead of a dispense that the gate then refuses. */
    public function billPrescription(\App\Models\Prescription $rx, User $actor): ?Invoice
    {
        $patient = $rx->encounter?->visit?->patient;
        if (! $patient) {
            return null;
        }
        if ($existing = $this->rxBill($rx)) {
            return $existing;
        }

        return DB::transaction(function () use ($rx, $patient, $actor) {
            $invoice = Invoice::create([
                'patient_id' => $patient->id,
                'encounter_id' => $rx->encounter_id,
                'invoice_number' => NumberSequence::next($rx->company_id, 'INV'),
                'status' => 'unpaid',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'prescription',
                'source_id' => $rx->id,
            ]);

            foreach ($rx->items()->with('drug')->get() as $item) {
                $price = $item->drug ? $this->priceFor($item->drug, $patient->patient_category_id) : null;
                $lineTotal = $price !== null ? round($price * (float) $item->quantity, 2) : 0.0;
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $item->drugLabel(),
                    'quantity' => $item->quantity,
                    'unit_price' => $price ?? 0,
                    'total' => $lineTotal,
                    'source_type' => 'prescription_item',
                    'source_id' => $item->id,
                    'price_unresolved' => $price === null,
                ]);
                $invoice->increment('total', $lineTotal);
            }

            $invoice = $invoice->fresh();
            if ((float) $invoice->total <= 0) {
                $invoice->forceFill(['status' => 'paid'])->save();
            }

            AuditLogger::record('create', $invoice, new: [
                'invoice' => $invoice->invoice_number, 'rx' => $rx->id,
                'lines' => $rx->items()->count(), 'total' => (float) $invoice->total,
                'patient' => $patient->mrn,
            ], module: 'billing', pageKey: 'B8.2',
                reason: "Meds bill {$invoice->invoice_number} posted on signing");

            return $invoice;
        });
    }

    /** The Rx's meds bill, if one exists. */
    public function rxBill(\App\Models\Prescription $rx): ?Invoice
    {
        return Invoice::where('source_type', 'prescription')
            ->where('source_id', $rx->id)->first();
    }

    /** Pay-before-dispense gate: a patient-papered bill must be fully
     *  paid before meds leave the shelf. Sponsor-papered = settled
     *  (the claim pays); missing or cancelled bills never block —
     *  the gate matches the consult-fee gate's semantics. */
    public function assertRxBillSettled(\App\Models\Prescription $rx): void
    {
        $invoice = $this->rxBill($rx);
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }
        if ($invoice->payer !== 'patient') {
            return;
        }
        if ($invoice->status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => "Meds bill {$invoice->invoice_number} is {$invoice->status} — "
                    .'the patient must settle it at Payments before dispensing.',
            ]);
        }
    }

    /** The unit price the signing bill charged for a prescribed item —
     *  the reference for dispense pricing, substitute credits and
     *  return credits. NULL when the item was never billed. */
    public function billedUnitPrice(\App\Models\Prescription $rx, \App\Models\PrescriptionItem $rxItem): ?float
    {
        $price = InvoiceItem::where('source_type', 'prescription_item')
            ->where('source_id', $rxItem->id)
            ->whereHas('invoice', fn ($q) => $q
                ->where('source_type', 'prescription')->where('source_id', $rx->id))
            ->orderBy('id')->value('unit_price');

        return $price !== null ? (float) $price : null;
    }

    // ---------- B5.7↔B9 — the lab bill (pay-before-collect) ----------

    /** The lab order's bill — posted when the requisition lands: one
     *  line per test at the catalogue list price snapshot (D-8).
     *  Unpriced tests post at 0 flagged `price_unresolved` — ordering
     *  is never blocked by missing pricing (F-2). One bill per order
     *  (idempotent); a zero-total bill settles itself. Caller MUST
     *  hold the order-create transaction (I-4). */
    public function billLabOrder(LabOrder $order, User $actor): ?Invoice
    {
        $patient = $order->encounter?->visit?->patient;
        if (! $patient) {
            return null;
        }
        if ($existing = $this->labBill($order)) {
            return $existing;
        }

        // Owns its transaction (a savepoint inside order-create) so a
        // lazy bill raised before the collect gate survives the
        // refusal — the patient must be able to pay it.
        return DB::transaction(function () use ($order, $patient, $actor) {
            $invoice = Invoice::create([
                'patient_id' => $patient->id,
                'encounter_id' => $order->encounter_id,
                'invoice_number' => NumberSequence::next($order->company_id, 'INV'),
                'status' => 'unpaid',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'lab_order',
                'source_id' => $order->id,
            ]);

            // Cancelled lines never charge — a lazy bill raised at a
            // legacy order's first draw only covers live tests.
            $billedPanels = [];   // A6.3 — panel_test_id → true once its
                                // flat bundle line is posted.
            foreach ($order->items()->with('test', 'panel')->where('status', '!=', 'cancelled')->get() as $item) {
                // S-9 — the invoice is a shared screen: a restricted
                // test's identity stays masked on its own charge line.
                $description = $item->test?->restricted
                    ? \App\Support\RestrictedLab::MASKED_NAME
                    : ($item->test?->name ?? 'Lab test');

                // A6.3↔A9.21 — a priced panel is ONE bundle line
                // (`lab_panel`) at the flat tariff; its components
                // post at 0 recording what the bundle delivered.
                // A price-free panel = sum of components, so the
                // lines bill at their own catalogue price and no
                // header row is needed.
                if ($item->panel_test_id && $item->panel?->price !== null) {
                    if (! isset($billedPanels[$item->panel_test_id])) {
                        $billedPanels[$item->panel_test_id] = true;
                        InvoiceItem::create([
                            'invoice_id' => $invoice->id,
                            'description' => $item->panel->name,
                            'quantity' => 1,
                            'unit_price' => (float) $item->panel->price,
                            'total' => (float) $item->panel->price,
                            'source_type' => 'lab_panel',
                            'source_id' => $item->panel_test_id,
                            'price_unresolved' => false,
                        ]);
                        $invoice->increment('total', (float) $item->panel->price);
                    }
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'description' => '↳ '.$description,
                        'quantity' => 1,
                        'unit_price' => 0,
                        'total' => 0,
                        'source_type' => 'lab_order_item',
                        'source_id' => $item->id,
                        'price_unresolved' => false,
                    ]);
                    continue;
                }

                $price = $item->test?->price !== null ? (float) $item->test->price : null;
                $lineTotal = $price ?? 0.0;
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $item->panel_test_id ? '↳ '.$description : $description,
                    'quantity' => 1,
                    'unit_price' => $price ?? 0,
                    'total' => $lineTotal,
                    'source_type' => 'lab_order_item',
                    'source_id' => $item->id,
                    'price_unresolved' => $price === null,
                ]);
                $invoice->increment('total', $lineTotal);
            }

            $invoice = $invoice->fresh();
            if ((float) $invoice->total <= 0) {
                $invoice->forceFill(['status' => 'paid'])->save();
            }

            AuditLogger::record('create', $invoice, new: [
                'invoice' => $invoice->invoice_number, 'order' => $order->id,
                'lines' => $order->items()->where('status', '!=', 'cancelled')->count(),
                'total' => (float) $invoice->total,
                'patient' => $patient->mrn,
            ], module: 'billing', pageKey: 'B5.7',
                reason: "Lab bill {$invoice->invoice_number} posted on ordering");

            return $invoice;
        });
    }

    /** The order's lab bill, if one exists. */
    public function labBill(LabOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'lab_order')
            ->where('source_id', $order->id)->first();
    }

    /** Pay-before-collect gate: a patient-papered lab bill must be
     *  fully paid before a tube is drawn. Sponsor-papered = settled;
     *  missing or cancelled bills never block — same semantics as the
     *  meds gate (assertRxBillSettled). */
    public function assertLabBillSettled(LabOrder $order): void
    {
        $invoice = $this->labBill($order);
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }
        if ($invoice->payer !== 'patient') {
            return;
        }
        if ($invoice->status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => "Lab bill {$invoice->invoice_number} is {$invoice->status} — "
                    .'the patient must settle it at Payments before any sample is drawn.',
            ]);
        }
    }

    /** F-3 — a withdrawn test's charge reverses on the order's bill:
     *  a negative line at the BILLED price (never re-resolved — D-8).
     *  On a paid bill the credit becomes a refundable balance for
     *  B9.7; on an open bill it shrinks what the cashier collects. */
    public function creditLabItem(Invoice $invoice, LabOrderItem $item, User $actor): ?InvoiceItem
    {
        $charge = InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'lab_order_item')
            ->where('source_id', $item->id)->orderBy('id')->first();
        if (! $charge) {
            return null;
        }
        // A retried cancel can't double-credit the same line.
        if (InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'lab_order_item_credit')
            ->where('source_id', $item->id)->exists()) {
            return null;
        }

        $credit = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => "Withdrawn — {$charge->description}",
            'quantity' => -(float) $charge->quantity,
            'unit_price' => (float) $charge->unit_price,
            'total' => -(float) $charge->total,
            'source_type' => 'lab_order_item_credit',
            'source_id' => $item->id,
            'price_unresolved' => false,
        ]);
        $invoice->increment('total', (float) $credit->total);

        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total + 0.005 >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $credit, new: [
            'invoice' => $invoice->invoice_number, 'line' => $credit->description,
            'total' => (float) $credit->total, 'status' => $invoice->status,
        ], module: 'billing', pageKey: 'B5.7',
            reason: 'Lab charge reversed — test withdrawn', user: $actor);

        return $credit;
    }

    /** The imaging order's bill — posted when the requisition lands:
     *  one line per study at the catalogue list price snapshot (D-8,
     *  the flat imaging_tests.price column — no pricebook). Unpriced
     *  studies post at 0 flagged `price_unresolved` — ordering is
     *  never blocked by missing pricing. One bill per order
     *  (idempotent); a zero-total bill self-settles. Caller MUST
     *  hold the order-create transaction (I-4). */
    public function billImagingOrder(ImagingOrder $order, User $actor): ?Invoice
    {
        $patient = $order->encounter?->visit?->patient;
        if ($existing = $this->imagingBill($order)) {
            return $existing;
        }

        // Owns its transaction so a lazy bill raised before the desk
        // gate survives the refusal — the patient must be able to
        // pay it. An anonymous walk-in (B7.6) gets a patient-less
        // bill like the counter sale's — the cashier resolves the
        // buyer name off the source order.
        return DB::transaction(function () use ($order, $patient, $actor) {
            $invoice = Invoice::create([
                'patient_id' => $patient?->id,
                'encounter_id' => $order->encounter_id,
                'invoice_number' => NumberSequence::next($order->company_id, 'INV'),
                'status' => 'unpaid',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'imaging_order',
                'source_id' => $order->id,
            ]);

            // Cancelled lines never charge — a lazy bill raised at a
            // legacy order's first booking only covers live studies.
            foreach ($order->items()->with('test')->where('status', '!=', 'cancelled')->get() as $item) {
                // The side keeps a left and right knee X-ray readable
                // as two distinct lines on the cashier's screen.
                $description = ($item->test?->name ?? 'Imaging study')
                    .($item->side ? " ({$item->side})" : '');
                $price = $item->test?->price !== null ? (float) $item->test->price : null;
                $lineTotal = $price ?? 0.0;
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $description,
                    'quantity' => 1,
                    'unit_price' => $price ?? 0,
                    'total' => $lineTotal,
                    'source_type' => 'imaging_order_item',
                    'source_id' => $item->id,
                    'price_unresolved' => $price === null,
                ]);
                $invoice->increment('total', $lineTotal);
            }

            $invoice = $invoice->fresh();
            if ((float) $invoice->total <= 0) {
                $invoice->forceFill(['status' => 'paid'])->save();
            }

            AuditLogger::record('create', $invoice, new: [
                'invoice' => $invoice->invoice_number, 'order' => $order->id,
                'lines' => $order->items()->where('status', '!=', 'cancelled')->count(),
                'total' => (float) $invoice->total,
                'patient' => $patient?->mrn ?? $order->buyer_name,
            ], module: 'billing', pageKey: 'B5.8',
                reason: "Imaging bill {$invoice->invoice_number} posted on ordering");

            return $invoice;
        });
    }

    /** The order's imaging bill, if one exists. */
    public function imagingBill(ImagingOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'imaging_order')
            ->where('source_id', $order->id)->first();
    }

    /** Pay-before-imaging gate: a patient-papered bill must be fully
     *  paid before the desk books or runs a study. Sponsor-papered =
     *  settled; missing or cancelled bills never block — same
     *  semantics as the lab collect gate (assertLabBillSettled). */
    public function assertImagingBillSettled(ImagingOrder $order): void
    {
        $invoice = $this->imagingBill($order);
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }
        if ($invoice->payer !== 'patient') {
            return;
        }
        if ($invoice->status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => "Imaging bill {$invoice->invoice_number} is {$invoice->status} — "
                    .'the patient must settle it at Payments before the study can proceed.',
            ]);
        }
    }

    /** F-3 — a withdrawn study's charge reverses on the order's bill:
     *  a negative line at the BILLED price (never re-resolved — D-8).
     *  Same rule as the lab credit. */
    public function creditImagingItem(Invoice $invoice, ImagingOrderItem $item, User $actor): ?InvoiceItem
    {
        $charge = InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'imaging_order_item')
            ->where('source_id', $item->id)->orderBy('id')->first();
        if (! $charge) {
            return null;
        }
        // A retried cancel can't double-credit the same line.
        if (InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'imaging_order_item_credit')
            ->where('source_id', $item->id)->exists()) {
            return null;
        }

        $credit = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => "Withdrawn — {$charge->description}",
            'quantity' => -(float) $charge->quantity,
            'unit_price' => (float) $charge->unit_price,
            'total' => -(float) $charge->total,
            'source_type' => 'imaging_order_item_credit',
            'source_id' => $item->id,
            'price_unresolved' => false,
        ]);
        $invoice->increment('total', (float) $credit->total);

        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total + 0.005 >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $credit, new: [
            'invoice' => $invoice->invoice_number, 'line' => $credit->description,
            'total' => (float) $credit->total, 'status' => $invoice->status,
        ], module: 'billing', pageKey: 'B5.8',
            reason: 'Imaging charge reversed — study withdrawn', user: $actor);

        return $credit;
    }

    // ---------- B5.9↔B9 — the procedure bill (pay-before-room) ----------

    /** The procedure order's bill — posted when the requisition lands:
     *  one line per procedure at the catalogue list price snapshot
     *  (D-8, the flat procedures.price column — no pricebook).
     *  Unpriced procedures post at 0 flagged `price_unresolved` —
     *  ordering is never blocked by missing pricing. One bill per
     *  order (idempotent); a zero-total bill self-settles. Caller
     *  MUST hold the order-create transaction (I-4). */
    public function billProcedureOrder(ProcedureOrder $order, User $actor): ?Invoice
    {
        $patient = $order->encounter?->visit?->patient;
        if ($existing = $this->procedureBill($order)) {
            return $existing;
        }

        // Owns its transaction so a lazy bill raised before the room
        // gate survives the refusal — the patient must be able to
        // pay it.
        return DB::transaction(function () use ($order, $patient, $actor) {
            $invoice = Invoice::create([
                'patient_id' => $patient?->id,
                'encounter_id' => $order->encounter_id,
                'invoice_number' => NumberSequence::next($order->company_id, 'INV'),
                'status' => 'unpaid',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'procedure_order',
                'source_id' => $order->id,
            ]);

            // Cancelled lines never charge — a lazy bill raised at a
            // legacy order's first room action only covers live
            // procedures.
            foreach ($order->items()->with('procedure')->where('status', '!=', 'cancelled')->get() as $item) {
                // The site keeps a left and right wrist suture readable
                // as two distinct lines on the cashier's screen.
                $description = ($item->procedure?->name ?? 'Procedure')
                    .($item->site ? " ({$item->site})" : '');
                $price = $item->procedure?->price !== null ? (float) $item->procedure->price : null;
                $lineTotal = $price ?? 0.0;
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $description,
                    'quantity' => 1,
                    'unit_price' => $price ?? 0,
                    'total' => $lineTotal,
                    'source_type' => 'procedure_order_item',
                    'source_id' => $item->id,
                    'price_unresolved' => $price === null,
                ]);
                $invoice->increment('total', $lineTotal);

                // B4.10↔B9 — the package: a procedure's billable kit
                // consumables charge with it, at the drug's resolved
                // price × kit default qty (patient-category scoped like
                // the Rx bill). Unpriced posts at 0 flagged — ordering
                // never blocks on missing pricing. Lines key to the
                // order ITEM (not the kit line) so a withdrawn
                // procedure credits its package too (F-3).
                foreach ($item->procedure?->consumables()
                        ->where('active', true)->where('billable', true)
                        ->with('drug')->get() ?? [] as $kit) {
                    $drug = $kit->drug;
                    $kitPrice = $drug ? $this->priceFor($drug, $patient?->patient_category_id) : null;
                    $kitQty = (float) $kit->default_qty;
                    $kitTotal = $kitPrice !== null ? round($kitPrice * $kitQty, 2) : 0.0;
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'description' => ($drug?->label() ?? 'Consumable')
                            ." — consumable · {$description}",
                        'quantity' => $kitQty,
                        'unit_price' => $kitPrice ?? 0,
                        'total' => $kitTotal,
                        'source_type' => 'procedure_order_item_consumable',
                        'source_id' => $item->id,
                        'drug_id' => $drug?->id,
                        'price_unresolved' => $kitPrice === null,
                    ]);
                    $invoice->increment('total', $kitTotal);
                }
            }

            $invoice = $invoice->fresh();
            if ((float) $invoice->total <= 0) {
                $invoice->forceFill(['status' => 'paid'])->save();
            }

            AuditLogger::record('create', $invoice, new: [
                'invoice' => $invoice->invoice_number, 'order' => $order->id,
                'lines' => $order->items()->where('status', '!=', 'cancelled')->count(),
                'total' => (float) $invoice->total,
                'patient' => $patient?->mrn,
            ], module: 'billing', pageKey: 'B5.9',
                reason: "Procedure bill {$invoice->invoice_number} posted on ordering");

            return $invoice;
        });
    }

    /** The order's procedure bill, if one exists. */
    public function procedureBill(ProcedureOrder $order): ?Invoice
    {
        return Invoice::where('source_type', 'procedure_order')
            ->where('source_id', $order->id)->first();
    }

    /** Pay-before-room gate: a patient-papered bill must be fully paid
     *  before the room schedules or starts a procedure. Sponsor-
     *  papered = settled; missing or cancelled bills never block —
     *  same semantics as the imaging gate (assertImagingBillSettled). */
    public function assertProcedureBillSettled(ProcedureOrder $order): void
    {
        $invoice = $this->procedureBill($order);
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }
        if ($invoice->payer !== 'patient') {
            return;
        }
        if ($invoice->status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => "Procedure bill {$invoice->invoice_number} is {$invoice->status} — "
                    .'the patient must settle it at Payments before the room can proceed.',
            ]);
        }
    }

    /** F-3 — a withdrawn procedure's charge reverses on the order's
     *  bill: negative lines at the BILLED price (never re-resolved —
     *  D-8), one credit per charge — the procedure line AND its
     *  billable package consumables (B4.10). Same rule as the
     *  lab/imaging credits. */
    public function creditProcedureItem(Invoice $invoice, ProcedureOrderItem $item, User $actor): ?InvoiceItem
    {
        $charges = InvoiceItem::where('invoice_id', $invoice->id)
            ->whereIn('source_type', ['procedure_order_item', 'procedure_order_item_consumable'])
            ->where('source_id', $item->id)->orderBy('id')->get();
        if ($charges->isEmpty()) {
            return null;
        }
        // A retried cancel can't double-credit the same line.
        if (InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'procedure_order_item_credit')
            ->where('source_id', $item->id)->exists()) {
            return null;
        }

        $first = null;
        foreach ($charges as $charge) {
            $credit = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => "Withdrawn — {$charge->description}",
                'quantity' => -(float) $charge->quantity,
                'unit_price' => (float) $charge->unit_price,
                'total' => -(float) $charge->total,
                'source_type' => 'procedure_order_item_credit',
                'source_id' => $item->id,
                'price_unresolved' => false,
            ]);
            $invoice->increment('total', (float) $credit->total);
            $first ??= $credit;
        }

        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total + 0.005 >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $first, new: [
            'invoice' => $invoice->invoice_number,
            'lines' => $charges->count(),
            'credited' => (float) $charges->sum('total'),
            'status' => $invoice->status,
        ], module: 'billing', pageKey: 'B5.9',
            reason: 'Procedure charge reversed — procedure withdrawn', user: $actor);

        return $first;
    }

    /** B4.10↔B9 — usage reconciliation: at `complete` (and on every
     *  record-desk materials correction while the item is `done`) the
     *  bill adjusts so net consumable charges equal what the room
     *  actually used — the package posts at kit `default_qty` on
     *  ordering, actuals come from `procedure_order_item_usages`.
     *  Deltas post SIGNED lines on the same
     *  `procedure_order_item_consumable` type (D-7: append, never
     *  rewrite) keyed by `drug_id`: an increase debits at the line's
     *  billed snapshot price (D-8) when one exists, else the drug's
     *  resolved price (patient-category scoped, unpriced at 0 flagged);
     *  a decrease credits at the billed price. A kit line flagged
     *  `billable=false` is an absorbed supply — usage still deducts
     *  stock, it just never invoices; an ad-hoc consumable (unmapped)
     *  bills too — used is used. On a paid invoice a debit re-opens a
     *  balance (part_paid); a credit leaves paid_total > total — the
     *  refundable remainder B9.7 settles. Caller holds the tx. */
    public function reconcileProcedureConsumables(ProcedureOrderItem $item, User $actor): void
    {
        $order = $item->order;
        $invoice = $order ? $this->procedureBill($order) : null;
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }

        // The usage receipt is the actuals source of truth.
        $used = $item->usages()->get()
            ->mapWithKeys(fn ($u) => [(int) $u->drug_id => (float) $u->qty_used])->all();

        $absorbed = $item->procedure?->consumables()
            ->where('active', true)->where('billable', false)
            ->pluck('drug_id')->map(fn ($id) => (int) $id)->all() ?? [];

        // Net billed per drug — the signed consumable lines.
        $lines = InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'procedure_order_item_consumable')
            ->where('source_id', $item->id)->whereNotNull('drug_id')
            ->orderBy('id')->get();
        $billedQty = [];
        $billedPrice = [];
        foreach ($lines as $l) {
            $d = (int) $l->drug_id;
            $billedQty[$d] = round(($billedQty[$d] ?? 0) + (float) $l->quantity, 3);
            if ((float) $l->quantity > 0) {
                $billedPrice[$d] = (float) $l->unit_price;
            }
        }

        $patient = $order->encounter?->visit?->patient;
        $procLabel = ($item->procedure?->name ?? 'Procedure').($item->site ? " ({$item->site})" : '');

        $adjustments = [];
        foreach (array_unique(array_merge(array_keys($used), array_keys($billedQty))) as $drugId) {
            $target = in_array($drugId, $absorbed, true) ? 0.0 : (float) ($used[$drugId] ?? 0);
            $have = (float) ($billedQty[$drugId] ?? 0);
            $delta = round($target - $have, 3);
            if (abs($delta) < 0.0005) {
                continue;
            }

            $drug = Drug::find($drugId);
            // D-8 — a billed drug keeps its snapshot price; a newly
            // billed one resolves now (unpriced posts at 0 flagged).
            $unit = $have > 0
                ? ($billedPrice[$drugId] ?? 0.0)
                : $this->priceFor($drug, $patient?->patient_category_id);
            $lineTotal = round(($unit ?? 0) * $delta, 2);
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => ($drug?->label() ?? 'Consumable')
                    ." — consumable · {$procLabel} (usage {$have} → {$target})",
                'quantity' => $delta,
                'unit_price' => $unit ?? 0,
                'total' => $lineTotal,
                'source_type' => 'procedure_order_item_consumable',
                'source_id' => $item->id,
                'drug_id' => $drugId,
                'price_unresolved' => $unit === null,
            ]);
            $invoice->increment('total', $lineTotal);
            $adjustments[] = ['drug' => $drug?->label(), 'billed' => $have,
                'used' => $target, 'delta' => $delta, 'total' => $lineTotal];
        }

        if (empty($adjustments)) {
            return;
        }

        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total + 0.005 >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $invoice, new: [
            'invoice' => $invoice->invoice_number, 'item' => $item->id,
            'adjustments' => $adjustments, 'total' => (float) $invoice->total,
            'status' => $invoice->status,
        ], module: 'billing', pageKey: 'B5.9',
            reason: "Consumable usage reconciled on {$procLabel}", user: $actor);
    }

    /** B8.4↔B9 — a substitution bills the delta on the Rx's invoice:
     *  the substitute debits at the dispense-time price and the
     *  replaced prescribed quantity credits at the ORIGINAL billed
     *  price — the bill tracks what actually left the shelf. Caller
     *  MUST hold the enclosing dispense transaction. */
    public function postSubstitutionDelta(Dispensation $disp, DispensationItem $item, \App\Models\PrescriptionItem $rxItem, ?float $unitPrice): void
    {
        $invoice = $disp->prescription ? $this->rxBill($disp->prescription) : null;
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }

        $this->postSubstitutionDeltaLines($invoice, $item, $rxItem, $unitPrice, false);
    }

    /** Dispense-cancel reversal: the substitute went back to the shelf
     *  and the prescribed remainder re-belongs to the patient. */
    public function reverseSubstitutionDelta(Dispensation $disp, DispensationItem $item, \App\Models\PrescriptionItem $rxItem): void
    {
        $invoice = $disp->prescription ? $this->rxBill($disp->prescription) : null;
        if (! $invoice || $invoice->status === 'cancelled') {
            return;
        }

        $this->postSubstitutionDeltaLines($invoice, $item, $rxItem, (float) $item->unit_price, true);
    }

    /** The paired delta lines — substitute debit ↔ prescribed credit
     *  (signs flip when reversing a cancelled dispense). */
    protected function postSubstitutionDeltaLines(Invoice $invoice, DispensationItem $item, \App\Models\PrescriptionItem $rxItem, ?float $unitPrice, bool $reverse): void
    {
        $qty = (float) $item->quantity;
        $billed = (float) (InvoiceItem::where('invoice_id', $invoice->id)
            ->where('source_type', 'prescription_item')
            ->where('source_id', $rxItem->id)
            ->orderBy('id')->value('unit_price') ?? 0);
        $debit = round($qty * ($unitPrice ?? 0), 2);
        $credit = round($qty * $billed, 2);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => ($reverse ? 'Reversed substitute — ' : 'Substitute — ').$item->drugLabel(),
            'quantity' => $reverse ? -$qty : $qty,
            'unit_price' => $unitPrice ?? 0,
            'total' => $reverse ? -$debit : $debit,
            'source_type' => 'dispensation_item',
            'source_id' => $item->id,
            'price_unresolved' => $unitPrice === null,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => ($reverse ? 'Restored — ' : 'Substituted — ').$rxItem->drugLabel(),
            'quantity' => $reverse ? $qty : -$qty,
            'unit_price' => $billed,
            'total' => $reverse ? $credit : -$credit,
            'source_type' => 'prescription_item',
            'source_id' => $rxItem->id,
            'price_unresolved' => false,
        ]);

        $invoice->increment('total', $reverse ? ($credit - $debit) : ($debit - $credit));
        $invoice = $invoice->fresh();
        $status = (float) $invoice->paid_total >= (float) $invoice->total
            ? 'paid'
            : ((float) $invoice->paid_total > 0 ? 'part_paid' : 'unpaid');
        if ($invoice->status !== $status) {
            $invoice->forceFill(['status' => $status])->save();
        }

        AuditLogger::record('create', $invoice, new: [
            'invoice' => $invoice->invoice_number, 'substitute' => $item->drugLabel(),
            'qty' => $qty, 'debit' => $debit, 'credit' => $credit,
            'reversal' => $reverse, 'status' => $status,
        ], module: 'billing', pageKey: 'B8.4', reason: $reverse
            ? "Substitution reversed — {$item->drugLabel()}"
            : "Substitution billed — {$item->drugLabel()}");
    }

    /** Record a payment against an invoice (pay-first support + B9.3
     *  collection). Rolls unpaid → part_paid → paid under a row lock
     *  (V-9). `clientRef` is the V-8 idempotency key: a replayed
     *  request returns the ORIGINAL payment, never a second row. */
    public function recordPayment(Invoice $invoice, float $amount, string $method, User $actor,
        ?string $reference = null, ?string $clientRef = null): Payment
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        // A9.6 — the method must be enabled in the invoice company's
        // settings, not merely exist in the vocabulary.
        if (! in_array($method, Payment::enabledMethods($invoice->company_id), true)) {
            throw ValidationException::withMessages(['method' => 'This payment method is not enabled.']);
        }
        if (in_array($method, Payment::referenceRequired($invoice->company_id), true) && trim((string) $reference) === '') {
            throw ValidationException::withMessages([
                'reference' => 'A transaction reference is required for this payment method.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $actor, $reference, $clientRef) {
            // V-8 — replayed request: hand back the original payment.
            if ($clientRef !== null) {
                $existing = Payment::where('invoice_id', $invoice->id)
                    ->where('client_ref', $clientRef)->first();
                if ($existing) {
                    return $existing;
                }
            }

            // F-6 — money only moves inside the cashier's open shift.
            // Lock order shift → invoice; the shift lock also serializes
            // this post against a concurrent close.
            $shift = CashierShift::where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $shift) {
                throw ValidationException::withMessages([
                    'shift' => 'You have no open cashier shift — open one before collecting (F-6).',
                ]);
            }

            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail(); // V-9

            if ($invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
            }
            if ($invoice->isSponsorBilled()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This bill sits on the sponsor — collect via the claim, not the till (B9.5).',
                ]);
            }
            // B9.12 — a covered patient's bill is the sponsor's paper:
            // the till refuses it until billing releases it there
            // (assignPayer→patient sets collect_at_till).
            if (! $invoice->collect_at_till
                && $invoice->patient?->sponsors()->current()->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This patient has current sponsor coverage — '
                        .'billing must release the bill to the till (B9.5) before it collects.',
                ]);
            }
            $due = (float) $invoice->total - (float) $invoice->paid_total;
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$due} outstanding — can't overpay the invoice.",
                ]);
            }

            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'cashier_shift_id' => $shift->id,
                'receipt_number' => NumberSequence::next($invoice->company_id, 'RCP'),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'client_ref' => $clientRef,
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            $paid = (float) $invoice->paid_total + $amount;
            $invoice->forceFill([
                'paid_total' => $paid,
                'status' => $paid + 0.005 >= (float) $invoice->total ? 'paid' : 'part_paid',
            ])->save();

            AuditLogger::record('create', $payment, new: [
                'invoice' => $invoice->invoice_number, 'amount' => $amount,
                'method' => $method, 'reference' => $reference,
                'status' => $invoice->status, 'by' => $actor->name,
            ], module: 'billing', pageKey: 'B9.3', reason: "Payment {$payment->receipt_number}");

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('payment.posted', $payment, [], $actor);

            // B9.2 gate — a settled check-in consult fee releases the
            // held triage token (no-op when nothing is held/settled).
            $this->releaseConsultGate($invoice);

            return $payment;
        });
    }

    /** V-13 — the machine collection path for a payment-gateway
     *  callback. Every cashier invariant holds (method enabled,
     *  sponsor/collect_at_till guards, due-cap, V-8 idempotency on
     *  client_ref, invoice lock, GL hook, consult-gate release) —
     *  EXCEPT F-6's open shift: a channel isn't a till, so
     *  `cashier_shift_id` stays null and `received_by` is the locked
     *  gateway service-account. A human cashier still goes through
     *  recordPayment — this is never a bypass for the desk. */
    public function recordGatewayPayment(Invoice $invoice, float $amount, string $method, User $actor,
        ?string $reference = null, ?string $clientRef = null): Payment
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        if (! in_array($method, Payment::enabledMethods($invoice->company_id), true)) {
            throw ValidationException::withMessages(['method' => 'This payment method is not enabled.']);
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $actor, $reference, $clientRef) {
            // V-8 — replayed callback: hand back the original payment.
            if ($clientRef !== null) {
                $existing = Payment::where('invoice_id', $invoice->id)
                    ->where('client_ref', $clientRef)->first();
                if ($existing) {
                    return $existing;
                }
            }

            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail(); // V-9

            if ($invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
            }
            if ($invoice->isSponsorBilled()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This bill sits on the sponsor — a gateway payment cannot settle it.',
                ]);
            }
            if (! $invoice->collect_at_till
                && $invoice->patient?->sponsors()->current()->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This patient has current sponsor coverage — the gateway cannot take this bill.',
                ]);
            }
            $due = (float) $invoice->total - (float) $invoice->paid_total;
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$due} outstanding — the callback overpays the invoice.",
                ]);
            }

            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'cashier_shift_id' => null,          // a channel, not a till (F-6 binds humans)
                'receipt_number' => NumberSequence::next($invoice->company_id, 'RCP'),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'client_ref' => $clientRef,
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            $paid = (float) $invoice->paid_total + $amount;
            $invoice->forceFill([
                'paid_total' => $paid,
                'status' => $paid + 0.005 >= (float) $invoice->total ? 'paid' : 'part_paid',
            ])->save();

            AuditLogger::record('create', $payment, new: [
                'invoice' => $invoice->invoice_number, 'amount' => $amount,
                'method' => $method, 'reference' => $reference,
                'status' => $invoice->status, 'via' => 'gateway',
            ], module: 'billing', pageKey: 'B9.3',
                reason: "Payment {$payment->receipt_number} (gateway callback)");

            app(\App\Services\GlService::class)->postFor('payment.posted', $payment, [], $actor);
            $this->releaseConsultGate($invoice);

            return $payment;
        });
    }

    /** Reverse a posted payment (F-1 — never delete; U-2 — reason
     *  mandatory). Z-4: the collector can't reverse their own receipt —
     *  a different user must do it. Rolls the invoice balance back. */
    public function reversePayment(Payment $payment, string $reason, User $actor): Payment
    {
        // Z-4 pre-check OUTSIDE the transaction — a denied audit written
        // inside a transaction that then rolls back would vanish with
        // it (received_by is immutable, so the pre-check is exact).
        if ((int) $payment->received_by === (int) $actor->id) {
            AuditLogger::record('denied', $payment, new: [
                'capability' => 'void', 'reason' => 'Self-reversal of own receipt (Z-4)',
            ], module: 'billing', pageKey: 'B9.3', user: $actor);
            throw ValidationException::withMessages([
                'payment' => 'You cannot reverse a receipt you collected — a second user must do it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($payment, $reason, $actor) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail(); // V-9
            // F-6 — closed shifts are read-only: a bound receipt can't
            // unwind once its till session closed.
            if ($payment->cashier_shift_id) {
                $shift = CashierShift::whereKey($payment->cashier_shift_id)->lockForUpdate()->first();
                if (! $shift?->isOpen()) {
                    throw ValidationException::withMessages([
                        'payment' => "That receipt belongs to a {$shift->status} shift — read-only (F-6).",
                    ]);
                }
            }
            $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();

            if ($payment->status === 'reversed') {
                throw ValidationException::withMessages(['payment' => 'Already reversed.']);
            }
            if ((int) $payment->received_by === (int) $actor->id) {
                throw ValidationException::withMessages([
                    'payment' => 'You cannot reverse a receipt you collected — a second user must do it (Z-4).',
                ]);
            }

            $old = [
                'status' => $payment->status,
                'paid_total' => (float) $invoice->paid_total,
                'invoice_status' => $invoice->status,
            ];

            $payment->forceFill(['status' => 'reversed', 'reversed_reason' => $reason])->save();

            $paid = max(0.0, (float) $invoice->paid_total - (float) $payment->amount);
            if ($invoice->status !== 'cancelled') {
                $invoice->forceFill([
                    'paid_total' => $paid,
                    'status' => $paid + 0.005 >= (float) $invoice->total
                        ? 'paid' : ($paid > 0 ? 'part_paid' : 'unpaid'),
                ])->save();
            } else {
                $invoice->forceFill(['paid_total' => $paid])->save();
            }

            AuditLogger::record('reverse', $payment, old: $old, new: [
                'status' => 'reversed', 'reversed_reason' => $reason,
                'paid_total' => $paid, 'invoice_status' => $invoice->status,
            ], module: 'billing', pageKey: 'B9.3', reason: $reason, user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('payment.reversed', $payment, ['reason' => $reason], $actor);

            return $payment;
        });
    }

    // ---------------- B9.7 — refunds ----------------

    /** Money held above the billed total — the refundable credit a
     *  return (B8.5↔B9 creditLine) leaves behind. A paid invoice with
     *  paid_total == total owes nothing: unwinding that is a receipt
     *  reversal (B9.3), not a refund. */
    public function refundableBalance(Invoice $invoice): float
    {
        return max(0.0, (float) $invoice->paid_total - (float) $invoice->total);
    }

    /** Pay the credit balance back to the patient. Caps at the
     *  refundable amount, needs a mandatory reason, uses the same
     *  method/reference vocabulary as collection, and `clientRef` is
     *  the V-8 idempotency key (replay returns the ORIGINAL refund). */
    public function issueRefund(Invoice $invoice, float $amount, string $method, string $reason, User $actor,
        ?string $reference = null, ?string $clientRef = null): Refund
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        // A9.6 — enabled set + reference flags are per-company config.
        if (! in_array($method, Payment::enabledMethods($invoice->company_id), true)) {
            throw ValidationException::withMessages(['method' => 'This refund method is not enabled.']);
        }
        if (in_array($method, Payment::referenceRequired($invoice->company_id), true) && trim((string) $reference) === '') {
            throw ValidationException::withMessages([
                'reference' => 'A transaction reference is required for this refund method.',
            ]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A refund reason is mandatory.']);
        }

        // V-8 — replayed request: hand back the original refund.
        if ($clientRef !== null) {
            $existing = Refund::where('invoice_id', $invoice->id)
                ->where('client_ref', $clientRef)->first();
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $reason, $actor, $reference, $clientRef) {
            // F-6 — a refund is money out of the drawer; it binds to the
            // issuer's open shift (lock order shift → invoice).
            $shift = CashierShift::where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $shift) {
                throw ValidationException::withMessages([
                    'shift' => 'You have no open cashier shift — open one before refunding (F-6).',
                ]);
            }

            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail(); // V-9

            $refundable = $this->refundableBalance($invoice);
            if ($refundable <= 0.005) {
                throw ValidationException::withMessages([
                    'invoice' => 'No credit balance — to unwind a settled invoice, reverse the receipt instead.',
                ]);
            }
            if ($amount > $refundable + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$refundable} refundable on this invoice.",
                ]);
            }

            $refund = Refund::create([
                'invoice_id' => $invoice->id,
                'cashier_shift_id' => $shift->id,
                'refund_number' => NumberSequence::next($invoice->company_id, 'RFD'),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'client_ref' => $clientRef,
                'reason' => $reason,
                'status' => 'posted',
                'refunded_by' => $actor->id,
                'refunded_at' => now(),
            ]);

            $old = ['paid_total' => (float) $invoice->paid_total, 'status' => $invoice->status];
            $this->rollPaidStatus($invoice, (float) $invoice->paid_total - $amount);

            AuditLogger::record('create', $refund, old: $old, new: [
                'refund' => $refund->refund_number, 'invoice' => $invoice->invoice_number,
                'amount' => $amount, 'method' => $method, 'reference' => $reference,
                'paid_total' => (float) $invoice->fresh()->paid_total,
                'status' => $invoice->fresh()->status, 'by' => $actor->name,
            ], module: 'billing', pageKey: 'B9.7', reason: $reason, user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('refund.issued', $invoice, [
                'amount' => $amount,
                'method' => $method,
                'reason' => $reason,
            ], $actor);

            return $refund;
        });
    }

    /** Reverse a posted refund (F-1 — never delete; U-2 — reason
     *  mandatory). Z-4: the issuer can't reverse their own refund — a
     *  second user must do it. Restores the invoice credit balance. */
    public function reverseRefund(Refund $refund, string $reason, User $actor): Refund
    {
        // Z-4 pre-check OUTSIDE the transaction so the denied audit
        // survives (refunded_by is immutable — the check is exact).
        if ((int) $refund->refunded_by === (int) $actor->id) {
            AuditLogger::record('denied', $refund, new: [
                'capability' => 'void', 'reason' => 'Self-reversal of own refund (Z-4)',
            ], module: 'billing', pageKey: 'B9.7', user: $actor);
            throw ValidationException::withMessages([
                'refund' => 'You cannot reverse a refund you issued — a second user must do it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($refund, $reason, $actor) {
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail(); // V-9
            // F-6 — closed shifts are read-only.
            if ($refund->cashier_shift_id) {
                $shift = CashierShift::whereKey($refund->cashier_shift_id)->lockForUpdate()->first();
                if (! $shift?->isOpen()) {
                    throw ValidationException::withMessages([
                        'refund' => "That voucher belongs to a {$shift->status} shift — read-only (F-6).",
                    ]);
                }
            }
            $invoice = Invoice::whereKey($refund->invoice_id)->lockForUpdate()->firstOrFail();

            if ($refund->status === 'reversed') {
                throw ValidationException::withMessages(['refund' => 'Already reversed.']);
            }
            if ((int) $refund->refunded_by === (int) $actor->id) {
                throw ValidationException::withMessages([
                    'refund' => 'You cannot reverse a refund you issued — a second user must do it (Z-4).',
                ]);
            }

            $old = [
                'status' => $refund->status,
                'paid_total' => (float) $invoice->paid_total,
                'invoice_status' => $invoice->status,
            ];

            $refund->forceFill([
                'status' => 'reversed',
                'reversed_reason' => $reason,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
            ])->save();

            $this->rollPaidStatus($invoice, (float) $invoice->paid_total + (float) $refund->amount);

            AuditLogger::record('reverse', $refund, old: $old, new: [
                'status' => 'reversed', 'reversed_reason' => $reason,
                'paid_total' => (float) $invoice->fresh()->paid_total,
                'invoice_status' => $invoice->fresh()->status,
            ], module: 'billing', pageKey: 'B9.7', reason: $reason, user: $actor);

            return $refund;
        });
    }

    // ================= B9 closeout =================

    /** F-2 — the chargeable unit price for a catalogue service: latest
     *  approved effective row (+ patient category when present).
     *  NULL = unresolved — the line posts at 0.00 flagged. */
    public function priceForService(\App\Models\ServiceItem $item, ?int $patientCategoryId): ?float
    {
        $row = \App\Models\ServiceItemPrice::resolve($item->id, $patientCategoryId);

        return $row ? (float) $row->price : null;
    }

    /** B9.1 — manual invoice. Lines are catalogue picks (price resolved
     *  server-side — F-2, client prices ignored) or free-text charges
     *  (explicit unit_price — F-4 needs the invoice-level reason). */
    public function createManualInvoice(array $data, User $actor): Invoice
    {
        return DB::transaction(function () use ($data, $actor) {
            $patient = \App\Models\Patient::whereKey($data['patient_id'])->lockForUpdate()->firstOrFail();

            $invoice = Invoice::create([
                'patient_id' => $patient->id,
                'invoice_number' => NumberSequence::next($patient->company_id, 'INV'),
                'status' => 'unpaid',
                'payer' => 'patient',
                'total' => 0,
                'paid_total' => 0,
                'source_type' => 'manual',
                'source_id' => $actor->id,
            ]);

            $invoice->refresh();
            foreach ($data['lines'] as $line) {
                $this->postManualLine($invoice, $line, $patient->patient_category_id);
            }

            AuditLogger::record('create', $invoice, new: [
                'invoice' => $invoice->invoice_number, 'patient' => $patient->mrn,
                'lines' => count($data['lines']), 'total' => (float) $invoice->fresh()->total,
            ], module: 'billing', pageKey: 'B9.1',
                reason: 'Manual bill: '.mb_substr((string) $data['reason'], 0, 200));

            return $invoice->fresh();
        });
    }

    /** B9.1 — add a line to an open bill (F-1: appending is a new ledger
     *  row, not an edit; clinical-sourced lines are never touched — F-3). */
    public function addInvoiceLine(Invoice $invoice, array $line, string $reason, User $actor): InvoiceItem
    {
        return DB::transaction(function () use ($invoice, $line, $reason, $actor) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'invoice' => "This invoice is {$invoice->status} — it takes no new charges.",
                ]);
            }

            $old = (float) $invoice->total;
            $item = $this->postManualLine($invoice, $line, $invoice->patient?->patient_category_id);

            AuditLogger::record('update', $invoice, old: ['total' => $old], new: [
                'line' => $item->description, 'line_total' => (float) $item->total,
                'total' => (float) $invoice->fresh()->total,
            ], module: 'billing', pageKey: 'B9.1',
                reason: 'Line added: '.mb_substr($reason, 0, 200), user: $actor);

            return $item;
        });
    }

    /** The shared manual-line poster: catalogue rows resolve F-2
     *  (client price discarded); free rows carry an explicit price.
     *  $priceOverride/$descriptionOverride are internal-only — B9.2's
     *  per-doctor consult fee uses them; HTTP callers can't reach them. */
    protected function postManualLine(Invoice $invoice, array $line, ?int $categoryId,
        ?float $priceOverride = null, ?string $descriptionOverride = null): InvoiceItem
    {
        if (! empty($line['package_id'])) {
            return $this->postPackageLines($invoice, (int) $line['package_id'], $line, $categoryId);
        }

        if (! empty($line['service_item_id'])) {
            $svc = \App\Models\ServiceItem::whereKey($line['service_item_id'])->firstOrFail();
            $price = $priceOverride ?? $this->priceForService($svc, $categoryId);
            $description = $descriptionOverride ?? $svc->name;
            $unitPrice = $price ?? 0;
            $unresolved = $price === null;
            $serviceItemId = $svc->id;
        } else {
            $description = mb_substr(trim((string) ($line['description'] ?? '')), 0, 200);
            if ($description === '') {
                throw ValidationException::withMessages(['lines' => 'Every line needs a service or a description.']);
            }
            $unitPrice = round((float) ($line['unit_price'] ?? -1), 2);
            if ($unitPrice < 0) {
                throw ValidationException::withMessages(['lines' => "Free-text line “{$description}” needs a unit price."]);
            }
            $unresolved = false;
            $serviceItemId = null;
        }

        $qty = (float) ($line['quantity'] ?? 0);
        if ($qty <= 0) {
            throw ValidationException::withMessages(['lines' => 'Line quantity must be positive.']);
        }
        $qty = min($qty, 99999);

        $item = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => $description,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'total' => round($unitPrice * $qty, 2),
            'source_type' => 'manual',
            'source_id' => $invoice->id,
            'service_item_id' => $serviceItemId,
            'billing_tag' => $line['billing_tag'] ?? null,
            'price_unresolved' => $unresolved,
        ]);
        $invoice->increment('total', (float) $item->total);

        return $item;
    }

    /** A9.21 — charge a package: ONE priced header line (the package's
     *  flat price, or the sum of components' resolved tariffs when the
     *  package carries none — F-2, resolved server-side) plus a
     *  zero-price detail row per component recording what the bundle
     *  delivered. Every row carries `package_id`; the header is
     *  source 'package', components 'package_item'. */
    protected function postPackageLines(Invoice $invoice, int $packageId, array $line, ?int $categoryId): InvoiceItem
    {
        $package = \App\Models\Package::with('items.serviceItem')->find($packageId);
        if (! $package || ! $package->active) {
            throw ValidationException::withMessages(['lines' => 'That package is no longer available.']);
        }
        if ($package->items->isEmpty()) {
            throw ValidationException::withMessages(['lines' => "Package “{$package->name}” has no components."]);
        }

        $qty = min(max((float) ($line['quantity'] ?? 0), 0), 99999);
        if ($qty <= 0) {
            throw ValidationException::withMessages(['lines' => 'Line quantity must be positive.']);
        }

        $resolved = $package->items->mapWithKeys(fn ($i) => [
            $i->id => $this->priceForService($i->serviceItem, $categoryId),
        ]);
        $worth = $package->items->sum(fn ($i) => ($resolved[$i->id] ?? 0) * (float) $i->quantity);

        $header = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => $package->name,
            'quantity' => $qty,
            'unit_price' => $package->price !== null ? (float) $package->price : round($worth, 2),
            'total' => round(($package->price !== null ? (float) $package->price : $worth) * $qty, 2),
            'source_type' => 'package',
            'source_id' => $package->id,
            'package_id' => $package->id,
            'billing_tag' => $line['billing_tag'] ?? null,
            // A priced package is never unresolved; a worth-priced one
            // flags when a component's tariff couldn't resolve.
            'price_unresolved' => $package->price === null && $resolved->contains(null),
        ]);
        $invoice->increment('total', (float) $header->total);

        foreach ($package->items as $component) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => '↳ '.$component->serviceItem?->name.' ×'.(float) $component->quantity,
                'quantity' => round((float) $component->quantity * $qty, 2),
                'unit_price' => 0,
                'total' => 0,
                'source_type' => 'package_item',
                'source_id' => $component->id,
                'service_item_id' => $component->service_item_id,
                'package_id' => $package->id,
                'price_unresolved' => false,
            ]);
        }

        return $header;
    }

    /** B9.2 — auto-charge hook: registration fires at check-in, consult
     *  at consultation start, consult_checkin at check-in (the
     *  pay-before-doctor consult fee). Reuses the visit's invoice; the
     *  `billing_tag` unique makes a repeated call a no-op (a visit is
     *  billed once per event). Silent no-op when nothing is armed.
     *  For 'consult' and 'consult_checkin' the doctor's own fee wins
     *  over the catalogue tariff: the booked snapshot when the visit's
     *  appointment was with this doctor (D-8), else the live profile
     *  fee (a covering doctor or a walk-in); null falls back to the
     *  armed item's tariff. */
    public function postAutoCharge(Visit $visit, string $tag, User $actor, ?DoctorProfile $doctor = null): ?InvoiceItem
    {
        $svc = \App\Models\ServiceItem::forTrigger($tag);
        if (! $svc) {
            return null;
        }

        // The caller's transaction wraps check-in/consult — the invoice
        // create + line post live inside it (I-4 shape).
        $invoice = Invoice::where('visit_id', $visit->id)->lockForUpdate()->first()
            ?? Invoice::create([
                'patient_id' => $visit->patient_id,
                'visit_id' => $visit->id,
                'invoice_number' => NumberSequence::next($visit->company_id, 'INV'),
                'status' => 'unpaid', 'payer' => 'patient',
                'total' => 0, 'paid_total' => 0,
                'source_type' => 'visit', 'source_id' => $visit->id,
            ]);
        $invoice->refresh();

        if ($invoice->items()->where('billing_tag', $tag)->exists()) {
            return null; // already billed — the tag dedupes the event.
        }

        // The doctor's own fee wins for consult charges — booked
        // snapshot when the appointment was theirs (D-8), live fee for
        // a covering doctor or walk-in; null leaves the tariff to
        // price it. Applies to 'consult' (at consult start) and
        // 'consult_checkin' (the pay-before-doctor variant).
        $fee = null;
        if (in_array($tag, ['consult', 'consult_checkin'], true) && $doctor) {
            $booked = $visit->appointment?->doctor_profile_id === $doctor->id
                ? $visit->appointment->consultation_fee
                : null;
            $fee = $booked ?? $doctor->consultation_fee;
        }
        $doctorFee = $fee !== null ? (float) $fee : null;

        $item = $this->postManualLine($invoice,
            ['service_item_id' => $svc->id, 'quantity' => 1, 'billing_tag' => $tag],
            $visit->patient?->patient_category_id,
            $doctorFee,
            $doctorFee !== null ? "{$svc->name} — {$doctor->name}" : null);

        AuditLogger::record('create', $item, new: [
            'invoice' => $invoice->invoice_number, 'tag' => $tag,
            'service' => $svc->name, 'total' => (float) $item->total,
            'price_source' => $doctorFee !== null ? 'doctor_fee'
                : ($item->price_unresolved ? 'unresolved' : 'tariff'),
        ], module: 'billing', pageKey: 'B9.2',
            reason: "Auto-billed {$tag} fee on {$visit->visit_number}");

        return $item;
    }

    // ---------- B9.2 — pay-before-triage gate ----------

    /** True while an armed check-in consult fee is still collectable
     *  from the patient's own pocket: a 'consult_checkin' line with
     *  money on it sits on a patient-papered invoice that isn't
     *  settled. Zero-amount lines and unarmed catalogues never hold
     *  anyone — the queue only waits for a real bill. */
    public function consultFeeOutstanding(Visit $visit): bool
    {
        $invoice = Invoice::where('visit_id', $visit->id)->first();
        if (! $invoice || $invoice->payer !== 'patient') {
            return false;
        }
        if (! $invoice->items()->where('billing_tag', 'consult_checkin')
            ->where('total', '>', 0)->exists()) {
            return false;
        }

        return (float) $invoice->paid_total + 0.005 < (float) $invoice->total;
    }

    /** Release — every settlement path calls this (receipt, deposit,
     *  sponsor papering, discount approval). Issues the deferred
     *  triage token once nothing collectable gates it; a visit that
     *  already moved past triage is left alone. */
    public function releaseConsultGate(Invoice $invoice): void
    {
        $visit = $invoice->visit;
        if (! $visit || $visit->status !== 'waiting_triage') {
            return;
        }
        if ($this->consultFeeOutstanding($visit)) {
            return;
        }

        app(\App\Services\VisitService::class)->ensureEntryToken($visit);
    }

    // ---------- B9.5 — sponsor billing ----------

    /** Re-point an untouched bill at the patient's current coverage —
     *  credit billing. Locked once money moved or a claim exists
     *  (re-papering a collected invoice is a reversal+refund path). */
    public function assignPayer(Invoice $invoice, string $payer, ?\App\Models\PatientSponsor $link, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $payer, $link, $actor) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! in_array($payer, Invoice::PAYERS, true)) {
                throw ValidationException::withMessages(['payer' => 'Unknown payer.']);
            }
            if ($invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
            }
            if ((float) $invoice->paid_total > 0.005) {
                throw ValidationException::withMessages([
                    'payer' => 'Money already moved on this bill — re-paper it via reversal/refund.',
                ]);
            }
            if ($invoice->claim()->exists()) {
                throw ValidationException::withMessages([
                    'payer' => 'A claim already references this invoice — the payer is locked.',
                ]);
            }
            if ($payer === 'sponsor') {
                if (! $link || (int) $link->patient_id !== (int) $invoice->patient_id) {
                    throw ValidationException::withMessages([
                        'patient_sponsor_id' => 'That coverage does not belong to this patient.',
                    ]);
                }
                if (! $link->isCurrent()) {
                    throw ValidationException::withMessages([
                        'patient_sponsor_id' => 'That sponsor coverage is not in force.',
                    ]);
                }
            }

            $old = ['payer' => $invoice->payer, 'coverage' => $invoice->patient_sponsor_id];
            $invoice->forceFill([
                'payer' => $payer,
                'patient_sponsor_id' => $payer === 'sponsor' ? $link->id : null,
                // B9.12 — "Return to patient" IS the release that lets a
                // covered bill reach the till; sponsor-papering takes it
                // back off the cashier's desk entirely.
                'collect_at_till' => $payer === 'patient',
            ])->save();

            AuditLogger::record('update', $invoice, old: $old, new: [
                'payer' => $payer, 'coverage' => $link?->sponsor?->name,
            ], module: 'billing', pageKey: 'B9.5',
                reason: $payer === 'sponsor'
                    ? "Bill assigned to {$link->sponsor?->name} (credit)"
                    : 'Bill released to the patient at the till', user: $actor);

            // A sponsor-papered consult bill isn't the patient's to
            // pay — release the triage gate if it was held.
            $this->releaseConsultGate($invoice);

            return $invoice->fresh();
        });
    }

    // ---------- B9.6 — discounts / waivers ----------

    /** Request a discount or waiver (F-4: cap + reason; approval lands
     *  the ledger leg). Percent caps at 100 — a waiver may still reach
     *  the full open total at approval time. */
    public function requestDiscount(Invoice $invoice, string $kind, string $mode, float $value, string $reason, User $actor): InvoiceDiscount
    {
        if (! in_array($kind, InvoiceDiscount::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Unknown kind.']);
        }
        if (! in_array($mode, InvoiceDiscount::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Unknown mode.']);
        }
        if ($mode === 'percent' && ($value <= 0 || $value > 100)) {
            throw ValidationException::withMessages(['value' => 'Percent must be between 0 and 100.']);
        }
        if ($mode === 'amount' && $value <= 0) {
            throw ValidationException::withMessages(['value' => 'Amount must be positive.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is mandatory (F-4).']);
        }

        return DB::transaction(function () use ($invoice, $kind, $mode, $value, $reason, $actor) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'invoice' => "This invoice is {$invoice->status} — no discounts apply.",
                ]);
            }

            $discount = InvoiceDiscount::create([
                'invoice_id' => $invoice->id,
                'kind' => $kind, 'mode' => $mode, 'value' => $value,
                'reason' => mb_substr(trim($reason), 0, 300),
                'status' => 'pending', 'requested_by' => $actor->id,
            ]);

            AuditLogger::record('create', $discount, new: [
                'invoice' => $invoice->invoice_number, 'kind' => $kind,
                'mode' => $mode, 'value' => $value,
            ], module: 'billing', pageKey: 'B9.6',
                reason: mb_substr(trim($reason), 0, 250), user: $actor);

            return $discount;
        });
    }

    /** Approve → the negative ledger line posts (F-1/F-10: the bill's
     *  total drops via an item, never an update). Z-4: the approver
     *  must not be the requester — denied audited OUTSIDE the tx. */
    public function approveDiscount(InvoiceDiscount $discount, ?string $note, User $actor): InvoiceDiscount
    {
        if ((int) $discount->requested_by === (int) $actor->id) {
            AuditLogger::record('denied', $discount, new: [
                'capability' => 'approve', 'reason' => 'Self-approval of own discount (Z-4)',
            ], module: 'billing', pageKey: 'B9.6', user: $actor);
            throw ValidationException::withMessages([
                'discount' => 'You cannot approve a discount you requested (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($discount, $note, $actor) {
            $discount = InvoiceDiscount::whereKey($discount->id)->lockForUpdate()->firstOrFail();
            if (! $discount->isPending()) {
                throw ValidationException::withMessages([
                    'discount' => "This {$discount->kind} is already {$discount->status}.",
                ]);
            }
            $invoice = Invoice::whereKey($discount->invoice_id)->lockForUpdate()->firstOrFail();
            if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'invoice' => "This invoice is {$invoice->status} — no discounts apply.",
                ]);
            }

            $open = (float) $invoice->total;
            $amount = $discount->mode === 'percent'
                ? round($open * (float) $discount->value / 100, 2)
                : round((float) $discount->value, 2);
            $amount = min($amount, $open);
            if ($amount <= 0.005) {
                throw ValidationException::withMessages(['amount' => 'Nothing left to discount.']);
            }

            $line = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => ucfirst($discount->kind).' — '.mb_substr($discount->reason, 0, 150),
                'quantity' => -1, 'unit_price' => $amount, 'total' => -$amount,
                'source_type' => 'invoice_discount', 'source_id' => $discount->id,
                'price_unresolved' => false,
            ]);
            $invoice->decrement('total', $amount);
            $invoice = $invoice->fresh();
            $this->rollPaidStatus($invoice, (float) $invoice->paid_total);

            $discount->forceFill([
                'status' => 'approved', 'amount' => $amount,
                'approved_by' => $actor->id, 'decided_at' => now(),
                'decision_note' => $note ? mb_substr($note, 0, 300) : null,
                'invoice_item_id' => $line->id,
            ])->save();

            AuditLogger::record('approve', $discount, new: [
                'invoice' => $invoice->invoice_number, 'amount' => $amount,
                'new_total' => (float) $invoice->total,
            ], module: 'billing', pageKey: 'B9.6',
                reason: $note ?: "Approved {$discount->kind}", user: $actor);

            // A full waiver settles a held consult fee — release the
            // triage gate when the balance drops to zero.
            $this->releaseConsultGate($invoice);

            return $discount->fresh();
        });
    }

    public function rejectDiscount(InvoiceDiscount $discount, string $note, User $actor): InvoiceDiscount
    {
        if (trim($note) === '') {
            throw ValidationException::withMessages(['note' => 'A rejection note is required.']);
        }

        return DB::transaction(function () use ($discount, $note, $actor) {
            $discount = InvoiceDiscount::whereKey($discount->id)->lockForUpdate()->firstOrFail();
            if (! $discount->isPending()) {
                throw ValidationException::withMessages([
                    'discount' => "This {$discount->kind} is already {$discount->status}.",
                ]);
            }
            $discount->forceFill([
                'status' => 'rejected', 'approved_by' => $actor->id,
                'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 300),
            ])->save();

            AuditLogger::record('update', $discount, new: ['status' => 'rejected'],
                module: 'billing', pageKey: 'B9.6', reason: mb_substr($note, 0, 250), user: $actor);

            return $discount;
        });
    }

    // ---------- B9.4 — claim preparation ----------

    /** Prepare the claim shell over a set of sponsor-billed invoices —
     *  one paper per coverage link (B9.12). Accepts a single Invoice or
     *  an iterable of ids/invoices; every bill must ride the SAME
     *  patient_sponsor coverage and be claim-free. */
    public function prepareClaim(Invoice|iterable $invoices, ?string $notes, User $actor): InsuranceClaim
    {
        return DB::transaction(function () use ($invoices, $notes, $actor) {
            $ids = $invoices instanceof Invoice
                ? [$invoices->id]
                : collect($invoices)->map(fn ($i) => $i instanceof Invoice ? $i->id : $i)->all();

            $set = Invoice::whereIn('id', $ids)->lockForUpdate()->orderBy('id')->get();
            if ($set->isEmpty()) {
                throw ValidationException::withMessages(['invoices' => 'Nothing to claim.']);
            }
            foreach ($set as $invoice) {
                if (! $invoice->isSponsorBilled()) {
                    throw ValidationException::withMessages([
                        'invoice' => "Only sponsor-billed invoices can be claimed — {$invoice->invoice_number} is patient-papered (B9.5).",
                    ]);
                }
                if ($invoice->status === 'cancelled') {
                    throw ValidationException::withMessages(['invoice' => "Invoice {$invoice->invoice_number} is cancelled."]);
                }
                if ($invoice->claim()->exists()) {
                    throw ValidationException::withMessages(['invoice' => "A claim already covers {$invoice->invoice_number}."]);
                }
            }
            if ($set->pluck('patient_sponsor_id')->unique()->count() !== 1) {
                throw ValidationException::withMessages([
                    'invoices' => 'One claim paper covers one coverage link — this set mixes sponsors.',
                ]);
            }

            $link = $set->first()->patientSponsor;
            $total = (float) $set->sum('total');

            // B11.1 — an armed sponsor carries its covering pre-auth
            // onto the paper; the gate itself holds at submission.
            $claims = app(ClaimService::class);
            $preauth = $link?->sponsor?->requires_preauth && $link
                ? $claims->coveringPreauth($link, $total) : null;

            $claim = InsuranceClaim::create([
                'claim_number' => NumberSequence::next($set->first()->company_id, 'CLM'),
                'patient_id' => $set->first()->patient_id,
                'patient_sponsor_id' => $link?->id,
                'sponsor_id' => $link?->sponsor_id,
                'preauth_id' => $preauth?->id,
                'amount' => $total,
                // D5 — advisory flag: the set runs past the coverage
                // limit. It never blocks; B11 records it.
                'exceeds_limit' => $link?->coverage_limit !== null
                    && $total > (float) $link->coverage_limit,
                'status' => 'draft', 'prepared_by' => $actor->id,
                'notes' => $notes ? mb_substr(trim($notes), 0, 500) : null,
            ]);
            $set->each(fn (Invoice $i) => $i->forceFill(['insurance_claim_id' => $claim->id])->save());

            $claims->postClaimEvent($claim, 'prepared',
                'Drafted over '.$set->count().' bill(s)', $actor);

            AuditLogger::record('create', $claim, new: [
                'claim' => $claim->claim_number,
                'invoices' => $set->pluck('invoice_number')->all(),
                'sponsor' => $link?->sponsor?->name, 'amount' => (float) $claim->amount,
            ], module: 'billing', pageKey: 'B9.4', reason: 'Claim prepared', user: $actor);

            return $claim;
        });
    }

    public function submitClaim(InsuranceClaim $claim, User $actor): InsuranceClaim
    {
        $claims = app(ClaimService::class);

        // B11.1 — the pre-auth gate runs BEFORE the transaction so the
        // denied audit survives the rollback. Live amount, unlocked
        // estimate — the tx re-derives and re-verifies under locks.
        $estimate = (float) $claim->invoices()->where('status', '!=', 'cancelled')->sum('total');
        $gate = $claims->assertPreauthFor($claim, $estimate, $actor);

        return DB::transaction(function () use ($claim, $actor, $claims, $gate) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (! $claim->isDraft()) {
                throw ValidationException::withMessages(['claim' => "This claim is already {$claim->status}."]);
            }
            // Amount re-derives at submission from the live bills riding
            // the claim — discounts since drafting are honest (F-10,
            // never the typed figure); cancelled bills drop out.
            $amount = (float) $claim->invoices()->where('status', '!=', 'cancelled')
                ->lockForUpdate()->sum('total');
            if ($amount <= 0) {
                throw ValidationException::withMessages(['claim' => 'No live bills ride on this claim.']);
            }

            // B11.1 — re-verify inside the tx: headroom may have moved
            // between the pre-check and the lock. Re-checks the gate
            // when the sponsor is armed; stamps the covering pre-auth.
            if ($gate) {
                $preauth = $claims->coveringPreauth($claim->patientSponsor, $amount, $claim->id);
                if (! $preauth) {
                    throw ValidationException::withMessages([
                        'preauth' => 'The covering pre-auth no longer has headroom for this amount.',
                    ]);
                }
                $claim->forceFill(['preauth_id' => $preauth->id]);
            }

            $claim->forceFill([
                'status' => 'submitted', 'amount' => $amount,
                'submitted_by' => $actor->id, 'submitted_at' => now(),
            ])->save();

            $claims->postClaimEvent($claim, 'submitted',
                "Submitted to {$claim->sponsor?->name}".($claim->preauth_id ? " under pre-auth {$claim->preauth?->preauth_number}" : ''),
                $actor);

            AuditLogger::record('update', $claim, old: ['status' => 'draft'], new: [
                'status' => 'submitted', 'amount' => $amount,
                'preauth' => $claim->preauth?->preauth_number,
            ], module: 'billing', pageKey: 'B9.4',
                reason: "Claim {$claim->claim_number} submitted to {$claim->sponsor?->name}", user: $actor);

            return $claim;
        });
    }

    // ---------- B9.11 — deposits / advances ----------

    /** Take advance money — F-6 binds it to the collector's open shift,
     *  F-5 makes `client_ref` a replay key per patient. */
    public function collectDeposit(\App\Models\Patient $patient, float $amount, string $method, User $actor,
        ?string $reference = null, ?string $clientRef = null): PatientDeposit
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        // A9.6 — enabled set + reference flags are per-company config.
        if (! in_array($method, Payment::enabledMethods($patient->company_id), true)) {
            throw ValidationException::withMessages(['method' => 'This payment method is not enabled.']);
        }
        if (in_array($method, Payment::referenceRequired($patient->company_id), true) && trim((string) $reference) === '') {
            throw ValidationException::withMessages(['reference' => 'A transaction reference is required for this method.']);
        }
        if ($clientRef !== null) {
            $existing = PatientDeposit::where('patient_id', $patient->id)
                ->where('client_ref', $clientRef)->first();
            if ($existing) {
                return $existing; // V-8 replay.
            }
        }

        return DB::transaction(function () use ($patient, $amount, $method, $actor, $reference, $clientRef) {
            $shift = CashierShift::where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $shift) {
                throw ValidationException::withMessages([
                    'shift' => 'You have no open cashier shift — open one before taking a deposit (F-6).',
                ]);
            }

            $deposit = PatientDeposit::create([
                'patient_id' => $patient->id,
                'deposit_number' => NumberSequence::next($patient->company_id, 'DEP'),
                'amount' => $amount, 'method' => $method,
                'reference' => $reference, 'client_ref' => $clientRef,
                'cashier_shift_id' => $shift->id, 'status' => 'posted',
                'received_by' => $actor->id, 'received_at' => now(),
            ]);

            AuditLogger::record('create', $deposit, new: [
                'deposit' => $deposit->deposit_number, 'patient' => $patient->mrn,
                'amount' => $amount, 'method' => $method,
            ], module: 'billing', pageKey: 'B9.11',
                reason: "Deposit {$deposit->deposit_number} received", user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('deposit.received', $deposit, [], $actor);

            return $deposit;
        });
    }

    /** Apply deposit money to an invoice — mints a real `payments`
     *  receipt (method 'deposit', bound to the APPLIER's open shift —
     *  F-6 keeps the receipt vocabulary honest), posts the application
     *  leg, and rolls the invoice like a normal collection. */
    public function applyDeposit(PatientDeposit $deposit, Invoice $invoice, float $amount, User $actor): DepositApplication
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }

        return DB::transaction(function () use ($deposit, $invoice, $amount, $actor) {
            $shift = CashierShift::where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $shift) {
                throw ValidationException::withMessages([
                    'shift' => 'You have no open cashier shift — open one before applying a deposit (F-6).',
                ]);
            }

            $deposit = PatientDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail(); // V-9
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! $deposit->isOpen()) {
                throw ValidationException::withMessages(['deposit' => "That deposit is {$deposit->status}."]);
            }
            if ((int) $deposit->patient_id !== (int) $invoice->patient_id) {
                throw ValidationException::withMessages([
                    'deposit' => 'The deposit belongs to a different patient.',
                ]);
            }
            if ($invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
            }
            $remaining = $deposit->fresh()->remaining();
            if ($amount > $remaining + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$remaining} left on that deposit.",
                ]);
            }
            $due = (float) $invoice->total - (float) $invoice->paid_total;
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$due} outstanding on the invoice.",
                ]);
            }

            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'cashier_shift_id' => $shift->id,
                'receipt_number' => NumberSequence::next($invoice->company_id, 'RCP'),
                'amount' => $amount, 'method' => 'deposit',
                'reference' => $deposit->deposit_number,
                'received_by' => $actor->id, 'received_at' => now(),
            ]);

            $application = DepositApplication::create([
                'deposit_id' => $deposit->id, 'invoice_id' => $invoice->id,
                'payment_id' => $payment->id, 'amount' => $amount,
                'applied_by' => $actor->id, 'applied_at' => now(),
            ]);

            $paid = (float) $invoice->paid_total + $amount;
            $invoice->forceFill([
                'paid_total' => $paid,
                'status' => $paid + 0.005 >= (float) $invoice->total ? 'paid' : 'part_paid',
            ])->save();

            if ($deposit->fresh()->remaining() <= 0.005) {
                $deposit->forceFill(['status' => 'exhausted'])->save();
            }

            AuditLogger::record('create', $application, new: [
                'deposit' => $deposit->deposit_number, 'invoice' => $invoice->invoice_number,
                'receipt' => $payment->receipt_number, 'amount' => $amount,
                'invoice_status' => $invoice->status,
            ], module: 'billing', pageKey: 'B9.11',
                reason: "Deposit {$deposit->deposit_number} applied to {$invoice->invoice_number}", user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('deposit.applied', $application, [], $actor);

            // Deposit money settling the consult fee releases the
            // triage gate the same as till cash does.
            $this->releaseConsultGate($invoice);

            return $application;
        });
    }

    /** Reverse an untouched deposit (F-1 status change + reason; Z-4 —
     *  the collector can't reverse their own, denied audited outside
     *  the tx). A partially applied deposit can't unwind — refund via
     *  the invoice leg instead. */
    public function reverseDeposit(PatientDeposit $deposit, string $reason, User $actor): PatientDeposit
    {
        if ((int) $deposit->received_by === (int) $actor->id) {
            AuditLogger::record('denied', $deposit, new: [
                'capability' => 'void', 'reason' => 'Self-reversal of own deposit (Z-4)',
            ], module: 'billing', pageKey: 'B9.11', user: $actor);
            throw ValidationException::withMessages([
                'deposit' => 'You cannot reverse a deposit you collected — a second user must do it (Z-4).',
            ]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reversal reason is mandatory.']);
        }

        return DB::transaction(function () use ($deposit, $reason, $actor) {
            $deposit = PatientDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if (! $deposit->isOpen()) {
                throw ValidationException::withMessages(['deposit' => "That deposit is {$deposit->status}."]);
            }
            if ($deposit->applications()->exists()) {
                throw ValidationException::withMessages([
                    'deposit' => 'Money already applied off this deposit — unwind via the receipt reversal.',
                ]);
            }
            if ($deposit->cashier_shift_id) {
                $shift = CashierShift::whereKey($deposit->cashier_shift_id)->lockForUpdate()->first();
                if (! $shift?->isOpen()) {
                    throw ValidationException::withMessages([
                        'deposit' => "That deposit belongs to a {$shift->status} shift — read-only (F-6).",
                    ]);
                }
            }

            $deposit->forceFill([
                'status' => 'reversed', 'reversed_reason' => mb_substr($reason, 0, 300),
                'reversed_by' => $actor->id, 'reversed_at' => now(),
            ])->save();

            AuditLogger::record('reverse', $deposit, new: [
                'status' => 'reversed', 'deposit' => $deposit->deposit_number,
                'amount' => (float) $deposit->amount,
            ], module: 'billing', pageKey: 'B9.11', reason: $reason, user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('deposit.refunded', $deposit, ['reason' => $reason], $actor);

            return $deposit;
        });
    }

    /** paid_total rollup shared by the refund legs: a cancelled invoice
     *  keeps its status but still tracks held money (same rule as
     *  reversePayment). */
    protected function rollPaidStatus(Invoice $invoice, float $paid): void
    {
        $paid = max(0.0, $paid);
        if ($invoice->status === 'cancelled') {
            $invoice->forceFill(['paid_total' => $paid])->save();

            return;
        }
        $invoice->forceFill([
            'paid_total' => $paid,
            'status' => $paid + 0.005 >= (float) $invoice->total
                ? 'paid' : ($paid > 0 ? 'part_paid' : 'unpaid'),
        ])->save();
    }

    /** Cancel an invoice (e.g. a cancelled dispensation). Payments stay
     *  as history; the invoice is marked cancelled — never deleted. */
    public function cancelInvoice(Invoice $invoice, string $reason, User $actor): Invoice
    {
        $old = ['status' => $invoice->status, 'total' => (float) $invoice->total];
        $invoice->forceFill(['status' => 'cancelled'])->save();

        AuditLogger::record('update', $invoice, old: $old, new: ['status' => 'cancelled'],
            module: 'billing', pageKey: 'B9.1', reason: $reason);

        return $invoice;
    }
}
