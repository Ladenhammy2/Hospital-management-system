<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Dispensation;
use App\Models\DispensationItem;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\NumberSequence;
use App\Models\Payment;
use App\Models\Refund;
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

    /** Credit a returned dispensed line back onto the invoice (B8.5↔B9):
     *  posts a negative invoice item at the ORIGINAL charged unit price
     *  and recomputes status. An already-paid invoice stays 'paid' with
     *  paid_total > total — the refund leg lands with B9.7. */
    public function creditLine(Dispensation $disp, DispensationItem $item, float $qty, string $reasonName): ?InvoiceItem
    {
        $invoice = $disp->invoice()->first();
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
        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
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
        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown refund method.']);
        }
        if (in_array($method, Payment::REFERENCE_REQUIRED, true) && trim((string) $reference) === '') {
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
