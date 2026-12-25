import { Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B9.3 — printed receipt (F-9). Every render is counted server-side;
 *  reprints arrive with copy=true and carry a COPY watermark so a
 *  duplicate can never pass as the original. */
export default function Receipt({ copy, receipt, items, template }) {
    return (
        <AppLayout
            title={`Receipt ${receipt.number}`}
            description={copy ? 'Reprint — marked as a copy (F-9).' : 'Original receipt.'}
            breadcrumbs={[{ label: 'Billing' }, { label: 'Payments', href: url('payments') }, { label: receipt.number }]}
        >
            <div className="mb-4 flex items-center justify-between print:hidden">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url(`payments/invoices/${receipt.invoice_id}`)}>
                        <ArrowLeft className="h-4 w-4" /> Back to invoice
                    </Link>
                </Button>
                <Button onClick={() => window.print()}>
                    <Printer className="h-4 w-4" /> Print
                </Button>
            </div>

            <div className="relative mx-auto max-w-lg rounded-lg border bg-white p-8 shadow-sm print:block print:border-0 print:shadow-none">
                {copy && (
                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                        <span className="rotate-[-25deg] text-6xl font-black tracking-widest text-red-500/15 select-none">
                            COPY
                        </span>
                    </div>
                )}

                <PrintLetterhead template={template} />

                <div className="text-center">
                    <div className="text-lg font-bold tracking-wide">PAYMENT RECEIPT</div>
                    <div className="font-mono text-sm text-muted-foreground">{receipt.number}</div>
                </div>

                <dl className="mt-6 space-y-1.5 text-sm">
                    <div className="flex justify-between"><dt className="text-muted-foreground">Invoice</dt><dd className="font-mono">{receipt.invoice}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Patient</dt><dd>{receipt.patient}{receipt.mrn ? ` · ${receipt.mrn}` : ''}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Received at</dt><dd>{formatDateTime(receipt.received_at)}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Received by</dt><dd>{receipt.received_by}</dd></div>
                    <div className="flex justify-between">
                        <dt className="text-muted-foreground">Method</dt>
                        <dd className="capitalize">{receipt.method}{receipt.reference ? ` · ${receipt.reference}` : ''}</dd>
                    </div>
                </dl>

                <table className="mt-6 w-full text-sm">
                    <thead>
                        <tr className="border-b text-left text-xs text-muted-foreground">
                            <th className="py-1 pr-2">Item</th>
                            <th className="py-1 pr-2 text-right">Qty</th>
                            <th className="py-1 pr-2 text-right">Price</th>
                            <th className="py-1 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((i, n) => (
                            <tr key={n} className="border-b last:border-0">
                                <td className="py-1.5 pr-2">{i.description}</td>
                                <td className="py-1.5 pr-2 text-right">{i.quantity}</td>
                                <td className="py-1.5 pr-2 text-right"><MoneyDisplay amount={i.unit_price} /></td>
                                <td className="py-1.5 text-right"><MoneyDisplay amount={i.total} /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>

                <div className="mt-4 space-y-1 border-t pt-3 text-sm">
                    <div className="flex justify-between"><span className="text-muted-foreground">Invoice total</span><MoneyDisplay amount={receipt.invoice_total} /></div>
                    <div className="flex justify-between"><span className="text-muted-foreground">Paid to date</span><MoneyDisplay amount={receipt.invoice_paid} /></div>
                    <div className="flex justify-between text-base font-bold">
                        <span>This receipt</span><MoneyDisplay amount={receipt.amount} />
                    </div>
                    <div className="flex justify-between">
                        <span className="text-muted-foreground">Invoice status</span>
                        <span className="font-medium capitalize">{receipt.invoice_status.replace('_', ' ')}</span>
                    </div>
                </div>

                <p className="mt-6 text-center text-xs text-muted-foreground">
                    Thank you. {copy ? 'Duplicate receipt — counted per F-9.' : 'Keep this receipt for your records.'}
                </p>

                <PrintFootnote template={template} />
            </div>
        </AppLayout>
    );
}
