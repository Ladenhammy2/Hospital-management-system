import { Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B9.7 — refund voucher (F-9). Every render is counted server-side;
 *  reprints arrive with copy=true and carry a COPY watermark; a
 *  reversed refund prints behind a REVERSED mark. */
export default function RefundReceipt({ copy, refund, template }) {
    const reversed = refund.status === 'reversed';

    return (
        <AppLayout
            title={`Refund ${refund.number}`}
            description={copy ? 'Reprint — marked as a copy (F-9).' : 'Refund voucher.'}
            breadcrumbs={[{ label: 'Billing' }, { label: 'Payments', href: url('payments') }, { label: refund.number }]}
        >
            <div className="mb-4 flex items-center justify-between print:hidden">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url(`payments/invoices/${refund.invoice_id}`)}>
                        <ArrowLeft className="h-4 w-4" /> Back to invoice
                    </Link>
                </Button>
                <Button onClick={() => window.print()}>
                    <Printer className="h-4 w-4" /> Print
                </Button>
            </div>

            <div className="relative mx-auto max-w-lg rounded-lg border bg-white p-8 shadow-sm print:block print:border-0 print:shadow-none">
                {(copy || reversed) && (
                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                        <span className="rotate-[-25deg] text-6xl font-black tracking-widest text-red-500/15 select-none">
                            {reversed ? 'REVERSED' : 'COPY'}
                        </span>
                    </div>
                )}

                <PrintLetterhead template={template} />

                <div className="text-center">
                    <div className="text-lg font-bold tracking-wide">REFUND VOUCHER</div>
                    <div className="font-mono text-sm text-muted-foreground">{refund.number}</div>
                </div>

                <dl className="mt-6 space-y-1.5 text-sm">
                    <div className="flex justify-between"><dt className="text-muted-foreground">Invoice</dt><dd className="font-mono">{refund.invoice}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Refunded to</dt><dd>{refund.patient}{refund.mrn ? ` · ${refund.mrn}` : ''}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Refunded at</dt><dd>{formatDateTime(refund.refunded_at)}</dd></div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Issued by</dt><dd>{refund.refunded_by}</dd></div>
                    <div className="flex justify-between">
                        <dt className="text-muted-foreground">Method</dt>
                        <dd className="capitalize">{refund.method}{refund.reference ? ` · ${refund.reference}` : ''}</dd>
                    </div>
                    <div className="flex justify-between"><dt className="text-muted-foreground">Reason</dt><dd>{refund.reason}</dd></div>
                    {reversed && (
                        <div className="flex justify-between"><dt className="text-muted-foreground">Reversed</dt><dd className="text-red-700">{refund.reversed_reason}</dd></div>
                    )}
                </dl>

                <div className="mt-6 flex justify-between border-t pt-3 text-base font-bold">
                    <span>Amount refunded</span><MoneyDisplay amount={refund.amount} />
                </div>

                <p className="mt-6 text-center text-xs text-muted-foreground">
                    {reversed
                        ? 'This voucher was reversed — it documents the reversal, not a payout.'
                        : 'Sign below — the patient acknowledges the money received.'}
                </p>
                <div className="mt-10 grid grid-cols-2 gap-8 text-center text-xs">
                    <div className="border-t border-gray-400 pt-2 text-muted-foreground">Cashier</div>
                    <div className="border-t border-gray-400 pt-2 text-muted-foreground">Patient / guardian</div>
                </div>

                <PrintFootnote template={template} />
            </div>
        </AppLayout>
    );
}
