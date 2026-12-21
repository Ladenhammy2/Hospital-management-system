<?php

namespace App\Mail;

use App\Models\PurchaseOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** B10.2 — the purchase order sent to the supplier. Sent
 *  synchronously; every send is stamped on the PO and audited. */
class PurchaseOrderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly PurchaseOrder $order,
        public readonly ?string $note = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Orden de compra {$this->order->po_number} — {$this->order->company?->name}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.purchase-order');
    }
}
