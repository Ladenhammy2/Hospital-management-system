import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft, Ban, CheckCircle2, ClipboardList, Pencil, Send, XCircle,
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
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = {
    draft: 'outline', submitted: 'warning', approved: 'success',
    rejected: 'destructive', converted: 'info', cancelled: 'destructive',
};
const orderStatusVariant = {
    draft: 'outline', pending_approval: 'warning', approved: 'info',
    sent: 'secondary', part_received: 'warning', received: 'success',
    closed: 'outline', cancelled: 'destructive',
};

/** B10.1 — requisition detail: the ask's lines, approval/cancel trail
 *  and the POs converted off it. Buttons are convenience-gated (Z-2);
 *  the middleware + service re-enforce Z-4 on every post. */
export default function RequisitionShow({ requisition: req, items, orders }) {
    const { can } = usePermissions();
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [rejectOpen, setRejectOpen] = useState(false);
    const [rejectReason, setRejectReason] = useState('');

    const post = (verb) => router.post(url(`procurement/requisitions/${req.id}/${verb}`), {}, { preserveScroll: true });
    const cancel = () => router.post(url(`procurement/requisitions/${req.id}/cancel`), {
        reason: cancelReason,
    }, { preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); } });
    const reject = () => router.post(url(`procurement/requisitions/${req.id}/reject`), {
        reason: rejectReason,
    }, { preserveScroll: true, onSuccess: () => { setRejectOpen(false); setRejectReason(''); } });

    const editable = ['draft', 'submitted'].includes(req.status);

    return (
        <AppLayout
            title={`Requisition ${req.number}`}
            description="The store's ask for stock — lines, approval trail and converted orders."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Requisitions', href: url('procurement/requisitions') }, { label: req.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('procurement/requisitions')}><ArrowLeft className="h-4 w-4" /> Back to requisitions</Link>
                </Button>
            </div>

            {/* header strip */}
            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">{req.supplier ?? 'No supplier named'}</div>
                        <div className="text-sm text-muted-foreground">
                            {req.store && <span>Store <span className="font-mono">{req.store}</span></span>}
                            {req.requested_by && <span className="ml-2">· requested by {req.requested_by}</span>}
                        </div>
                        {req.supplier_detail?.phone && (
                            <div className="mt-1 text-xs text-muted-foreground">
                                {req.supplier_detail.contact} {req.supplier_detail.contact && '·'} {req.supplier_detail.phone}
                            </div>
                        )}
                    </div>
                    <div className="text-right text-sm">
                        <div>PRQ <span className="font-mono font-semibold">{req.number}</span></div>
                        <div className="text-muted-foreground">
                            {formatDateTime(req.created_at)}
                            {req.needed_by && <span className="ml-2">· needed by {formatDate(req.needed_by)}</span>}
                        </div>
                        <Badge variant={statusVariant[req.status] ?? 'outline'} className="mt-1">
                            {req.status.replace('_', ' ')}
                        </Badge>
                    </div>
                </div>
                {req.approved_by && (
                    <div className="mt-2 text-xs text-muted-foreground">
                        Approved by {req.approved_by} · {formatDateTime(req.approved_at)}
                    </div>
                )}
                {req.cancelled_by && (
                    <div className="mt-1 text-xs text-muted-foreground">
                        Cancelled by {req.cancelled_by} · {formatDateTime(req.cancelled_at)}
                    </div>
                )}
                {req.reject_reason && (
                    <Alert variant="destructive" className="mt-3" title="Rejected" description={req.reject_reason} />
                )}
                {req.cancel_reason && (
                    <Alert variant="destructive" className="mt-3" title="Cancelled" description={req.cancel_reason} />
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Requested items" description="Quantities the store asked for — no prices; the PO carries the money.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Drug</th>
                                    <th className="pb-2 text-right">Qty</th>
                                    <th className="pb-2">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className="border-b last:border-0">
                                        <td className="py-2">{i.drug}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                        <td className="py-2 text-muted-foreground">{i.note || '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </Section>

                    {orders.length > 0 && (
                        <Section title="Converted to orders" description="POs raised off this requisition — the supplier stays locked to the ask.">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="pb-2">PO</th>
                                        <th className="pb-2">Status</th>
                                        <th className="pb-2">Raised</th>
                                        <th className="pb-2 text-right">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {orders.map((o) => (
                                        <tr key={o.id} className="border-b last:border-0">
                                            <td className="py-2">
                                                <Link href={url(`procurement/orders/${o.id}`)}
                                                    className="font-mono text-xs font-semibold text-primary hover:underline">
                                                    {o.number}
                                                </Link>
                                            </td>
                                            <td className="py-2">
                                                <Badge variant={orderStatusVariant[o.status] ?? 'outline'}>
                                                    {o.status.replace('_', ' ')}
                                                </Badge>
                                            </td>
                                            <td className="py-2">{formatDateTime(o.created_at)}</td>
                                            <td className="py-2 text-right"><MoneyDisplay amount={o.total} /></td>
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
                            {editable && can('B10.1.edit') && (
                                <Button className="w-full" variant="outline" asChild>
                                    <Link href={url(`procurement/requisitions/${req.id}/edit`)}>
                                        <Pencil className="h-4 w-4" /> Edit requisition
                                    </Link>
                                </Button>
                            )}
                            {req.status === 'draft' && can('B10.1.create') && (
                                <Button className="w-full" onClick={() => post('submit')}>
                                    <Send className="h-4 w-4" /> Submit for approval
                                </Button>
                            )}
                            {req.status === 'submitted' && can('B10.1.approve') && (!req.own_doc || can('B10.1S.approve')) && (
                                <>
                                    <Button className="w-full" onClick={() => post('approve')}>
                                        <CheckCircle2 className="h-4 w-4" /> Approve requisition
                                    </Button>
                                    <Button className="w-full" variant="destructive" onClick={() => setRejectOpen(true)}>
                                        <XCircle className="h-4 w-4" /> Reject
                                    </Button>
                                </>
                            )}
                            {req.status === 'approved' && can('B10.2.create') && (
                                <Button className="w-full" variant="outline" asChild>
                                    <Link href={url('procurement/orders/new')}>
                                        <ClipboardList className="h-4 w-4" /> Raise purchase order
                                    </Link>
                                </Button>
                            )}
                            {editable && can('B10.1.void') && (
                                <Button className="w-full" variant="destructive" onClick={() => setCancelOpen(true)}>
                                    <Ban className="h-4 w-4" /> Cancel requisition
                                </Button>
                            )}
                        </div>
                    </Section>
                    {req.note && (
                        <Section title="Note"><p className="text-sm">{req.note}</p></Section>
                    )}
                </div>
            </div>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {req.number}</DialogTitle>
                        <DialogDescription>Mandatory reason — audited (U-2). Approved requisitions are committed; cancel the PO instead.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel requisition
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={rejectOpen} onOpenChange={setRejectOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reject {req.number}</DialogTitle>
                        <DialogDescription>Mandatory reason — the requester sees this and the rejection is audited (U-2).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Rejection reason" required>
                        <textarea value={rejectReason} onChange={(e) => setRejectReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setRejectOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={rejectReason.trim().length < 3} onClick={reject}>
                            Reject requisition
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
