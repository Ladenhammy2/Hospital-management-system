import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { CheckCircle2, PackageCheck, Send, TriangleAlert, XCircle } from 'lucide-react';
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
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const statusVariant = {
    draft: 'outline', dispatched: 'info', received: 'success',
    part_received: 'warning', cancelled: 'destructive',
};

/** B10.7 — one transfer's custody story: who drafted, who dispatched
 *  (source side), who receives (destination side — Z-4: not the
 *  dispatcher unless B10.7S). Shortages post as reasoned write-offs. */
export default function Show({ transfer, items, shortageReasons, approverOptions }) {
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const selfOverride = can('B10.7S.approve');
    const blockedBySod = transfer.own_dispatch && !selfOverride;

    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [legQtys, setLegQtys] = useState({});
    const [shortageReason, setShortageReason] = useState('');
    const [approverId, setApproverId] = useState('');
    const [errors, setErrors] = useState({});

    const dispatch = () => router.post(url(`transfers/${transfer.id}/dispatch`), {}, {
        onError: (e) => setErrors(e),
    });
    const cancel = () => router.post(url(`transfers/${transfer.id}/cancel`), { reason: cancelReason }, {
        preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); },
        onError: (e) => setErrors(e),
    });

    const legs = items.flatMap((i) => i.legs);
    const qtyFor = (leg) => (legQtys[leg.id] !== undefined ? legQtys[leg.id] : leg.qty_dispatched);
    const anyShort = legs.some((l) => parseFloat(qtyFor(l) || 0) < l.qty_dispatched - 0.0005);
    const chosenReason = shortageReasons.find((r) => r.id === Number(shortageReason));
    const needsApprover = anyShort && chosenReason?.requires_approval;

    const receive = () => router.post(url(`transfers/${transfer.id}/receive`), {
        legs: Object.fromEntries(legs.map((l) => [l.id, parseFloat(qtyFor(l) || 0)])),
        shortage_reason_id: anyShort ? shortageReason : null,
        approver_id: needsApprover ? approverId : null,
    }, { onError: (e) => setErrors(e) });

    const receiveValid = !anyShort || (shortageReason && (!needsApprover || approverId));

    return (
        <AppLayout
            title={transfer.number}
            description={`${transfer.source} → ${transfer.destination}`}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Transfers', href: url('transfers') }, { label: transfer.number }]}
        >
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Badge variant={statusVariant[transfer.status] ?? 'outline'} className="text-sm">
                    {transfer.status.replace('_', ' ')}
                </Badge>
                <span className="text-sm text-muted-foreground">
                    raised by {transfer.created_by} · {formatDateTime(transfer.created_at)}
                </span>
                {transfer.dispatched_by && (
                    <span className="text-sm text-muted-foreground">
                        · dispatched by {transfer.dispatched_by} {formatDateTime(transfer.dispatched_at)}
                    </span>
                )}
                {transfer.received_by && (
                    <span className="text-sm text-muted-foreground">
                        · received by {transfer.received_by} {formatDateTime(transfer.received_at)}
                    </span>
                )}
            </div>
            {transfer.note && <p className="mb-4 text-sm text-muted-foreground">{transfer.note}</p>}
            {transfer.cancel_reason && (
                <Alert variant="destructive" className="mb-4" title="Cancelled"
                    description={transfer.cancel_reason} />
            )}
            {errors.transfer && <Alert variant="destructive" className="mb-4" title={errors.transfer} />}
            {errors.store && <Alert variant="destructive" className="mb-4" title={errors.store} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Lines & legs" description="Each leg is one source-batch pick — the destination receives the same batch identity (I-2).">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Drug / batch leg</th>
                                    <th className="pb-2">Expiry</th>
                                    <th className="pb-2 text-right">Requested</th>
                                    <th className="pb-2 text-right">Dispatched</th>
                                    <th className="pb-2 text-right">Received</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <>
                                        <tr key={i.id} className="border-b bg-muted/40">
                                            <td className="py-2 font-medium">
                                                {i.drug}
                                                {i.controlled && <Badge variant="destructive" className="ml-2 text-[10px]">C-8</Badge>}
                                            </td>
                                            <td />
                                            <td className="py-2 text-right font-mono">{formatNumber(i.requested)}</td>
                                            <td className="py-2 text-right font-mono">{formatNumber(i.dispatched)}</td>
                                            <td className="py-2 text-right font-mono">{formatNumber(i.received)}</td>
                                        </tr>
                                        {i.legs.map((l) => {
                                            const short = l.qty_received < l.qty_dispatched - 0.0005;
                                            return (
                                                <tr key={l.id} className="border-b last:border-0">
                                                    <td className="py-1.5 pl-4 font-mono text-xs text-muted-foreground">
                                                        batch {l.batch_no}
                                                        {short && l.shortage_reason && (
                                                            <span className="ml-2 text-amber-700">short → {l.shortage_reason}</span>
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-xs">{l.expires_at ? formatDate(l.expires_at) : '—'}</td>
                                                    <td />
                                                    <td className="py-1.5 text-right font-mono text-xs">{formatNumber(l.qty_dispatched)}</td>
                                                    <td className={`py-1.5 text-right font-mono text-xs ${short ? 'text-amber-700' : ''}`}>
                                                        {formatNumber(l.qty_received)}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </>
                                ))}
                            </tbody>
                        </table>
                        {items.every((i) => i.legs.length === 0) && transfer.status === 'draft' && (
                            <p className="mt-2 text-xs text-muted-foreground">Legs appear at dispatch — FEFO picks the source batches.</p>
                        )}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Actions">
                        <div className="space-y-2">
                            {transfer.status === 'draft' && can('B10.7.create') && transfer.can_dispatch && (
                                <Button className="w-full" onClick={dispatch}>
                                    <Send className="h-4 w-4" /> Dispatch (FEFO)
                                </Button>
                            )}
                            {transfer.status === 'draft' && can('B10.7.void') && transfer.can_cancel && (
                                <Button className="w-full" variant="destructive" onClick={() => setCancelOpen(true)}>
                                    <XCircle className="h-4 w-4" /> Cancel transfer
                                </Button>
                            )}
                            {transfer.status === 'draft' && !transfer.can_dispatch && (
                                <Alert variant="warning" title="Not your store"
                                    description="You aren't assigned to the source store (I-9) — a source-side user dispatches." />
                            )}
                        </div>
                    </Section>

                    {transfer.status === 'dispatched' && (
                        <Section title="Confirm receipt" description="Count what physically arrived per batch leg — shortages post a reasoned write-off (I-5).">
                            {!transfer.can_receive ? (
                                <Alert variant="warning" title="Not your store"
                                    description="You aren't assigned to the destination store (I-9) — a destination-side user receives." />
                            ) : blockedBySod ? (
                                <Alert variant="warning" title="Custody SoD (Z-4)"
                                    description="You dispatched this transfer — a different user must confirm receipt." />
                            ) : (
                                <div className="space-y-3">
                                    {items.flatMap((i) => i.legs.map((l) => (
                                        <FormField key={l.id} label={`${i.drug} — batch ${l.batch_no}`}>
                                            <input type="number" min="0" max={l.qty_dispatched} step="any"
                                                value={qtyFor(l)}
                                                onChange={(e) => setLegQtys((s) => ({ ...s, [l.id]: e.target.value }))}
                                                className={`${inputClass} text-right`} />
                                        </FormField>
                                    )))}
                                    {anyShort && (
                                        <>
                                            <Alert variant="warning" title="Shortage detected"
                                                description="The missing units write off at the destination with a reason (I-5) — nothing stays 'in transit'." />
                                            <FormField label="Shortage reason" required error={errors.shortage_reason_id}>
                                                <SearchableSelect value={shortageReason} onChange={setShortageReason}
                                                    options={shortageReasons.map((r) => ({ value: r.id, label: r.name }))} />
                                            </FormField>
                                            {needsApprover && (
                                                <FormField label="Approving user" required error={errors.approver_id}
                                                    description="This reason requires a second approval (Z-4).">
                                                    <SearchableSelect value={approverId} onChange={setApproverId}
                                                        options={approverOptions.filter((u) => u.id !== auth.user.id)
                                                            .map((u) => ({ value: u.id, label: u.name }))} />
                                                </FormField>
                                            )}
                                        </>
                                    )}
                                    {errors.legs && <p className="text-sm text-red-600">{errors.legs}</p>}
                                    {errors.receipt && <p className="text-sm text-red-600">{errors.receipt}</p>}
                                    {transfer.own_dispatch && selfOverride && (
                                        <p className="text-xs text-muted-foreground">
                                            Receiving your own dispatch — B10.7S override, still audited.
                                        </p>
                                    )}
                                    <Button className="w-full" disabled={!receiveValid}
                                        onClick={receive}>
                                        <PackageCheck className="h-4 w-4" /> Confirm receipt
                                    </Button>
                                </div>
                            )}
                        </Section>
                    )}

                    {(transfer.status === 'received' || transfer.status === 'part_received') && (
                        <Section title="Settled">
                            <div className="flex items-center gap-2 text-sm text-emerald-700">
                                <CheckCircle2 className="h-4 w-4" />
                                {transfer.status === 'received'
                                    ? 'Everything dispatched was received.'
                                    : 'Received short — shortages were written off with reasons.'}
                            </div>
                            {transfer.status === 'part_received' && (
                                <div className="mt-2 flex items-start gap-2 text-xs text-amber-700">
                                    <TriangleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    Check the legs grid for which batches arrived short.
                                </div>
                            )}
                        </Section>
                    )}
                </div>
            </div>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {transfer.number}</DialogTitle>
                        <DialogDescription>Draft only — no stock has moved. The reason is audited (U-2).</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel transfer
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
