<?php

namespace App\Services;

use App\Models\Dispensation;
use App\Models\DispensationItem;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\NumberSequence;
use App\Models\Payment;
use App\Models\User;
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

    /** Record a payment against an invoice (pay-first support + B9.3
     *  seed). Rolls unpaid → part_paid → paid under a row lock (V-9). */
    public function recordPayment(Invoice $invoice, float $amount, string $method, User $actor): Payment
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }

        return DB::transaction(function () use ($invoice, $amount, $method, $actor) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail(); // V-9

            if ($invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'Invoice is cancelled.']);
            }
            $due = (float) $invoice->total - (float) $invoice->paid_total;
            if ($amount > $due + 0.005) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$due} outstanding — can't overpay the invoice.",
                ]);
            }

            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'receipt_number' => NumberSequence::next($invoice->company_id, 'RCP'),
                'amount' => $amount,
                'method' => $method,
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
                'method' => $method, 'status' => $invoice->status, 'by' => $actor->name,
            ], module: 'billing', pageKey: 'B9.3', reason: "Payment {$payment->receipt_number}");

            return $payment;
        });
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
