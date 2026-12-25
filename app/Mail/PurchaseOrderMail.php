<?php

namespace App\Mail;

use App\Models\NotificationTemplate;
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
        // A1.8 — configured `po.email` template supplies the subject;
        // absent/inactive → the built-in wording.
        $subject = $this->template()?->render($this->mergeFields(), 'subject')
            ?: "Orden de compra {$this->order->po_number} — {$this->order->company?->name}";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.purchase-order',
            with: ['intro' => $this->template()?->render($this->mergeFields(), 'body') ?: null],
        );
    }

    private function template(): ?NotificationTemplate
    {
        return NotificationTemplate::resolve('po.email');
    }

    private function mergeFields(): array
    {
        return [
            'po_number' => $this->order->po_number,
            'company_name' => $this->order->company?->name ?? '',
            'supplier_name' => $this->order->supplier?->name ?? '',
            'expected_on' => $this->order->expected_on?->format(config('clinic.date_format', 'd/m/Y')) ?? '',
            'store_name' => $this->order->store?->name ?? '',
        ];
    }
}
