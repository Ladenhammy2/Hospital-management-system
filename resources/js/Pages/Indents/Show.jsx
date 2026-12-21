import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CheckCircle2, PackageCheck, Send, XCircle } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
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
    draft: 'outline', submitted: 'info', approved: 'success', rejected: 'destructive',
    issued: 'success', part_issued: 'warning', closed: 'secondary', cancelled: 'destructive',
};

/** B10.8 — one indent, two sides. Dept members submit/cancel/close;
 *  store members approve/reject/issue. Z-4 keeps the requester from
 *  approving their own (B10.8S holders excepted — audited). */
export default function Show({ indent, items }) {
    const { can } = usePermissions();
    const selfOverride = can('B10.8S.approve');
    const blockedBySod = indent.own_doc && !selfOverride;

    const [reasonOpen, setReasonOpen] = useState(null); // 'reject' | 'cancel' | 'close'
    const [reason, setReason] = useState('');
    const [qtys, setQtys] = useState({});
    const [errors, setErrors] = useState({});

    const post = (verb, data = {}) => router.post(url(`indents/${indent.id}/${verb}`), data, {
        preserveScroll: true,
        onSuccess: () => { setReasonOpen(null); setReason(''); },
        onError: (e) => setErrors(e),
    });

    const issueQtys = Object.fromEntries(items.map((i) => [i.id, parseFloat(qtys[i.id] ?? i.open)]));
    const anyIssue = Object.values(issueQtys).some((q) => q > 0);
    const overIssue = items.some((i) => (issueQtys[i.id] || 0) > i.open + 0.0005);
    const issuable = ['approved', 'part_issued'].includes(indent.status);

    return (
        <AppLayout
            title={indent.number}
            description={`${indent.department} ← ${indent.store}`}
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Indents', href: url('indents') }, { label: indent.number }]}
        >
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Badge variant={statusVariant[indent.status] ?? 'outline'} className="text-sm">
                    {indent.status.replace('_', ' ')}
                </Badge>
                <span className="text-sm text-muted-foreground">
                    raised by {indent.created_by} · {formatDateTime(indent.created_at)}
                </span>
                {indent.approved_by && (
                    <span className="text-sm text-muted-foreground">
                        · approved by {indent.approved_by} {formatDateTime(indent.approved_at)}
                    </span>
                )}
                {indent.needed_by && (
                    <span className="text-sm text-muted-foreground">· needed {formatDate(indent.needed_by)}</span>
                )}
            </div>
            {indent.note && <p className="mb-4 text-sm text-muted-foreground">{indent.note}</p>}
            {indent.reject_reason && (
                <Alert variant="destructive" className="mb-4" title="Rejected / closed note" description={indent.reject_reason} />
            )}
            {indent.cancel_reason && (
                <Alert variant="destructive" className="mb-4" title="Cancelled" description={indent.cancel_reason} />
            )}
            {errors.indent && <Alert variant="destructive" className="mb-4" title={errors.indent} />}
            {errors.store && <Alert variant="destructive" className="mb-4" title={errors.store} />}
            {errors.department && <Alert variant="destructive" className="mb-4" title={errors.department} />}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="Lines" description="Requested vs issued — issues decrement the store FEFO and post `issue` ledger legs.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="pb-2">Drug</th>
                                    <th className="pb-2">Note</th>
                                    <th className="pb-2 text-right">Requested</th>
                                    <th className="pb-2 text-right">Issued</th>
                                    <th className="pb-2 text-right">Open</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((i) => (
                                    <tr key={i.id} className="border-b last:border-0">
                                        <td className="py-2 font-medium">
                                            {i.drug}
                                            {i.controlled && <Badge variant="destructive" className="ml-2 text-[10px]">C-8</Badge>}
                                        </td>
                                        <td className="py-2 text-xs text-muted-foreground">{i.note ?? '—'}</td>
                                        <td className="py-2 text-right font-mono">{formatNumber(i.requested)}</td>
                                        <td className="py-2 text-right font-mono text-emerald-700">{formatNumber(i.issued)}</td>
                                        <td className={`py-2 text-right font-mono ${i.open > 0 ? 'text-amber-700' : 'text-muted-foreground'}`}>
                                            {formatNumber(i.open)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Actions">
                        <div className="space-y-2">
                            {indent.status === 'draft' && indent.is_dept_side && can('B10.8.create') && (
                                <Button className="w-full" onClick={() => post('submit')}>
                                    <Send className="h-4 w-4" /> Submit for approval
                                </Button>
                            )}
                            {indent.status === 'submitted' && indent.is_store_side && can('B10.8.approve') && (
                                blockedBySod ? (
                                    <Alert variant="warning" title="SoD (Z-4)"
                                        description="You raised this indent — a different store-side user must decide it." />
                                ) : (
                                    <>
                                        <Button className="w-full" onClick={() => post('approve')}>
                                            <CheckCircle2 className="h-4 w-4" /> Approve
                                        </Button>
                                        <Button className="w-full" variant="destructive" onClick={() => setReasonOpen('reject')}>
                                            <XCircle className="h-4 w-4" /> Reject
                                        </Button>
                                    </>
                                )
                            )}
                            {['draft', 'submitted'].includes(indent.status) && indent.is_dept_side && can('B10.8.void') && (
                                <Button className="w-full" variant="outline" onClick={() => setReasonOpen('cancel')}>
                                    <XCircle className="h-4 w-4" /> Cancel indent
                                </Button>
                            )}
                            {issuable && indent.is_dept_side && can('B10.8.edit') && (
                                <Button className="w-full" variant="outline" onClick={() => setReasonOpen('close')}>
                                    Close (accept shortfall)
                                </Button>
                            )}
                            {!indent.is_dept_side && !indent.is_store_side && (
                                <Alert variant="warning" title="Not your document"
                                    description="You belong to neither this department nor this store." />
                            )}
                        </div>
                    </Section>

                    {issuable && indent.is_store_side && can('B10.8.edit') && (
                        <Section title="Issue stock" description="Quantities default to what's open — issue some now, the rest later.">
                            <div className="space-y-3">
                                {items.filter((i) => i.open > 0).map((i) => (
                                    <FormField key={i.id} label={i.drug}>
                                        <input type="number" min="0" max={i.open} step="any"
                                            value={qtys[i.id] ?? i.open}
                                            onChange={(e) => setQtys((s) => ({ ...s, [i.id]: e.target.value }))}
                                            className={`${inputClass} text-right`} />
                                        <p className="mt-0.5 text-xs text-muted-foreground">open {formatNumber(i.open)}</p>
                                    </FormField>
                                ))}
                                {items.every((i) => i.open === 0) && (
                                    <p className="text-sm text-muted-foreground">Everything issued.</p>
                                )}
                                {errors.items && <p className="text-sm text-red-600">{errors.items}</p>}
                                <Button className="w-full" disabled={!anyIssue || overIssue}
                                    onClick={() => post('issue', { items: issueQtys })}>
                                    <PackageCheck className="h-4 w-4" /> Issue (FEFO)
                                </Button>
                            </div>
                        </Section>
                    )}
                </div>
            </div>

            <Dialog open={!!reasonOpen} onOpenChange={(o) => !o && setReasonOpen(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {reasonOpen === 'reject' ? `Reject ${indent.number}` : reasonOpen === 'close' ? `Close ${indent.number}` : `Cancel ${indent.number}`}
                        </DialogTitle>
                        <DialogDescription>
                            {reasonOpen === 'close'
                                ? 'The department accepts the shortfall — no further issues. Reason is audited (U-2).'
                                : 'A reason is mandatory — audited (U-2).'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea value={reason} onChange={(e) => setReason(e.target.value)}
                            rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setReasonOpen(null)}>Back</Button>
                        <Button variant={reasonOpen === 'reject' ? 'destructive' : 'default'}
                            disabled={reason.trim().length < 3}
                            onClick={() => post(reasonOpen, { reason })}>
                            {reasonOpen === 'reject' ? 'Reject' : reasonOpen === 'close' ? 'Close indent' : 'Cancel'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
