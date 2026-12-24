import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft, CheckCircle2, Lock, Mail, PackageCheck, Pencil, Printer, Send, ShoppingCart, Undo2, XCircle,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { Alert } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = {
    draft: 'outline', pending_approval: 'warning', approved: 'info',
    sent: 'secondary', part_received: 'warning', received: 'success',
    closed: 'outline', cancelled: 'destructive',
};

/** B10.2/B10.3 — order detail: line rollup (ordered|received|open),
 *  GRN history and the status-appropriate actions. Buttons are
 *  convenience-gated (Z-2); the middleware + service re-enforce
 *  Z-4/Z-5 on every post. */
export default function OrderShow({ order, items, grns }) {
    const { can } = usePermissions();
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [emailOpen, setEmailOpen] = useState(false);
    const [emailTo, setEmailTo] = useState(order.supplier_detail?.email ?? '');
    const [emailNote, setEmailNote] = useState('');

    const post = (verb) => router.post(url(`procurement/orders/${order.id}/${verb}`), {}, { preserveScroll: true });
    const sendEmail = () => router.post(url(`procurement/orders/${order.id}/email`), {
        to: emailTo || null, note: emailNote || null,
    }, { preserveScroll: true, onSuccess: () => { setEmailOpen(false); setEmailNote(''); } });
    const cancel = () => router.post(url(`procurement/orders/${order.id}/cancel`), {
        reason: cancelReason,
    }, { preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); } });

    const overLimit = order.approval_limit !== null && order.total > order.approval_limit;

    return (
        <AppLayout
            title={`Order ${order.number}`}
            description="The supplier commitment — lines, receipts and lifecycle actions."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Purchase orders', href: url('procurement/orders') }, { label: order.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('procurement/orders')}><ArrowLeft className="h-4 w-4" /> Back to orders</Link>
                </Button>
            </div>

            {/* header strip */}
            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">{order.supplier}</div>
                        <div className="text-sm text-muted-foreground">
                            Store <span className="font-mono">{order.store}</span>
                            {order.requisition && <span className="ml-2">· from {order.requisition}</span>}
                            {order.created_by && <span className="ml-2">· raised by {order.created_by}</span>}
                        </div>
                        {order.supplier_detail?.phone && (
                            <div className="mt-1 text-xs text-muted-foreground">
                                {order.supplier_detail.contact} {order.supplier_detail.contact && '·'} {order.supplier_detail.phone}
                            </div>
                        )}
                    </div>
                    <div className="text-right text-sm">
                        <div>PO <span className="font-mono font-semibold">{order.number}</span></div>
                        <div className="text-muted-foreground">
                            {formatDateTime(order.created_at)}
                            {order.expected_on && <span className="ml-2">· expected {formatDate(order.expected_on)}</span>}
                        </div>
                        <Badge variant={statusVariant[order.status] ?? 'outline'} className="mt-1">
                            {order.status.replace('_', ' ')}
                        </Badge>
                    </div>
                </div>
                {order.approved_by && (
                    <div className="mt-2 text-xs text-muted-foreground">
                        Approved by {order.approved_by} · {formatDateTime(order.approved_at)}
                    </div>
                )}
                {order.emailed_at && (
                    <div className="mt-1 text-xs text-muted-foreground">
                        Emailed to {order.emailed_to} · {formatDateTime(order.emailed_at)}
                    </div>
                )}
                {order.cancel_reason && (
                    <Alert variant="destructive" className="mt-3" title="Cancelled" description={order.cancel_reason} />
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Order lines" description="Ordered vs received — the GRN rollup drives the status.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Drug</th>
                                    <th className="pb-2 text-right">Ordered</th>
                                    <th className="pb-2 text-right">Received</th>
                                    <th className="pb-2 text-right">Open</th>
                                    <th className="pb-2 text-right">Unit price</th>
                                    <th className="pb-2 text-right">Line total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className="border-b last:border-0">
                                        <td className="py-2">{i.drug}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.received)}</td>
                                        <td className={`py-2 text-right font-mono ${i.open > 0 ? 'text-amber-700' : 'text-emerald-700'}`}>
                                            {formatNumber(i.open)}
                                        </td>
                                        <td className="py-2 text-right"><MoneyDisplay amount={i.unit_price} /></td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.line_total} /></td>
                                    </tr>
                                ))}
                                <tr className="border-t">
                                    <td colSpan={5} className="py-2 text-right font-semibold">Total</td>
                                    <td className="py-2 text-right font-semibold"><MoneyDisplay amount={order.total} /></td>
                                </tr>
                            </tbody>
                        </table>
                    </Section>

                    {grns.length > 0 && (
                        <Section title="Goods received" description="Posted GRNs are immutable (F-1); each links to the stock ledger."
                            actions={can('B10.11.create') && (
                                <Button size="sm" variant="outline" asChild>
                                    <Link href={url(`supplier-returns/new?supplier_id=${order.supplier_id ?? ''}&store_id=${order.store_id ?? ''}`)}>
                                        <Undo2 className="h-4 w-4" /> Return to supplier
                                    </Link>
                                </Button>
                            )}>
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="pb-2">GRN</th>
                                        <th className="pb-2">Received by</th>
                                        <th className="pb-2">At</th>
                                        <th className="pb-2 text-right">Lines</th>
                                        <th className="pb-2 text-right">Received</th>
                                        <th className="pb-2 text-right">Rejected</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {grns.map((g) => (
                                        <tr key={g.id} className="border-b last:border-0">
                                            <td className="py-2 font-mono text-xs font-semibold">{g.number}</td>
                                            <td className="py-2">{g.received_by}</td>
                                            <td className="py-2">{formatDateTime(g.received_at)}</td>
                                            <td className="py-2 text-right">{g.lines}</td>
                                            <td className="py-2 text-right font-mono text-emerald-700">{formatNumber(g.received_qty)}</td>
                                            <td className="py-2 text-right font-mono text-red-700">{formatNumber(g.rejected_qty)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </Section>
                    )}
                </div>

                <div className="space-y-4">
                    <Section title="Actions">
                        <div className="space-y-2">
                            {['draft', 'pending_approval'].includes(order.status) && can('B10.2.edit') && (
                                <Button className="w-full" variant="outline" asChild>
                                    <Link href={url(`procurement/orders/${order.id}/edit`)}>
                                        <Pencil className="h-4 w-4" /> Edit order
                                    </Link>
                                </Button>
                            )}
                            {order.status === 'draft' && can('B10.2.create') && (
                                <Button className="w-full" onClick={() => post('submit')}>
                                    <Send className="h-4 w-4" /> Submit for approval
                                </Button>
                            )}
                            {order.status === 'pending_approval' && can('B10.2.approve') && (!order.own_doc || can('B10.2S.approve')) && (
                                <>
                                    {overLimit && (
                                        <Alert variant="warning" title="Above your limit"
                                            description={`Your B10.2 approval limit is ${formatCurrency(order.approval_limit)} — this PO needs a higher approver (Z-5).`} />
                                    )}
                                    <Button className="w-full" disabled={overLimit} onClick={() => post('approve')}>
                                        <CheckCircle2 className="h-4 w-4" /> Approve order
                                    </Button>
                                </>
                            )}
                            {order.status === 'approved' && can('B10.2.edit') && (
                                <Button className="w-full" onClick={() => post('send')}>
                                    <ShoppingCart className="h-4 w-4" /> Mark sent to supplier
                                </Button>
                            )}
                            <Button className="w-full" variant="outline" asChild>
                                <Link href={url(`procurement/orders/${order.id}/print`)}>
                                    <Printer className="h-4 w-4" /> Print
                                </Link>
                            </Button>
                            {order.emailable && can('B10.2.edit') && (
                                <Button className="w-full" variant="outline" onClick={() => setEmailOpen(true)}>
                                    <Mail className="h-4 w-4" /> Email to supplier
                                </Button>
                            )}
                            {order.receivable && can('B10.3.create') && (
                                <Button className="w-full" variant="outline" asChild>
                                    <Link href={url(`procurement/orders/${order.id}/receive`)}>
                                        <PackageCheck className="h-4 w-4" /> Post goods received
                                    </Link>
                                </Button>
                            )}
                            {order.status === 'received' && can('B10.2.edit') && (
                                <Button className="w-full" variant="outline" onClick={() => post('close')}>
                                    <Lock className="h-4 w-4" /> Close order
                                </Button>
                            )}
                            {['draft', 'pending_approval', 'approved', 'sent'].includes(order.status)
                                && can('B10.2.void') && (
                                <Button className="w-full" variant="destructive" onClick={() => setCancelOpen(true)}>
                                    <XCircle className="h-4 w-4" /> Cancel order
                                </Button>
                            )}
                        </div>
                    </Section>
                    {order.note && (
                        <Section title="Note"><p className="text-sm">{order.note}</p></Section>
                    )}
                </div>
            </div>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {order.number}</DialogTitle>
                        <DialogDescription>Mandatory reason — audited (U-2). Once stock has arrived, returns-to-supplier is the path.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel order
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={emailOpen} onOpenChange={setEmailOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Email {order.number}</DialogTitle>
                        <DialogDescription>
                            Sends the PO document to the supplier — audited and stamped on the order (U-2).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Recipient" required>
                        <input type="email" value={emailTo} onChange={(e) => setEmailTo(e.target.value)}
                            placeholder={order.supplier_detail?.email ?? 'supplier@example.com'}
                            className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <FormField label="Note (optional)">
                        <textarea value={emailNote} onChange={(e) => setEmailNote(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setEmailOpen(false)}>Back</Button>
                        <Button disabled={!emailTo.trim() && !order.supplier_detail?.email} onClick={sendEmail}>
                            <Mail className="h-4 w-4" /> Send
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
