import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CheckCircle2, Printer, Send, TriangleAlert, Wallet, XCircle } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Alert } from '@/src/components/ui/feedback';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const statusVariant = { draft: 'outline', dispatched: 'info', cancelled: 'destructive' };
const creditVariant = { open: 'warning', part_settled: 'info', settled: 'success', none: 'outline' };

/** B10.11 — one supplier return: who drafted, who dispatched (Z-4 —
 *  creator can't release their own goods; B10.11S overrides), the
 *  batch-pinned legs, and the credit claim settling against supplier
 *  invoices / refund / write-off. */
export default function Show({ ret, items, applications, creditInvoices }) {
    const { can } = usePermissions();
    const selfOverride = can('B10.11S.approve');
    const blockedDispatch = ret.own_return && !selfOverride;
    const blockedWriteoff = ret.own_dispatch && !selfOverride;

    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [creditInv, setCreditInv] = useState('');
    const [creditAmt, setCreditAmt] = useState('');
    const [woOpen, setWoOpen] = useState(false);
    const [woReason, setWoReason] = useState('');
    const [rfOpen, setRfOpen] = useState(false);
    const [rfNote, setRfNote] = useState('');
    const [errors, setErrors] = useState({});

    const dispatch = () => router.post(url(`supplier-returns/${ret.id}/dispatch`), {}, {
        onError: (e) => setErrors(e),
    });
    const cancel = () => router.post(url(`supplier-returns/${ret.id}/cancel`), { reason: cancelReason }, {
        preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); },
        onError: (e) => setErrors(e),
    });
    const applyCredit = () => router.post(url(`supplier-returns/${ret.id}/credit`), {
        supplier_invoice_id: creditInv, amount: parseFloat(creditAmt),
    }, { onSuccess: () => { setCreditInv(''); setCreditAmt(''); }, onError: (e) => setErrors(e) });
    const writeoff = () => router.post(url(`supplier-returns/${ret.id}/writeoff`), { reason: woReason }, {
        preserveScroll: true, onSuccess: () => { setWoOpen(false); setWoReason(''); },
        onError: (e) => setErrors(e),
    });
    const refund = () => router.post(url(`supplier-returns/${ret.id}/refund`), { note: rfNote }, {
        preserveScroll: true, onSuccess: () => { setRfOpen(false); setRfNote(''); },
        onError: (e) => setErrors(e),
    });

    return (
        <AppLayout
            title={ret.number}
            description={`${ret.store} → ${ret.supplier}`}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Supplier returns', href: url('supplier-returns') }, { label: ret.number }]}
        >
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Badge variant={statusVariant[ret.status] ?? 'outline'} className="text-sm">{ret.status}</Badge>
                <span className="text-sm text-muted-foreground">
                    raised by {ret.created_by} · {formatDateTime(ret.created_at)}
                </span>
                {ret.dispatched_by && (
                    <span className="text-sm text-muted-foreground">
                        · dispatched by {ret.dispatched_by} {formatDateTime(ret.dispatched_at)}
                    </span>
                )}
                {ret.status === 'dispatched' && (
                    <Button size="sm" variant="outline" asChild>
                        <Link href={url(`supplier-returns/${ret.id}/print`)}>
                            <Printer className="h-4 w-4" /> Dispatch note
                        </Link>
                    </Button>
                )}
            </div>
            {ret.note && <p className="mb-4 text-sm text-muted-foreground">{ret.note}</p>}
            {ret.cancel_reason && (
                <Alert variant="destructive" className="mb-4" title="Cancelled" description={ret.cancel_reason} />
            )}
            {errors.return && <Alert variant="destructive" className="mb-4" title={errors.return} />}
            {errors.store && <Alert variant="destructive" className="mb-4" title={errors.store} />}
            {errors.approval && <Alert variant="destructive" className="mb-4" title={errors.approval} />}
            {errors.lines && <Alert variant="destructive" className="mb-4" title={errors.lines} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Lines" description="Each line leaves one batch — expired and quarantined batches are returnable by design.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Item / batch</th>
                                    <th className="pb-2">Reason</th>
                                    <th className="pb-2 text-right">Qty</th>
                                    <th className="pb-2 text-right">Unit cost</th>
                                    <th className="pb-2 text-right">Value</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className="border-b last:border-0">
                                        <td className="py-2 pr-2">
                                            <div className="font-medium">
                                                {i.drug}
                                                {i.controlled && <Badge variant="destructive" className="ml-2 text-[10px]">C-8</Badge>}
                                            </div>
                                            <div className="font-mono text-xs text-muted-foreground">
                                                {i.grn ? `${i.grn} · ` : ''}batch {i.batch_no ?? '—'}
                                                {i.expires_at ? ` · exp ${formatDate(i.expires_at)}` : ''}
                                                {i.leg_posted ? ' · leg posted' : ''}
                                            </div>
                                        </td>
                                        <td className="py-2 text-xs">{i.reason ?? '—'}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.quantity)}</td>
                                        <td className="py-2 text-right"><MoneyDisplay amount={i.unit_cost} /></td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={i.line_value} /></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Actions">
                        <div className="space-y-2">
                            {ret.status === 'draft' && can('B10.11.approve') && ret.can_dispatch && !blockedDispatch && (
                                <Button className="w-full" onClick={dispatch}>
                                    <Send className="h-4 w-4" /> Dispatch to supplier
                                </Button>
                            )}
                            {ret.status === 'draft' && blockedDispatch && (
                                <Alert variant="warning" title="Custody SoD (Z-4)"
                                    description="You drafted this return — a different user must dispatch it." />
                            )}
                            {ret.status === 'draft' && ret.own_return && selfOverride && (
                                <p className="text-xs text-muted-foreground">
                                    Dispatching your own draft — B10.11S override, still audited.
                                </p>
                            )}
                            {ret.status === 'draft' && !ret.can_dispatch && (
                                <Alert variant="warning" title="Not your store"
                                    description="You aren't assigned to this store (I-9) — a store member dispatches." />
                            )}
                            {ret.status === 'draft' && can('B10.11.void') && (
                                <Button className="w-full" variant="destructive" onClick={() => setCancelOpen(true)}>
                                    <XCircle className="h-4 w-4" /> Cancel return
                                </Button>
                            )}
                        </div>
                    </Section>

                    {ret.status === 'dispatched' && (
                        <Section title="Credit" description="The supplier owes this value — apply it to a cleared invoice, record a cash refund, or write it off.">
                            <div className="space-y-2 text-sm">
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">Credit value</span>
                                    <MoneyDisplay amount={ret.credit_total} />
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">Still open</span>
                                    <MoneyDisplay amount={ret.credit_open} />
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-muted-foreground">Status</span>
                                    <Badge variant={creditVariant[ret.credit_status] ?? 'outline'}>
                                        {ret.credit_status.replace('_', ' ')}
                                    </Badge>
                                </div>
                            </div>

                            {applications.length > 0 && (
                                <div className="mt-3 space-y-1 border-t pt-2 text-xs">
                                    {applications.map((a) => (
                                        <div key={a.id} className="flex justify-between">
                                            <Link href={url(`procurement/invoices/${a.invoice_id}`)}
                                                className="font-mono text-blue-700 hover:underline">{a.invoice}</Link>
                                            <MoneyDisplay amount={a.amount} />
                                        </div>
                                    ))}
                                </div>
                            )}
                            {ret.refund_amount !== null && (
                                <p className="mt-2 border-t pt-2 text-xs text-muted-foreground">
                                    Refunded <MoneyDisplay amount={ret.refund_amount} /> by {ret.refunded_by} — {ret.refund_note}
                                </p>
                            )}
                            {ret.writeoff_amount !== null && (
                                <p className="mt-2 border-t pt-2 text-xs text-muted-foreground">
                                    Written off <MoneyDisplay amount={ret.writeoff_amount} /> by {ret.writtenoff_by} — {ret.writeoff_reason}
                                </p>
                            )}

                            {ret.credit_open > 0.004 && can('B10.11.edit') && (
                                <div className="mt-3 space-y-2 border-t pt-3">
                                    {creditInvoices.length > 0 && (
                                        <>
                                            <FormField label="Apply to invoice" error={errors.supplier_invoice_id}>
                                                <SearchableSelect value={creditInv} onChange={setCreditInv}
                                                    options={creditInvoices.map((i) => ({
                                                        value: i.id,
                                                        label: `${i.sinv_number} — due ${i.balance}`,
                                                    }))} />
                                            </FormField>
                                            <div className="flex gap-2">
                                                <input type="number" min="0" step="any" value={creditAmt}
                                                    onChange={(e) => setCreditAmt(e.target.value)}
                                                    placeholder="Amount" className={`${inputClass} text-right`} />
                                                <Button size="sm" disabled={!creditInv || !(parseFloat(creditAmt) > 0)}
                                                    onClick={applyCredit}>
                                                    <Wallet className="h-4 w-4" /> Apply
                                                </Button>
                                            </div>
                                            {errors.amount && <p className="text-xs text-red-600">{errors.amount}</p>}
                                            {errors.invoice && <p className="text-xs text-red-600">{errors.invoice}</p>}
                                        </>
                                    )}
                                    <div className="flex gap-2">
                                        <Button size="sm" variant="outline" className="flex-1" onClick={() => setRfOpen(true)}>
                                            Record refund
                                        </Button>
                                        {blockedWriteoff ? (
                                            <span className="flex-1 text-center text-xs text-muted-foreground self-center">
                                                write-off needs a second user (Z-4)
                                            </span>
                                        ) : (
                                            <Button size="sm" variant="outline" className="flex-1" onClick={() => setWoOpen(true)}>
                                                Write off
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            )}
                            {ret.credit_status === 'settled' && (
                                <div className="mt-3 flex items-center gap-2 border-t pt-3 text-sm text-emerald-700">
                                    <CheckCircle2 className="h-4 w-4" /> Credit fully settled.
                                </div>
                            )}
                            {ret.status === 'dispatched' && ret.credit_open > 0.004 && (
                                <div className="mt-2 flex items-start gap-2 text-xs text-amber-700">
                                    <TriangleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    Open credit stays visible here until applied, refunded or written off.
                                </div>
                            )}
                        </Section>
                    )}
                </div>
            </div>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {ret.number}</DialogTitle>
                        <DialogDescription>Draft only — no stock has moved. The reason is audited (U-2).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel return
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={woOpen} onOpenChange={setWoOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Write off credit — {ret.number}</DialogTitle>
                        <DialogDescription>
                            The supplier refused the claim; the remaining <MoneyDisplay amount={ret.credit_open} /> stops being owed.
                            Second-user act (Z-4), audited with your reason.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea value={woReason} onChange={(e) => setWoReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setWoOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={woReason.trim().length < 3} onClick={writeoff}>
                            Write off credit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={rfOpen} onOpenChange={setRfOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Record refund — {ret.number}</DialogTitle>
                        <DialogDescription>
                            The supplier paid the open <MoneyDisplay amount={ret.credit_open} /> back in cash.
                            This is a stamp, not a money document — bookkeeping of the refund is your cash desk's job.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Supplier reference" required>
                        <input value={rfNote} onChange={(e) => setRfNote(e.target.value)} maxLength={300}
                            placeholder="credit note / payment ref" className={inputClass} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setRfOpen(false)}>Back</Button>
                        <Button disabled={rfNote.trim().length < 3} onClick={refund}>Record refund</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
