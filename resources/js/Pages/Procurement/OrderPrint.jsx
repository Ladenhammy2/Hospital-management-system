import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PrintFootnote, PrintLetterhead } from '@/src/components/printing/print-furniture';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B10.2 — the printable purchase order (F-9: every render is counted
 *  server-side; reprints arrive with copy=true → COPY watermark). */
export default function OrderPrint({ copy, order, items, template }) {
    const { tenant } = usePage().props;

    return (
        <AppLayout
            title={`PO ${order.number}`}
            description={copy ? 'Reprint — marked as a copy (F-9).' : 'Printable purchase order.'}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Purchase orders', href: url('procurement/orders') }, { label: order.number }]}
        >
            <div className="mb-4 flex items-center justify-between print:hidden">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url(`procurement/orders/${order.id}`)}>
                        <ArrowLeft className="h-4 w-4" /> Back to order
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
                        ORDEN DE COMPRA <span className="font-mono">{order.number}</span>
                    </div>
                    <div className="text-xs uppercase tracking-wide text-muted-foreground">
                        {order.status.replace('_', ' ')}
                    </div>
                </div>

                <div className="mt-5 grid grid-cols-2 gap-6 text-sm">
                    <div>
                        <div className="text-xs font-semibold uppercase text-muted-foreground">Supplier</div>
                        <div className="mt-1 font-medium">{order.supplier}</div>
                        {order.supplier_detail?.contact && <div>{order.supplier_detail.contact}</div>}
                        {order.supplier_detail?.phone && <div>Tel: {order.supplier_detail.phone}</div>}
                        {order.supplier_detail?.email && <div>{order.supplier_detail.email}</div>}
                        {order.supplier_detail?.address && <div>{order.supplier_detail.address}</div>}
                    </div>
                    <div className="text-right">
                        <div><span className="text-muted-foreground">Date:</span> {formatDateTime(order.created_at)}</div>
                        {order.expected_on && (
                            <div><span className="text-muted-foreground">Expected:</span> {formatDate(order.expected_on)}</div>
                        )}
                        <div><span className="text-muted-foreground">Deliver to:</span> {order.store}</div>
                        {order.requisition && (
                            <div><span className="text-muted-foreground">Requisition:</span> <span className="font-mono">{order.requisition}</span></div>
                        )}
                    </div>
                </div>

                <table className="mt-6 w-full text-sm">
                    <thead>
                        <tr className="border-b-2 text-left text-xs text-muted-foreground">
                            <th className="py-2 pr-2">#</th>
                            <th className="py-2 pr-2">Item</th>
                            <th className="py-2 pr-2 text-right">Qty</th>
                            <th className="py-2 pr-2 text-right">Unit price</th>
                            <th className="py-2 text-right">Line total</th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((i, n) => (
                            <tr key={n} className="border-b last:border-0">
                                <td className="py-2 pr-2 text-muted-foreground">{n + 1}</td>
                                <td className="py-2 pr-2">{i.drug}</td>
                                <td className="py-2 pr-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                <td className="py-2 pr-2 text-right"><MoneyDisplay amount={i.unit_price} /></td>
                                <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.line_total} /></td>
                            </tr>
                        ))}
                        <tr className="border-t-2">
                            <td colSpan={4} className="py-3 text-right text-base font-bold">TOTAL</td>
                            <td className="py-3 text-right text-base font-bold"><MoneyDisplay amount={order.total} /></td>
                        </tr>
                    </tbody>
                </table>

                {order.note && (
                    <p className="mt-4 text-sm"><span className="font-semibold">Notes:</span> {order.note}</p>
                )}

                <div className="mt-12 grid grid-cols-2 gap-10 text-center text-xs">
                    <div>
                        <div className="border-t border-gray-400 pt-2">
                            {order.created_by ?? 'Prepared by'}<br />
                            <span className="text-muted-foreground">Prepared by</span>
                        </div>
                    </div>
                    <div>
                        <div className="border-t border-gray-400 pt-2">
                            {order.approved_by ?? '—'}{order.approved_at ? ` · ${formatDate(order.approved_at)}` : ''}<br />
                            <span className="text-muted-foreground">Approved by</span>
                        </div>
                    </div>
                </div>

                <p className="mt-8 text-center text-xs text-muted-foreground">
                    {tenant?.company?.name} · {order.number}
                    {copy ? ' — duplicate print (F-9).' : ''}
                </p>

                <PrintFootnote template={template} />
            </div>
        </AppLayout>
    );
}
