import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft, Ban, FileText, HelpCircle, Printer, RefreshCcw, Reply, Send,
    Undo2, Wallet, XCircle,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { Alert, EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const statusVariant = {
    draft: 'secondary', submitted: 'info', queried: 'warning',
    resubmitted: 'info', part_paid: 'warning', paid: 'success',
    rejected: 'destructive', cancelled: 'outline',
};
const eventVariant = {
    prepared: 'secondary', submitted: 'info', queried: 'warning',
    answered: 'info', resubmitted: 'info', rejected: 'destructive',
    remitted: 'success', reversed: 'destructive', part_paid: 'warning',
    paid: 'success', cancelled: 'destructive',
};

/** B11.2/B11.3 — the claim paper and its tracking feed: bill set,
 *  pre-auth coverage, remittance legs, and the append-only event
 *  timeline. Lifecycle verbs: submit (B9.4), query/answer (B11.2),
 *  cancel (B11.2 void, Z-4 second user once sent). Remittance posting
 *  arrives with B11.4. */
export default function ClaimShow({ claim, invoices, remittances, events }) {
    const { can, user } = usePermissions();
    const [dialog, setDialog] = useState(null); // 'query'|'answer'|'cancel'|'reject'|'resubmit'
    const [note, setNote] = useState('');
    const [insurerRef, setInsurerRef] = useState('');
    const [remitOpen, setRemitOpen] = useState(false);
    const [reverseTarget, setReverseTarget] = useState(null);
    const [remit, setRemit] = useState({ amount: '', method: 'bank', reference: '', legs: {}, ref: '' });

    const post = (path, data, onDone) => router.post(url(path), data,
        { preserveScroll: true, onSuccess: onDone });
    const submitClaim = () => post(`billing/claims/${claim.id}/submit`, {}, () => {});
    const openDialog = (kind) => { setNote(''); setInsurerRef(''); setDialog(kind); };
    const submitDialog = () => {
        const map = {
            query: { path: `billing/claims/${claim.id}/query`, data: { note: note.trim() } },
            answer: { path: `billing/claims/${claim.id}/answer`, data: { note: note.trim() } },
            cancel: { path: `billing/claims/${claim.id}/cancel`, data: { reason: note.trim() } },
            reject: { path: `billing/claims/${claim.id}/reject`, data: { reason: note.trim(), insurer_ref: insurerRef.trim() || null } },
            resubmit: { path: `billing/claims/${claim.id}/resubmit`, data: { note: note.trim() || null } },
        };
        const { path, data } = map[dialog];
        post(path, data, () => setDialog(null));
    };

    const cancellable = ['draft', 'submitted', 'queried', 'resubmitted'].includes(claim.status)
        && claim.paid <= 0.004;
    // Z-4 mirror — the sender can't kill their own sent paper.
    const selfSent = claim.status !== 'draft'
        && user?.id === (claim.resubmitted_by_id ?? claim.submitted_by_id);
    const remittable = ['submitted', 'queried', 'resubmitted', 'part_paid'].includes(claim.status);
    const rejectable = remittable; // same live-paper set
    const resubmittable = ['rejected', 'queried'].includes(claim.status);
    const openBills = invoices.filter((i) => i.due > 0.004);

    // B11.4 — amount keyed → legs auto-fill oldest-first; lines stay
    // editable so the poster can match the insurer's own split.
    const openRemit = () => {
        setRemit({ amount: '', method: 'bank', reference: '', legs: {}, ref: crypto.randomUUID() });
        setRemitOpen(true);
    };
    const setRemitAmount = (raw) => {
        const amount = parseFloat(raw) || 0;
        const legs = {};
        let remaining = amount;
        for (const inv of openBills) {
            if (remaining <= 0.004) break;
            const leg = Math.min(inv.due, remaining);
            legs[inv.id] = leg.toFixed(2);
            remaining -= leg;
        }
        setRemit((r) => ({ ...r, amount: raw, legs }));
    };
    const legSum = Object.values(remit.legs).reduce((s, v) => s + (parseFloat(v) || 0), 0);
    const remitAmount = parseFloat(remit.amount) || 0;
    const needsRef = ['bank', 'cheque', 'mobile'].includes(remit.method);
    const remitReady = remitAmount > 0
        && Math.abs(legSum - remitAmount) < 0.01
        && (!needsRef || remit.reference.trim())
        && openBills.length > 0;
    const postRemit = () => router.post(url(`billing/claims/${claim.id}/remittances`), {
        amount: remitAmount,
        method: remit.method,
        reference: remit.reference.trim() || null,
        client_ref: remit.ref,
        allocations: Object.fromEntries(Object.entries(remit.legs)
            .map(([k, v]) => [k, parseFloat(v) || 0]).filter(([, v]) => v > 0)),
    }, { preserveScroll: true, onSuccess: () => setRemitOpen(false) });

    const postReverse = () => router.post(url(`billing/remittances/${reverseTarget.id}/reverse`),
        { reason: note.trim() }, { preserveScroll: true, onSuccess: () => setReverseTarget(null) });

    const invoiceCols = [
        {
            accessorKey: 'number', header: 'Invoice',
            cell: ({ row }) => (
                <Link href={url(`billing/invoices/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-primary hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        {
            accessorKey: 'source', header: 'Source',
            cell: ({ getValue }) => <Badge variant="outline" className="capitalize">{getValue()}</Badge>,
        },
        { accessorKey: 'raised_at', header: 'Raised', cell: ({ getValue }) => <span className="text-sm">{formatDateTime(getValue())}</span> },
        { accessorKey: 'total', header: 'Total', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'paid', header: 'Settled', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={{ unpaid: 'warning', part_paid: 'warning', paid: 'success', cancelled: 'destructive' }[getValue()] ?? 'outline'}>
                    {getValue().replace('_', ' ')}
                </Badge>
            ),
        },
    ];

    return (
        <AppLayout
            title={claim.number}
            description={`Insurance claim — ${claim.sponsor ?? 'sponsor'} · attempt ${claim.attempt}`}
            breadcrumbs={[
                { label: 'Billing' },
                { label: 'Claims', href: url('billing/claims') },
                { label: claim.number },
            ]}
        >
            <div className="mb-4 flex items-center justify-between">
                <Button variant="outline" size="sm" asChild>
                    <Link href={url('billing/claims')}><ArrowLeft className="h-4 w-4" /> Claims</Link>
                </Button>
                <div className="flex gap-2">
                    {can('B11.3.view') && (
                        <Button variant="outline" size="sm" asChild>
                            <a href={url(`billing/claims/${claim.id}/print`)} target="_blank" rel="noreferrer">
                                <Printer className="h-4 w-4" /> Print paper
                            </a>
                        </Button>
                    )}
                    {claim.status === 'draft' && can('B9.4.edit') && (
                        <Button size="sm" onClick={submitClaim}><Send className="h-4 w-4" /> Submit claim</Button>
                    )}
                    {remittable && can('B11.4.create') && openBills.length > 0 && (
                        <Button size="sm" onClick={openRemit}><Wallet className="h-4 w-4" /> Post remittance</Button>
                    )}
                    {['submitted', 'resubmitted'].includes(claim.status) && can('B11.2.edit') && (
                        <Button size="sm" variant="outline" onClick={() => openDialog('query')}>
                            <HelpCircle className="h-4 w-4" /> Insurer query
                        </Button>
                    )}
                    {claim.status === 'queried' && can('B11.2.edit') && (
                        <Button size="sm" onClick={() => openDialog('answer')}>
                            <Reply className="h-4 w-4" /> Answer &amp; resubmit
                        </Button>
                    )}
                    {resubmittable && can('B11.5.create') && (
                        <Button size="sm" onClick={() => openDialog('resubmit')}>
                            <RefreshCcw className="h-4 w-4" /> Resubmit
                        </Button>
                    )}
                    {rejectable && can('B11.5.edit') && (
                        <Button size="sm" variant="outline" onClick={() => openDialog('reject')}>
                            <XCircle className="h-4 w-4" /> Record rejection
                        </Button>
                    )}
                    {cancellable && can('B11.2.void') && (
                        <Button size="sm" variant="destructive" onClick={() => openDialog('cancel')}>
                            <Ban className="h-4 w-4" /> Withdraw claim
                        </Button>
                    )}
                </div>
            </div>

            {claim.exceeds_limit && (
                <Alert variant="warning" className="mb-4" title="Over coverage limit">
                    The claimed set runs past the member's coverage limit
                    {claim.coverage?.limit != null && <> (<MoneyDisplay amount={claim.coverage.limit} />)</>} — the insurer may short-pay or reject (D5 advisory).
                </Alert>
            )}
            {claim.sponsor_requires_preauth && (
                <Alert variant={claim.preauth ? 'info' : 'warning'} className="mb-4"
                    title={claim.preauth ? `Pre-auth ${claim.preauth.number} covers this claim` : 'Pre-authorization required'}>
                    {claim.preauth
                        ? <>Approved <MoneyDisplay amount={claim.preauth.approved} />{claim.preauth.valid_to ? ` · valid until ${formatDate(claim.preauth.valid_to)}` : ''}</>
                        : <>This sponsor requires pre-authorization and none is linked — submission is refused until one covers the amount (B11.1).</>}
                </Alert>
            )}
            {claim.status === 'queried' && claim.query_note && (
                <Alert variant="warning" className="mb-4" title={`Insurer query — ${formatDateTime(claim.queried_at)}`}>
                    {claim.query_note}
                </Alert>
            )}
            {claim.status === 'rejected' && (
                <Alert variant="destructive" className="mb-4" title={`Rejected — ${formatDateTime(claim.rejected_at)}`}>
                    {claim.rejection_reason}{claim.rejection_ref ? ` · insurer ref ${claim.rejection_ref}` : ''}
                </Alert>
            )}
            {claim.status === 'cancelled' && (
                <Alert variant="default" className="mb-4" title={`Cancelled — ${formatDateTime(claim.cancelled_at)}`}>
                    {claim.cancel_reason}
                </Alert>
            )}

            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <StatCard title="Status" value={<Badge variant={statusVariant[claim.status] ?? 'outline'}>{claim.status.replace('_', ' ')}</Badge>} icon={FileText} />
                <StatCard title="Claimed" value={<MoneyDisplay amount={claim.amount} />} icon={FileText} />
                <StatCard title="Remitted" value={<MoneyDisplay amount={claim.paid} />} icon={FileText} />
                <StatCard title="Live bills" value={<MoneyDisplay amount={claim.live_total} />} icon={FileText} />
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="space-y-4 lg:col-span-2">
                    <Section title="Bill set" description={`${invoices.length} invoice(s) ride this paper — B9.12 groups one coverage per claim.`}>
                        <DataTable columns={invoiceCols} data={invoices} pageSize={15} searchPlaceholder="Filter…" />
                    </Section>

                    <Section title="Remittances" description="Sponsor settlement papers (B11.4) and their per-invoice legs.">
                        {remittances.length === 0 ? (
                            <EmptyState icon={FileText} title="No remittances"
                                description="Sponsor payments against this claim post here (B11.4)." />
                        ) : (
                            <div className="space-y-3">
                                {remittances.map((r) => (
                                    <div key={r.id} className="rounded-md border px-3 py-2 text-sm">
                                        <div className="flex items-center justify-between">
                                            <span className="font-mono text-xs font-semibold">{r.number}</span>
                                            <Badge variant={r.status === 'posted' ? 'success' : 'destructive'}>{r.status}</Badge>
                                        </div>
                                        <div className="mt-1 flex items-center justify-between">
                                            <MoneyDisplay amount={r.amount} />
                                            <span className="text-xs text-muted-foreground">
                                                {r.method}{r.reference ? ` · ${r.reference}` : ''} · {formatDateTime(r.received_at)} by {r.received_by}
                                            </span>
                                        </div>
                                        <ul className="mt-1 space-y-0.5 text-xs text-muted-foreground">
                                            {r.legs.map((l, i) => (
                                                <li key={i} className="flex justify-between">
                                                    <span className="font-mono">{l.invoice}</span>
                                                    <MoneyDisplay amount={l.amount} />
                                                </li>
                                            ))}
                                        </ul>
                                        {r.status === 'reversed' ? (
                                            <div className="mt-1 text-xs text-destructive">
                                                Reversed by {r.reversed_by}: {r.reversed_reason}
                                            </div>
                                        ) : can('B11.4.void') && (
                                            <div className="mt-1 flex justify-end">
                                                <Button size="sm" variant="ghost" className="h-6 text-xs text-destructive"
                                                    disabled={user?.id === r.received_by_id}
                                                    title={user?.id === r.received_by_id
                                                        ? 'You posted this — a second user reverses it (Z-4)' : ''}
                                                    onClick={() => { setNote(''); setReverseTarget(r); }}>
                                                    <Undo2 className="h-3 w-3" /> Reverse
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Paper" description="Who, what coverage, when.">
                        <dl className="space-y-2 text-sm">
                            <div className="flex justify-between"><dt className="text-muted-foreground">Patient</dt><dd>{claim.patient?.name} <span className="font-mono text-xs text-muted-foreground">{claim.patient?.mrn}</span></dd></div>
                            <div className="flex justify-between"><dt className="text-muted-foreground">Member</dt><dd className="font-mono text-xs">{claim.coverage?.member_no ?? '—'}</dd></div>
                            <div className="flex justify-between"><dt className="text-muted-foreground">Policy</dt><dd className="font-mono text-xs">{claim.coverage?.policy_no ?? '—'}</dd></div>
                            <div className="flex justify-between"><dt className="text-muted-foreground">Attempt</dt><dd>#{claim.attempt}</dd></div>
                            <div className="flex justify-between"><dt className="text-muted-foreground">Prepared</dt><dd className="text-xs">{claim.prepared_by} · {formatDateTime(claim.created_at)}</dd></div>
                            {claim.submitted_at && <div className="flex justify-between"><dt className="text-muted-foreground">Submitted</dt><dd className="text-xs">{claim.submitted_by} · {formatDateTime(claim.submitted_at)}</dd></div>}
                            {claim.notes && <div><dt className="text-muted-foreground">Notes</dt><dd className="mt-1 text-xs">{claim.notes}</dd></div>}
                        </dl>
                    </Section>

                    <Section title="Timeline" description="Append-only tracking feed (B11.3).">
                        {events.length === 0 ? (
                            <p className="text-sm text-muted-foreground">No events yet.</p>
                        ) : (
                            <ol className="relative ml-2 space-y-3 border-l pl-4">
                                {events.map((e, i) => (
                                    <li key={i} className="text-sm">
                                        <div className="flex items-center gap-2">
                                            <Badge variant={eventVariant[e.event] ?? 'outline'}>{e.event}</Badge>
                                            <span className="text-xs text-muted-foreground">{formatDateTime(e.at)}</span>
                                        </div>
                                        {e.note && <p className="mt-0.5 text-xs text-muted-foreground">{e.note}</p>}
                                        <p className="text-xs text-muted-foreground">by {e.by ?? 'system'}</p>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </Section>
                </div>
            </div>

            {/* query / answer / cancel dialog */}
            <Dialog open={!!dialog} onOpenChange={() => setDialog(null)}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {dialog === 'query' && 'Insurer query'}
                            {dialog === 'answer' && 'Answer & resubmit'}
                            {dialog === 'cancel' && 'Withdraw claim'}
                            {dialog === 'reject' && 'Record insurer rejection'}
                            {dialog === 'resubmit' && `Resubmit ${claim.number}`}
                        </DialogTitle>
                        <DialogDescription>
                            {dialog === 'query' && 'Record what the insurer asked — the paper pauses until answered (F-4).'}
                            {dialog === 'answer' && 'The response goes back on the same paper — attempt count bumps, amount re-derives from live bills.'}
                            {dialog === 'cancel' && `Cancel ${claim.number}; its bills return to the unclaimed pool.${selfSent ? ' You sent this paper — a second user must cancel it (Z-4).' : ''}`}
                            {dialog === 'reject' && 'The insurer decided — you record the fact: their reason is mandatory, their letter/case ref captured when given.'}
                            {dialog === 'resubmit' && `Dead paper goes back out on the same claim number — attempt bumps to #${claim.attempt + 1}, amount re-derives from live bills, armed pre-auth re-gates.`}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label={dialog === 'cancel' || dialog === 'reject' ? 'Reason' : 'Note'}
                        required={dialog !== 'resubmit'}>
                        <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={3} maxLength={500}
                            className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    {dialog === 'reject' && (
                        <FormField label="Insurer reference">
                            <input value={insurerRef} onChange={(e) => setInsurerRef(e.target.value)} maxLength={80}
                                placeholder="Rejection letter / case no."
                                className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                        </FormField>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialog(null)}>Close</Button>
                        <Button disabled={note.trim().length < 3 && dialog !== 'resubmit'
                                || (dialog === 'cancel' && selfSent)}
                            variant={['cancel', 'reject'].includes(dialog) ? 'destructive' : 'default'}
                            onClick={submitDialog}>
                            {dialog === 'query' ? 'Mark queried'
                                : dialog === 'answer' ? 'Resubmit'
                                : dialog === 'reject' ? 'Record rejection'
                                : dialog === 'resubmit' ? 'Resubmit claim'
                                : 'Withdraw claim'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B11.4 — post remittance */}
            <Dialog open={remitOpen} onOpenChange={() => setRemitOpen(false)}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Post remittance — {claim.number}</DialogTitle>
                        <DialogDescription>
                            Sponsor settlement against this paper (finance desk — no cashier shift).
                            Legs fill oldest-first; edit them to match the insurer's own split.
                            The legs must sum to the amount.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Amount" required>
                            <input type="number" min="0" step="0.01" value={remit.amount}
                                onChange={(e) => setRemitAmount(e.target.value)}
                                className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                        </FormField>
                        <FormField label="Method" required>
                            <select value={remit.method}
                                onChange={(e) => setRemit((r) => ({ ...r, method: e.target.value }))}
                                className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm">
                                {['bank', 'cheque', 'mobile', 'cash'].map((m) => (
                                    <option key={m} value={m}>{m}</option>
                                ))}
                            </select>
                        </FormField>
                    </div>
                    <FormField label={`Reference${needsRef ? ' (required)' : ''}`} required={needsRef}>
                        <input value={remit.reference}
                            onChange={(e) => setRemit((r) => ({ ...r, reference: e.target.value }))}
                            placeholder="TT / cheque / mobile ref"
                            className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <div className="rounded-md border">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/40 text-left">
                                    <th className="px-3 py-1.5 font-medium">Invoice</th>
                                    <th className="px-3 py-1.5 font-medium text-right">Due</th>
                                    <th className="px-3 py-1.5 font-medium text-right w-32">Leg</th>
                                </tr>
                            </thead>
                            <tbody>
                                {openBills.map((inv) => (
                                    <tr key={inv.id} className="border-b last:border-0">
                                        <td className="px-3 py-1.5 font-mono text-xs">{inv.number}</td>
                                        <td className="px-3 py-1.5 text-right"><MoneyDisplay amount={inv.due} /></td>
                                        <td className="px-3 py-1.5">
                                            <input type="number" min="0" step="0.01"
                                                value={remit.legs[inv.id] ?? ''}
                                                onChange={(e) => setRemit((r) => ({
                                                    ...r, legs: { ...r.legs, [inv.id]: e.target.value },
                                                }))}
                                                className="w-full rounded-md border border-input bg-white px-2 py-1 text-right text-xs shadow-sm" />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className={cn('text-xs', Math.abs(legSum - remitAmount) < 0.01 && remitAmount > 0
                        ? 'text-emerald-700' : 'text-amber-700')}>
                        Legs <MoneyDisplay amount={legSum} /> of <MoneyDisplay amount={remitAmount} /> remitted
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRemitOpen(false)}>Close</Button>
                        <Button disabled={!remitReady} onClick={postRemit}>Post remittance</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* B11.4 — reverse remittance */}
            <Dialog open={!!reverseTarget} onOpenChange={() => setReverseTarget(null)}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Reverse {reverseTarget?.number}</DialogTitle>
                        <DialogDescription>
                            Unwinds every leg: bill paid_totals decrement, statuses re-roll, and the
                            claim re-opens. A second user must do this (Z-4) — reason mandatory (F-4).
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={3} maxLength={500}
                            className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReverseTarget(null)}>Close</Button>
                        <Button variant="destructive" disabled={note.trim().length < 3} onClick={postReverse}>
                            Reverse remittance
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
