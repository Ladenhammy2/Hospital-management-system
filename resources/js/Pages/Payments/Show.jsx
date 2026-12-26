import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Banknote, HandCoins, Printer, Send, Undo2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Input } from '@/src/components/ui/inputs';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { Alert } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';


const statusVariant = { unpaid: 'warning', part_paid: 'info', paid: 'success', cancelled: 'destructive' };

/** B9.3 — invoice detail + collect card. C-1: patient identity (name,
 *  MRN, age, sex) sits above the money so the cashier confirms WHO is
 *  paying before anything posts. Amount/method are re-validated
 *  server-side under the invoice lock; client_ref makes a double-
 *  submit replay-safe (V-8). */
export default function PaymentShow({ invoice, items, payments, refunds, paymentMethods, referenceRequired, refundReasons = [], openShift, gateway }) {
    const { can } = usePermissions();
    // V-8 — one key per form-mount; a retried submit returns the same payment.
    const [clientRef] = useState(() => crypto.randomUUID());
    const [refundClientRef] = useState(() => crypto.randomUUID());
    const [form, setForm] = useState({ amount: String(invoice.due), method: 'cash', reference: '' });
    const [reverseTarget, setReverseTarget] = useState(null);
    const [reverseReason, setReverseReason] = useState('');
    // B9.7 — refund form (credit balance from returns) + its reversal.
    const [refundForm, setRefundForm] = useState({ amount: String(invoice.refundable), method: 'cash', reference: '', reason: '' });
    const [reverseRefundTarget, setReverseRefundTarget] = useState(null);
    const [reverseRefundReason, setReverseRefundReason] = useState('');
    // V-13 — gateway request channel (payer phone the provider pushes to).
    const [gwPhone, setGwPhone] = useState('');

    const needsReference = useMemo(() => referenceRequired.includes(form.method), [form.method, referenceRequired]);
    const amount = parseFloat(form.amount);
    const valid = amount > 0 && amount <= invoice.due + 0.005 && form.method && (!needsReference || form.reference.trim());

    const refundNeedsReference = useMemo(() => referenceRequired.includes(refundForm.method), [refundForm.method, referenceRequired]);
    const refundAmount = parseFloat(refundForm.amount);
    const refundValid = refundAmount > 0 && refundAmount <= invoice.refundable + 0.005
        && refundForm.method && refundForm.reason.trim().length >= 3
        && (!refundNeedsReference || refundForm.reference.trim());

    const submitRefund = () => router.post(url(`payments/invoices/${invoice.id}/refund`), {
        amount: refundAmount, method: refundForm.method,
        reference: refundForm.reference.trim() || null,
        reason: refundForm.reason.trim(),
        client_ref: refundClientRef,
    });

    const submitReverseRefund = () => router.post(url(`refunds/${reverseRefundTarget.id}/reverse`), {
        reason: reverseRefundReason,
    }, { preserveScroll: true, onSuccess: () => { setReverseRefundTarget(null); setReverseRefundReason(''); } });

    const submit = () => router.post(url(`payments/invoices/${invoice.id}`), {
        amount, method: form.method,
        reference: form.reference.trim() || null,
        client_ref: clientRef,
    });

    const submitReverse = () => router.post(url(`payments/${reverseTarget.id}/reverse`), {
        reason: reverseReason,
    }, { preserveScroll: true, onSuccess: () => { setReverseTarget(null); setReverseReason(''); } });

    const submitGateway = () => router.post(url(`payments/invoices/${invoice.id}/payment-request`), {
        payer_phone: gwPhone.trim() || null,
    });

    return (
        <AppLayout
            title={`Invoice ${invoice.number}`}
            description="Confirm the patient's identity (C-1), review the lines, then collect."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Payments', href: url('payments') }, { label: invoice.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('payments')}><ArrowLeft className="h-4 w-4" /> Back to worklist</Link>
                </Button>
            </div>

            {/* C-1 — patient identification before any money moves */}
            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">
                            {invoice.patient?.name ?? 'Walk-in sale'}
                        </div>
                        <div className="text-sm text-muted-foreground">
                            {invoice.patient?.mrn && <span className="font-mono">{invoice.patient.mrn}</span>}
                            {invoice.patient?.age && <span className="ml-3">{invoice.patient.age}</span>}
                            {invoice.patient?.sex && <span className="ml-3">{invoice.patient.sex}</span>}
                            {!invoice.patient && <span>No registered patient on this invoice.</span>}
                        </div>
                    </div>
                    <div className="text-right text-sm">
                        <div>Invoice <span className="font-mono font-semibold">{invoice.number}</span></div>
                        <div className="text-muted-foreground">
                            {formatDateTime(invoice.raised_at)}
                            {invoice.source_number && <span className="ml-2">· from {invoice.source_number}</span>}
                        </div>
                        <Badge variant={statusVariant[invoice.status] ?? 'outline'} className="mt-1">
                            {invoice.status.replace('_', ' ')}
                        </Badge>
                    </div>
                </div>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Charge lines" description="Credit lines (returns) post negative.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2 pr-2">Description</th>
                                    <th className="py-2 pr-2 text-right">Qty</th>
                                    <th className="py-2 pr-2 text-right">Unit price</th>
                                    <th className="py-2 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className={cn('border-b last:border-0', i.total < 0 && 'text-red-700')}>
                                        <td className="py-2 pr-2">
                                            {i.description}
                                            {i.price_unresolved && (
                                                <Badge variant="warning" className="ml-2 text-[10px]">price unresolved</Badge>
                                            )}
                                        </td>
                                        <td className="py-2 pr-2 text-right">{i.quantity}</td>
                                        <td className="py-2 pr-2 text-right"><MoneyDisplay amount={i.unit_price} /></td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.total} /></td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t">
                                    <td colSpan={3} className="py-2 pr-2 text-right text-sm text-muted-foreground">Invoice total</td>
                                    <td className="py-2 text-right font-semibold"><MoneyDisplay amount={invoice.total} /></td>
                                </tr>
                                <tr>
                                    <td colSpan={3} className="py-1 pr-2 text-right text-sm text-muted-foreground">Paid to date</td>
                                    <td className="py-1 text-right"><MoneyDisplay amount={invoice.paid} /></td>
                                </tr>
                                <tr>
                                    <td colSpan={3} className="py-1 pr-2 text-right text-sm font-medium">Balance due</td>
                                    <td className="py-1 text-right text-lg font-bold text-amber-700">
                                        <MoneyDisplay amount={invoice.due} />
                                    </td>
                                </tr>
                                {invoice.refundable > 0 && (
                                    <tr>
                                        <td colSpan={3} className="py-1 pr-2 text-right text-sm font-medium text-red-700">Credit balance — refundable</td>
                                        <td className="py-1 text-right text-lg font-bold text-red-700">
                                            <MoneyDisplay amount={invoice.refundable} />
                                        </td>
                                    </tr>
                                )}
                            </tfoot>
                        </table>
                    </Section>

                    <Section title="Payment history" description="Receipts are F-1 ledger entries — reversal, never delete.">
                        {payments.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No payments yet.</p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Receipt</th>
                                        <th className="py-2 pr-2">Method</th>
                                        <th className="py-2 pr-2 text-right">Amount</th>
                                        <th className="py-2 pr-2">Received by</th>
                                        <th className="py-2 pr-2">At</th>
                                        <th className="py-2">Status</th>
                                        <th className="py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((p) => (
                                        <tr key={p.id} className={cn('border-b last:border-0', p.status === 'reversed' && 'opacity-60')}>
                                            <td className="py-2 pr-2 font-mono text-xs">{p.receipt}</td>
                                            <td className="py-2 pr-2">
                                                <span className="capitalize">{p.method}</span>
                                                {p.reference && <span className="ml-1 text-xs text-muted-foreground">({p.reference})</span>}
                                            </td>
                                            <td className="py-2 pr-2 text-right font-medium"><MoneyDisplay amount={p.amount} /></td>
                                            <td className="py-2 pr-2">{p.received_by}</td>
                                            <td className="py-2 pr-2 text-xs">{formatDateTime(p.received_at)}</td>
                                            <td className="py-2">
                                                {p.status === 'reversed'
                                                    ? <Badge variant="destructive" title={p.reversed_reason}>reversed</Badge>
                                                    : <Badge variant="success">posted</Badge>}
                                            </td>
                                            <td className="py-2">
                                                <div className="flex justify-end gap-1">
                                                    <Button size="sm" variant="ghost" asChild title="Print receipt">
                                                        <Link href={url(`payments/${p.id}/receipt`)}><Printer className="h-4 w-4" /></Link>
                                                    </Button>
                                                    {can('B9.3.void') && p.can_reverse && (
                                                        <Button size="sm" variant="ghost" title="Reverse payment"
                                                            onClick={() => setReverseTarget(p)}>
                                                            <Undo2 className="h-4 w-4 text-red-600" />
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>

                    {refunds.length > 0 && (
                        <Section title="Refund history" description="B9.7 — money paid back to the patient; F-1 reversal, never delete.">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Voucher</th>
                                        <th className="py-2 pr-2">Method</th>
                                        <th className="py-2 pr-2 text-right">Amount</th>
                                        <th className="py-2 pr-2">Issued by</th>
                                        <th className="py-2 pr-2">At</th>
                                        <th className="py-2">Status</th>
                                        <th className="py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {refunds.map((r) => (
                                        <tr key={r.id} className={cn('border-b last:border-0', r.status === 'reversed' && 'opacity-60')}
                                            title={r.reason}>
                                            <td className="py-2 pr-2 font-mono text-xs">{r.number}</td>
                                            <td className="py-2 pr-2">
                                                <span className="capitalize">{r.method}</span>
                                                {r.reference && <span className="ml-1 text-xs text-muted-foreground">({r.reference})</span>}
                                            </td>
                                            <td className="py-2 pr-2 text-right font-medium"><MoneyDisplay amount={r.amount} /></td>
                                            <td className="py-2 pr-2">{r.refunded_by}</td>
                                            <td className="py-2 pr-2 text-xs">{formatDateTime(r.refunded_at)}</td>
                                            <td className="py-2">
                                                {r.status === 'reversed'
                                                    ? <Badge variant="destructive" title={r.reversed_reason}>reversed</Badge>
                                                    : <Badge variant="success">posted</Badge>}
                                            </td>
                                            <td className="py-2">
                                                <div className="flex justify-end gap-1">
                                                    {can('B9.7.view') && (
                                                        <Button size="sm" variant="ghost" asChild title="Print voucher">
                                                            <Link href={url(`refunds/${r.id}/receipt`)}><Printer className="h-4 w-4" /></Link>
                                                        </Button>
                                                    )}
                                                    {can('B9.7.void') && r.can_reverse && (
                                                        <Button size="sm" variant="ghost" title="Reverse refund"
                                                            onClick={() => setReverseRefundTarget(r)}>
                                                            <Undo2 className="h-4 w-4 text-red-600" />
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </Section>
                    )}
                </div>

                {/* Collect card — B9.3.create. Sponsor paper never takes
                    till money: the bill settles on the Later Billing desk. */}
                <div>
                    {invoice.payer === 'sponsor' ? (
                        <Section title="Sponsor-billed">
                            <p className="text-sm text-muted-foreground">
                                This invoice is billed to the patient's sponsor — no till
                                collection applies. It settles through the claim lifecycle
                                on <Link href={url('billing/later-billing')}
                                    className="font-medium text-primary underline">Later Billing</Link>.
                            </p>
                        </Section>
                    ) : can('B9.3.create') && invoice.due > 0 && invoice.status !== 'cancelled' ? (
                        <Section title="Take payment"
                            description="Server recomputes the balance under a row lock — overpayments and stale submissions are rejected.">
                            {!openShift ? (
                                <Alert variant="warning" title="No open shift"
                                    description={
                                        <>Every payment binds to an open cashier shift (F-6).{' '}
                                            {can('B9.8.create')
                                                ? <Link href={url('shifts')} className="font-medium underline">Open one first</Link>
                                                : 'Ask a supervisor to open one for you.'}
                                        </>
                                    } />
                            ) : (
                            <div className="space-y-3">
                                <p className="text-xs text-muted-foreground">
                                    Posting to shift <span className="font-mono font-medium">{openShift.shift_number}</span>
                                    {openShift.counter ? ` · ${openShift.counter}` : ''}
                                </p>
                                <FormField label="Amount" required>
                                    <Input type="number" step="any" min="0" value={form.amount}
                                        onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))} />
                                </FormField>
                                <FormField label="Method" required>
                                    {/* A9.6: options are value+label pairs from company config. */}
                                    <SearchableSelect value={form.method}
                                        onChange={(v) => setForm((f) => ({ ...f, method: v }))}
                                        options={paymentMethods} />
                                </FormField>
                                {needsReference && (
                                    <FormField label="Transaction reference" required
                                        hint="Mobile-money code, card auth or bank slip no.">
                                        <Input value={form.reference}
                                            onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))} />
                                    </FormField>
                                )}
                                <Button className="w-full" disabled={!valid} onClick={submit}>
                                    <Banknote className="h-4 w-4" /> Collect {amount > 0 ? '' : ''}
                                </Button>
                                <p className="text-xs text-muted-foreground">
                                    A receipt prints automatically after the payment posts.
                                </p>
                            </div>
                            )}
                        </Section>
                    ) : (
                        <Section title="Take payment">
                            <p className="text-sm text-muted-foreground">
                                {invoice.status === 'cancelled'
                                    ? 'This invoice is cancelled.'
                                    : invoice.due <= 0
                                        ? 'Fully settled — nothing outstanding.'
                                        : 'You do not hold the collect capability.'}
                            </p>
                        </Section>
                    )}

                    {/* V-13 — the gateway channel: request lands at the
                        provider; the callback (payment-scope key) settles
                        it. Not a till — no shift needed. */}
                    {gateway?.enabled && can('B9.3.create')
                        && invoice.due > 0 && invoice.payer !== 'sponsor' && invoice.status !== 'cancelled' && (
                        <Section title="Request gateway payment" className="mt-4"
                            description="Push a payment request to the provider — settlement arrives by callback, never here.">
                            <div className="space-y-3">
                                <FormField label="Payer phone" hint="Mobile-money number the request goes to.">
                                    <Input value={gwPhone} maxLength={30}
                                        onChange={(e) => setGwPhone(e.target.value)} />
                                </FormField>
                                <Button className="w-full" variant="outline" onClick={submitGateway}>
                                    <Send className="h-4 w-4" /> Send request for {formatCurrency(invoice.due)}
                                </Button>
                                {(gateway.requests ?? []).length > 0 && (
                                    <ul className="space-y-1.5 pt-1">
                                        {gateway.requests.map((r) => (
                                            <li key={r.id} className="flex items-center justify-between text-sm">
                                                <span className="font-mono text-xs">{r.ref}</span>
                                                <Badge variant={r.status === 'paid' ? 'default' : r.status === 'failed' ? 'destructive' : 'secondary'}>
                                                    {r.status}{r.status === 'failed' && r.last_error ? ` — ${r.last_error}` : ''}
                                                </Badge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        </Section>
                    )}

                    {/* Refund card — B9.7.create: pay the returns credit back.
                        Refunds also bind to the open shift (F-6). */}
                    {can('B9.7.create') && invoice.refundable > 0 && openShift && (
                        <Section title="Issue refund" className="mt-4"
                            description="Credit balance from returns — the payout is capped at the refundable amount and needs a reason.">
                            <div className="space-y-3">
                                <FormField label="Amount" required>
                                    <Input type="number" step="any" min="0" value={refundForm.amount}
                                        onChange={(e) => setRefundForm((f) => ({ ...f, amount: e.target.value }))} />
                                </FormField>
                                <FormField label="Method" required>
                                    <SearchableSelect value={refundForm.method}
                                        onChange={(v) => setRefundForm((f) => ({ ...f, method: v }))}
                                        options={paymentMethods} />
                                </FormField>
                                {refundNeedsReference && (
                                    <FormField label="Transaction reference" required
                                        hint="Mobile-money code, card reversal or bank slip no.">
                                        <Input value={refundForm.reference}
                                            onChange={(e) => setRefundForm((f) => ({ ...f, reference: e.target.value }))} />
                                    </FormField>
                                )}
                                <FormField label="Reason" required>
                                    {/* A9.16 — master list when configured; free text otherwise. */}
                                    {refundReasons.length > 0 ? (
                                        <SearchableSelect value={refundForm.reason}
                                            onChange={(v) => setRefundForm((f) => ({ ...f, reason: v }))}
                                            options={refundReasons.map((r) => ({ value: r, label: r }))}
                                            placeholder="— refund reason —" />
                                    ) : (
                                        <Input value={refundForm.reason}
                                            placeholder="e.g. Returned dispensed items"
                                            onChange={(e) => setRefundForm((f) => ({ ...f, reason: e.target.value }))} />
                                    )}
                                </FormField>
                                <Button className="w-full" variant="outline" disabled={!refundValid} onClick={submitRefund}>
                                    <HandCoins className="h-4 w-4" /> Refund {refundAmount > 0 ? 'credit' : ''}
                                </Button>
                                <p className="text-xs text-muted-foreground">
                                    A refund voucher prints automatically after it posts.
                                </p>
                            </div>
                        </Section>
                    )}
                </div>
            </div>

            {/* Reverse dialog — F-1 with mandatory reason, Z-4 enforced server-side */}
            <Dialog open={!!reverseTarget} onOpenChange={() => setReverseTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reverse receipt {reverseTarget?.receipt}</DialogTitle>
                        <DialogDescription>
                            F-1 — the payment stays in the ledger marked reversed; the invoice
                            balance rolls back. Your name goes on the reversal (Z-4).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <Input value={reverseReason}
                            onChange={(e) => setReverseReason(e.target.value)}
                            placeholder="e.g. Wrong amount tendered" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReverseTarget(null)}>Cancel</Button>
                        <Button variant="destructive" disabled={reverseReason.trim().length < 3}
                            onClick={submitReverse}>Reverse payment</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Reverse-refund dialog — F-1, Z-4 second user server-side */}
            <Dialog open={!!reverseRefundTarget} onOpenChange={() => setReverseRefundTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reverse refund {reverseRefundTarget?.number}</DialogTitle>
                        <DialogDescription>
                            The voucher stays in the ledger marked reversed and the credit
                            balance returns to the invoice. Your name goes on it (Z-4).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <Input value={reverseRefundReason}
                            onChange={(e) => setReverseRefundReason(e.target.value)}
                            placeholder="e.g. Refund issued to the wrong person" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReverseRefundTarget(null)}>Cancel</Button>
                        <Button variant="destructive" disabled={reverseRefundReason.trim().length < 3}
                            onClick={submitReverseRefund}>Reverse refund</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
