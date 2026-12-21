import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Banknote, CheckCircle2, Pencil, Undo2, XCircle } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const statusVariant = {
    pending_match: 'warning', matched: 'info', variance: 'destructive',
    paid: 'success', cancelled: 'secondary',
};
const verdictVariant = { matched: 'success', qty_variance: 'warning', price_variance: 'warning', unmatched: 'destructive' };

/** B10.4 — supplier invoice detail: the match verdicts per line and
 *  the cash-out leg. Only a MATCHED invoice accepts payments; every
 *  posted payment is reversible by a second user (Z-4) with a
 *  mandatory reason. client_ref makes the pay button replay-safe (V-8). */
export default function SupplierInvoiceShow({ invoice, items, payments, paymentMethods, referenceRequired }) {
    const { can } = usePermissions();
    const [clientRef] = useState(() => crypto.randomUUID());
    const [form, setForm] = useState({ amount: String(invoice.due), method: 'bank', reference: '' });
    const [reverseTarget, setReverseTarget] = useState(null);
    const [reverseReason, setReverseReason] = useState('');
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');

    const needsReference = useMemo(() => referenceRequired.includes(form.method), [form.method, referenceRequired]);
    const amount = parseFloat(form.amount);
    const valid = amount > 0 && amount <= invoice.due + 0.005 && form.method && (!needsReference || form.reference.trim());
    const payable = invoice.status === 'matched' && invoice.due > 0.005;

    const pay = () => router.post(url(`procurement/invoices/${invoice.id}/pay`), {
        amount, method: form.method,
        reference: form.reference.trim() || null,
        client_ref: clientRef,
    });

    const confirm = () => router.post(url(`procurement/invoices/${invoice.id}/confirm`), {}, { preserveScroll: true });

    const reverse = () => router.post(url(`procurement/supplier-payments/${reverseTarget.id}/reverse`), {
        reason: reverseReason,
    }, { preserveScroll: true, onSuccess: () => { setReverseTarget(null); setReverseReason(''); } });

    const cancel = () => router.post(url(`procurement/invoices/${invoice.id}/cancel`), {
        reason: cancelReason,
    }, { preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); } });

    const methodOptions = paymentMethods.map((m) => ({ value: m, label: m[0].toUpperCase() + m.slice(1) }));

    return (
        <AppLayout
            title={`Supplier invoice ${invoice.number}`}
            description="Three-way match result and the payment trail."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier invoices', href: url('procurement/invoices') }, { label: invoice.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('procurement/invoices')}><ArrowLeft className="h-4 w-4" /> Back to invoices</Link>
                </Button>
            </div>

            {/* header strip */}
            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">{invoice.supplier}</div>
                        <div className="text-sm text-muted-foreground">
                            Their invoice <span className="font-mono">{invoice.invoice_no}</span> · {formatDate(invoice.invoice_date)}
                            {invoice.po && (
                                <Link href={url(`procurement/orders/${invoice.po_id}`)} className="ml-2 font-mono text-primary hover:underline">
                                    {invoice.po}
                                </Link>
                            )}
                        </div>
                    </div>
                    <div className="text-right text-sm">
                        <div>Our ref <span className="font-mono font-semibold">{invoice.number}</span></div>
                        <div className="text-muted-foreground">{formatDateTime(invoice.created_at)}</div>
                        <Badge variant={statusVariant[invoice.status] ?? 'outline'} className="mt-1">
                            {invoice.status.replace('_', ' ')}
                        </Badge>
                    </div>
                </div>
                {invoice.status === 'variance' && (
                    <Alert variant="warning" className="mt-3" title="Variance"
                        description="The match found differences — a second user must confirm before this invoice can be paid (B10.4S holders may confirm their own)." />
                )}
                {invoice.status === 'pending_match' && (
                    <Alert variant="warning" className="mt-3" title="Pending match"
                        description="This invoice hasn't cleared the three-way match — payments are blocked until it does." />
                )}
                {invoice.confirmed_by && (
                    <div className="mt-2 text-xs text-muted-foreground">Variance confirmed by {invoice.confirmed_by}</div>
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Invoice lines" description="Per-line match verdicts (I-7).">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Drug</th>
                                    <th className="pb-2 text-right">Invoiced</th>
                                    <th className="pb-2 text-right">PO qty</th>
                                    <th className="pb-2 text-right">PO price</th>
                                    <th className="pb-2 text-right">Line total</th>
                                    <th className="pb-2">Verdict</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className="border-b last:border-0">
                                        <td className="py-2">{i.drug}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                        <td className="py-2 text-right font-mono">{i.po_qty != null ? formatNumber(i.po_qty) : '—'}</td>
                                        <td className="py-2 text-right">{i.po_price != null ? <MoneyDisplay amount={i.po_price} /> : '—'}</td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.line_total} /></td>
                                        <td className="py-2"><Badge variant={verdictVariant[i.match_status] ?? 'outline'}>{i.match_status.replace('_', ' ')}</Badge></td>
                                    </tr>
                                ))}
                                <tr className="border-t">
                                    <td colSpan={4} className="py-2 text-right font-semibold">Total</td>
                                    <td className="py-2 text-right font-semibold"><MoneyDisplay amount={invoice.total} /></td>
                                    <td />
                                </tr>
                            </tbody>
                        </table>
                    </Section>

                    <Section title="Payments" description="Posted payments settle the invoice; reversals roll it back.">
                        {payments.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No payments posted yet.</p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="pb-2">Payment</th>
                                        <th className="pb-2">Method</th>
                                        <th className="pb-2">By / At</th>
                                        <th className="pb-2 text-right">Amount</th>
                                        <th className="pb-2">Status</th>
                                        <th className="pb-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((p) => (
                                        <tr key={p.id} className="border-b last:border-0">
                                            <td className="py-2 font-mono text-xs font-semibold">{p.number}</td>
                                            <td className="py-2">
                                                <Badge variant="outline" className="capitalize">{p.method}</Badge>
                                                {p.reference && <span className="ml-1 font-mono text-xs text-muted-foreground">{p.reference}</span>}
                                            </td>
                                            <td className="py-2">
                                                <div>{p.paid_by}</div>
                                                <div className="text-xs text-muted-foreground">{formatDateTime(p.paid_at)}</div>
                                            </td>
                                            <td className="py-2 text-right font-medium"><MoneyDisplay amount={p.amount} /></td>
                                            <td className="py-2">
                                                <Badge variant={p.status === 'posted' ? 'success' : 'destructive'}>{p.status}</Badge>
                                                {p.reversed_reason && (
                                                    <div className="mt-0.5 text-xs text-muted-foreground">
                                                        {p.reversed_reason} — {p.reversed_by}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="py-2 text-right">
                                                {p.can_reverse && can('B10.4.void') && (
                                                    <Button size="sm" variant="ghost" onClick={() => setReverseTarget(p)}>
                                                        <Undo2 className="h-4 w-4" />
                                                    </Button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Balance">
                        <div className="space-y-2 text-sm">
                            <div className="flex justify-between"><span className="text-muted-foreground">Invoiced</span><MoneyDisplay amount={invoice.total} /></div>
                            <div className="flex justify-between"><span className="text-muted-foreground">Paid</span><MoneyDisplay amount={invoice.paid} /></div>
                            <div className="flex justify-between border-t pt-2 font-semibold">
                                <span>Outstanding</span>
                                <MoneyDisplay amount={invoice.due} className={invoice.due > 0 ? 'text-amber-700' : 'text-emerald-700'} />
                            </div>
                        </div>
                    </Section>

                    {invoice.editable && (can('B10.4.edit') || can('B10.4.void')) && (
                        <Section title="Manage" description="Unpaid only — an edit re-runs the three-way match; a cancel needs a reason.">
                            <div className="space-y-2">
                                {can('B10.4.edit') && (
                                    <Button className="w-full" variant="outline" asChild>
                                        <Link href={url(`procurement/invoices/${invoice.id}/edit`)}>
                                            <Pencil className="h-4 w-4" /> Edit invoice
                                        </Link>
                                    </Button>
                                )}
                                {can('B10.4.void') && (
                                    <Button className="w-full" variant="destructive" onClick={() => setCancelOpen(true)}>
                                        <XCircle className="h-4 w-4" /> Cancel invoice
                                    </Button>
                                )}
                            </div>
                        </Section>
                    )}

                    {invoice.status === 'variance' && can('B10.4.approve') && (!invoice.own_doc || can('B10.4S.approve')) && (
                        <Section title="Confirm variance" description="Sign off the match differences — clears the invoice for payment (Z-4).">
                            <Button className="w-full" onClick={confirm}>
                                <CheckCircle2 className="h-4 w-4" /> Confirm variance
                            </Button>
                        </Section>
                    )}

                    {payable && can('B10.4.create') && (
                        <Section title="Post payment" description="Recorded against this invoice — reversed only by another user.">
                            <div className="space-y-3">
                                <FormField label="Amount" required>
                                    <input type="number" min="0" step="0.01" value={form.amount}
                                        onChange={(e) => setForm({ ...form, amount: e.target.value })} className={inputClass} />
                                </FormField>
                                <FormField label="Method" required>
                                    <SearchableSelect value={form.method} onChange={(v) => setForm({ ...form, method: v })}
                                        options={methodOptions} />
                                </FormField>
                                {needsReference && (
                                    <FormField label="Reference" required>
                                        <input value={form.reference} onChange={(e) => setForm({ ...form, reference: e.target.value })}
                                            placeholder="cheque no / bank ref / txn id" className={inputClass} />
                                    </FormField>
                                )}
                                <Button className="w-full" disabled={!valid} onClick={pay}>
                                    <Banknote className="h-4 w-4" /> Post payment
                                </Button>
                            </div>
                        </Section>
                    )}
                </div>
            </div>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {invoice.number}</DialogTitle>
                        <DialogDescription>A bill entered wrongly or never owed — mandatory reason, audited (U-2).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancellation reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel invoice
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!reverseTarget} onOpenChange={(o) => !o && setReverseTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reverse {reverseTarget?.number}</DialogTitle>
                        <DialogDescription>Mandatory reason — the invoice reopens as matched (U-2/F-1).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reversal reason" required>
                        <textarea value={reverseReason} onChange={(e) => setReverseReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setReverseTarget(null)}>Back</Button>
                        <Button variant="destructive" disabled={reverseReason.trim().length < 3} onClick={reverse}>
                            Reverse payment
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
