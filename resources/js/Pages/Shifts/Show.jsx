import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, DoorClosed, Printer } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const statusVariant = { open: 'success', closed: 'warning', approved: 'secondary' };

/** B9.8 — shift detail: the cash ledger legs bound to the till, the
 *  expected-vs-declared reconciliation at close, and the supervisor
 *  sign-off (Z-4 — the cashier can never approve their own shift). */
export default function ShiftShow({ shift, payments, refunds }) {
    const { can } = usePermissions();
    const [closeOpen, setCloseOpen] = useState(false);
    const [declared, setDeclared] = useState(String(shift.expected));
    const [varianceReason, setVarianceReason] = useState('');
    const [approveOpen, setApproveOpen] = useState(false);
    const [approvalNote, setApprovalNote] = useState('');

    const declaredNum = parseFloat(declared);
    const previewVariance = isNaN(declaredNum) ? 0 : +(declaredNum - shift.expected).toFixed(2);
    const needsReason = Math.abs(previewVariance) > 0.005;

    const close = () => router.post(url(`shifts/${shift.id}/close`), {
        declared_cash: declaredNum, variance_reason: varianceReason.trim() || null,
    }, { preserveScroll: true, onSuccess: () => setCloseOpen(false) });

    const approve = () => router.post(url(`shifts/${shift.id}/approve`), {
        note: approvalNote.trim() || null,
    }, { preserveScroll: true, onSuccess: () => { setApproveOpen(false); setApprovalNote(''); } });

    return (
        <AppLayout
            title={`Shift ${shift.number}`}
            description="Till session — bound payments and refunds, counted-cash close, supervisor approval (F-6)."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Shifts', href: url('shifts') }, { label: shift.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('shifts')}><ArrowLeft className="h-4 w-4" /> Back to shifts</Link>
                </Button>
            </div>

            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">{shift.cashier}</div>
                        <div className="text-sm text-muted-foreground">
                            {shift.counter ?? 'No counter'} · opened {formatDateTime(shift.opened_at)}
                        </div>
                        {shift.note && <div className="mt-1 text-xs text-muted-foreground">{shift.note}</div>}
                    </div>
                    <div className="text-right text-sm">
                        <div>Shift <span className="font-mono font-semibold">{shift.number}</span></div>
                        <Badge variant={statusVariant[shift.status] ?? 'outline'} className="mt-1">{shift.status}</Badge>
                    </div>
                </div>
                {shift.status !== 'open' && (
                    <div className="mt-2 text-xs text-muted-foreground">
                        Closed by {shift.closed_by} · {formatDateTime(shift.closed_at)}
                        {shift.approved_by && <span className="ml-2">· approved by {shift.approved_by} · {formatDateTime(shift.approved_at)}</span>}
                        {shift.approval_note && <span className="ml-2">· “{shift.approval_note}”</span>}
                    </div>
                )}
                {shift.variance !== null && Math.abs(shift.variance) > 0.005 && (
                    <Alert variant={shift.variance < 0 ? 'destructive' : 'warning'} className="mt-3"
                        title={`Variance ${shift.variance < 0 ? 'shortage' : 'overage'}`}
                        description={shift.variance_reason ?? 'No reason recorded.'} />
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Cash in — payments" description="Posted receipts bound to this shift.">
                        {payments.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No payments on this shift.</p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Receipt</th>
                                        <th className="py-2 pr-2">Invoice</th>
                                        <th className="py-2 pr-2">Method</th>
                                        <th className="py-2 pr-2">At</th>
                                        <th className="py-2">Status</th>
                                        <th className="py-2 text-right">Amount</th>
                                        <th className="py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((p) => (
                                        <tr key={p.id} className={cn('border-b last:border-0', p.status === 'reversed' && 'opacity-60')}>
                                            <td className="py-2 pr-2 font-mono text-xs">{p.receipt}</td>
                                            <td className="py-2 pr-2 font-mono text-xs">{p.invoice}</td>
                                            <td className="py-2 pr-2 capitalize">{p.method}</td>
                                            <td className="py-2 pr-2 text-xs">{formatDateTime(p.at)}</td>
                                            <td className="py-2"><Badge variant={p.status === 'posted' ? 'success' : 'destructive'}>{p.status}</Badge></td>
                                            <td className="py-2 text-right"><MoneyDisplay amount={p.amount} /></td>
                                            <td className="py-2 text-right">
                                                <Button size="sm" variant="ghost" asChild title="Receipt">
                                                    <Link href={url(`payments/${p.id}/receipt`)}><Printer className="h-4 w-4" /></Link>
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>

                    <Section title="Cash out — refunds" description="Vouchers paid from this drawer.">
                        {refunds.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No refunds on this shift.</p>
                        ) : (
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="py-2 pr-2">Voucher</th>
                                        <th className="py-2 pr-2">Invoice</th>
                                        <th className="py-2 pr-2">Method</th>
                                        <th className="py-2 pr-2">At</th>
                                        <th className="py-2">Status</th>
                                        <th className="py-2 text-right">Amount</th>
                                        <th className="py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {refunds.map((r) => (
                                        <tr key={r.id} className={cn('border-b last:border-0', r.status === 'reversed' && 'opacity-60')}>
                                            <td className="py-2 pr-2 font-mono text-xs">{r.number}</td>
                                            <td className="py-2 pr-2 font-mono text-xs">{r.invoice}</td>
                                            <td className="py-2 pr-2 capitalize">{r.method}</td>
                                            <td className="py-2 pr-2 text-xs">{formatDateTime(r.at)}</td>
                                            <td className="py-2"><Badge variant={r.status === 'posted' ? 'success' : 'destructive'}>{r.status}</Badge></td>
                                            <td className="py-2 text-right"><MoneyDisplay amount={r.amount} /></td>
                                            <td className="py-2 text-right">
                                                <Button size="sm" variant="ghost" asChild title="Voucher">
                                                    <Link href={url(`refunds/${r.id}/receipt`)}><Printer className="h-4 w-4" /></Link>
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Reconciliation">
                        <dl className="space-y-2 text-sm">
                            <div className="flex justify-between"><dt className="text-muted-foreground">Opening float</dt><dd><MoneyDisplay amount={shift.opening_float} /></dd></div>
                            <div className="flex justify-between"><dt className="text-muted-foreground">Expected in drawer</dt>
                                <dd className="font-semibold"><MoneyDisplay amount={shift.expected} /></dd></div>
                            {shift.declared !== null && (
                                <>
                                    <div className="flex justify-between"><dt className="text-muted-foreground">Counted</dt><dd><MoneyDisplay amount={shift.declared} /></dd></div>
                                    <div className="flex justify-between border-t pt-2">
                                        <dt className="font-medium">Variance</dt>
                                        <dd className={cn('font-bold', Math.abs(shift.variance) > 0.005 ? 'text-red-700' : 'text-emerald-700')}>
                                            <MoneyDisplay amount={shift.variance} />
                                        </dd>
                                    </div>
                                </>
                            )}
                        </dl>
                    </Section>

                    <Section title="Actions">
                        <div className="space-y-2">
                            {shift.status === 'open' && shift.own && can('B9.8.edit') && (
                                <Button className="w-full" onClick={() => setCloseOpen(true)}>
                                    <DoorClosed className="h-4 w-4" /> Count cash & close
                                </Button>
                            )}
                            {shift.status === 'closed' && can('B9.8.approve') && (!shift.own || can('B9.8S.approve')) && (
                                <Button className="w-full" onClick={() => setApproveOpen(true)}>
                                    <CheckCircle2 className="h-4 w-4" /> Approve shift
                                </Button>
                            )}
                            {shift.status === 'closed' && shift.own && !can('B9.8S.approve') && (
                                <p className="text-xs text-muted-foreground">
                                    Awaiting a supervisor's approval — you can't approve your own till (Z-4).
                                </p>
                            )}
                        </div>
                    </Section>
                </div>
            </div>

            {/* Close dialog — counted cash + mandatory variance reason */}
            <Dialog open={closeOpen} onOpenChange={setCloseOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Close {shift.number}</DialogTitle>
                        <DialogDescription>
                            Count the drawer. The expected amount is derived from posted legs —
                            a non-zero variance needs a reason (F-6). Closing makes the shift read-only.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Counted cash" required
                        hint={`Ledger expects ${shift.expected} in the drawer.`}>
                        <input type="number" step="any" min="0" value={declared} className={inputClass}
                            onChange={(e) => setDeclared(e.target.value)} />
                    </FormField>
                    {needsReason && (
                        <FormField label={`Variance reason (${previewVariance > 0 ? '+' : ''}${previewVariance})`} required>
                            <input value={varianceReason} className={inputClass}
                                placeholder="e.g. Missing receipt, miscounted coins"
                                onChange={(e) => setVarianceReason(e.target.value)} />
                        </FormField>
                    )}
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCloseOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={isNaN(declaredNum) || (needsReason && varianceReason.trim().length < 3)}
                            onClick={close}>Close shift</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Approve dialog — supervisor sign-off */}
            <Dialog open={approveOpen} onOpenChange={setApproveOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Approve {shift.number}</DialogTitle>
                        <DialogDescription>
                            Sign off the reconciliation{Math.abs(shift.variance ?? 0) > 0.005
                                ? ` — declared ${shift.declared} vs expected ${shift.expected} (${shift.variance_reason ?? 'no reason'})`
                                : ' — the drawer balanced'}.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Note (optional)">
                        <input value={approvalNote} className={inputClass}
                            onChange={(e) => setApprovalNote(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setApproveOpen(false)}>Back</Button>
                        <Button onClick={approve}>Approve shift</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
