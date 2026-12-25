import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B10.11 — the printable dispatch note: the paper the supplier's
 *  driver signs when taking goods back (F-9: renders counted
 *  server-side, reprints arrive with copy=true → COPY watermark). */
export default function Print({ copy, ret, items, template }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout
            title={`Return ${ret.number}`}
            description={copy ? 'Reprint — marked as a copy (F-9).' : 'Supplier return dispatch note.'}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier returns', href: url('supplier-returns') }, { label: ret.number }]}
        >
            <div className="mb-4 flex items-center justify-between print:hidden">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url(`supplier-returns/${ret.id}`)}>
                        <ArrowLeft className="h-4 w-4" /> Back to return
                    </Link>
                </Button>
                <Button onClick={() => window.print()}>
                    <Printer className="h-4 w-4" /> Print
                </Button>
            </div>

            <div className="relative mx-auto max-w-3xl rounded-lg border bg-white p-10 shadow-sm print:block print:border-0 print:shadow-none">
                {copy && (
                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                        <span className="rotate-[-25deg] text-7xl font-black tracking-widest text-red-500/15 select-none">
                            COPY
                        </span>
                    </div>
                )}

                <PrintLetterhead template={template} />

                <div className="border-b-2 border-teal-700 pb-4 text-center">
                    <div className="text-xl font-bold tracking-wide">{tenant?.company?.name}</div>
                    {tenant?.branch?.name && <div className="text-sm text-muted-foreground">{tenant.branch.name}</div>}
                    <div className="mt-2 text-lg font-semibold">
                        RETURN TO SUPPLIER <span className="font-mono">{ret.number}</span>
                    </div>
                </div>

                <div className="mt-5 grid grid-cols-2 gap-6 text-sm">
                    <div>
                        <div className="text-xs font-semibold uppercase text-muted-foreground">Supplier</div>
                        <div className="mt-1 font-medium">{ret.supplier}</div>
                        {ret.supplier_detail?.contact && <div>{ret.supplier_detail.contact}</div>}
                        {ret.supplier_detail?.phone && <div>Tel: {ret.supplier_detail.phone}</div>}
                        {ret.supplier_detail?.email && <div>{ret.supplier_detail.email}</div>}
                        {ret.supplier_detail?.address && <div>{ret.supplier_detail.address}</div>}
                    </div>
                    <div className="text-right">
                        <div><span className="text-muted-foreground">Dispatched:</span> {formatDateTime(ret.dispatched_at)}</div>
                        <div><span className="text-muted-foreground">From store:</span> {ret.store}</div>
                        <div><span className="text-muted-foreground">Credit value:</span> <MoneyDisplay amount={ret.credit_total} /></div>
                    </div>
                </div>

                <table className="mt-6 w-full text-sm">
                    <thead>
                        <tr className="border-b-2 text-left text-xs text-muted-foreground">
                            <th className="py-2 pr-2">#</th>
                            <th className="py-2 pr-2">Item / batch / GRN</th>
                            <th className="py-2 pr-2">Reason</th>
                            <th className="py-2 pr-2 text-right">Qty</th>
                            <th className="py-2 text-right">Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((i, n) => (
                            <tr key={n} className="border-b last:border-0">
                                <td className="py-2 pr-2 text-muted-foreground">{n + 1}</td>
                                <td className="py-2 pr-2">
                                    {i.drug}
                                    <div className="font-mono text-xs text-muted-foreground">
                                        batch {i.batch_no ?? '—'}
                                        {i.expires_at ? ` · exp ${formatDate(i.expires_at)}` : ''}
                                        {i.grn ? ` · ${i.grn}` : ' · ad-hoc'}
                                    </div>
                                </td>
                                <td className="py-2 pr-2 text-xs">{i.reason ?? '—'}</td>
                                <td className="py-2 pr-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.line_value} /></td>
                            </tr>
                        ))}
                        <tr className="border-t-2">
                            <td colSpan={4} className="py-3 text-right text-base font-bold">CREDIT TOTAL</td>
                            <td className="py-3 text-right text-base font-bold"><MoneyDisplay amount={ret.credit_total} /></td>
                        </tr>
                    </tbody>
                </table>

                {ret.note && (
                    <p className="mt-4 text-sm"><span className="font-semibold">Notes:</span> {ret.note}</p>
                )}

                <div className="mt-12 grid grid-cols-2 gap-10 text-center text-xs">
                    <div>
                        <div className="border-t border-gray-400 pt-2">
                            {ret.dispatched_by ?? '—'}<br />
                            <span className="text-muted-foreground">Released by (store)</span>
                        </div>
                    </div>
                    <div>
                        <div className="border-t border-gray-400 pt-2">
                            <br />
                            <span className="text-muted-foreground">Received by (supplier)</span>
                        </div>
                    </div>
                </div>

                <p className="mt-8 text-center text-xs text-muted-foreground">
                    {tenant?.company?.name} · {ret.number}
                    {copy ? ' — duplicate print (F-9).' : ''}
                </p>

                <PrintFootnote template={template} />
            </div>
        </AppLayout>
    );
}
