import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeft, CheckCircle2, ClipboardCheck, Plus, Send, ShieldAlert, XCircle,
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
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Alert } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-8 w-24 rounded-md border border-input bg-white px-2 text-sm text-right shadow-sm';
const statusVariant = { open: 'info', submitted: 'warning', approved: 'success', cancelled: 'secondary' };

/** B10.10 — the count sheet. While `open` the counter fills counted
 *  quantities (plus found-stock lines); submit freezes the sheet with a
 *  variance reason; the supervisor's approve posts adjustment
 *  movements per non-zero variance (Z-4 — counter ≠ approver). */
export default function StockTakeShow({ take, lines, reasons, drugs }) {
    const { can } = usePermissions();
    const open = take.status === 'open';
    const [counts, setCounts] = useState(() => Object.fromEntries(
        lines.map((l) => [l.id, l.counted !== null ? String(l.counted) : ''])
    ));
    const [found, setFound] = useState([]);
    const [newFound, setNewFound] = useState({ drug_id: '', batch_no: '', counted: '' });
    const [submitOpen, setSubmitOpen] = useState(false);
    const [reasonId, setReasonId] = useState('');
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');

    const drugOptions = drugs.map((d) => ({ value: String(d.id), label: d.label }));

    const allCounted = lines.every((l) => counts[l.id] !== '' && counts[l.id] !== undefined)
        && found.every((f) => f.counted !== '' && f.drug_id && f.batch_no.trim());

    const saveCounts = () => router.post(url(`stock-takes/${take.id}/count`), {
        counts: Object.fromEntries(
            Object.entries(counts).filter(([, v]) => v !== '')
                .map(([k, v]) => [k, parseFloat(v)])
        ),
        found: found.map((f) => ({
            drug_id: parseInt(f.drug_id, 10), batch_no: f.batch_no,
            expires_at: f.expires_at || null, counted: parseFloat(f.counted),
        })),
    }, { preserveScroll: true, onSuccess: () => setFound([]) });

    const submit = () => router.post(url(`stock-takes/${take.id}/submit`), {
        adjustment_reason_id: parseInt(reasonId, 10),
    }, { preserveScroll: true, onSuccess: () => setSubmitOpen(false) });

    const approve = () => router.post(url(`stock-takes/${take.id}/approve`), {}, { preserveScroll: true });

    const cancel = () => router.post(url(`stock-takes/${take.id}/cancel`), {
        reason: cancelReason.trim(),
    }, { preserveScroll: true, onSuccess: () => { setCancelOpen(false); setCancelReason(''); } });

    const liveVariance = (l) => counts[l.id] === '' ? null
        : +(parseFloat(counts[l.id]) - l.system).toFixed(2);

    return (
        <AppLayout
            title={`Stock take ${take.number}`}
            description="Count sheet — system snapshot vs physical count; approval posts variance adjustments."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock takes', href: url('stock-takes') }, { label: take.number }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('stock-takes')}><ArrowLeft className="h-4 w-4" /> Back to takes</Link>
                </Button>
            </div>

            <div className="mb-4 rounded-lg border bg-muted/30 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="text-lg font-semibold">{take.store}</div>
                        <div className="text-sm text-muted-foreground">
                            Opened by {take.created_by} · {formatDateTime(take.created_at)}
                        </div>
                        {take.note && <div className="mt-1 text-xs text-muted-foreground">{take.note}</div>}
                    </div>
                    <div className="text-right text-sm">
                        <div>Take <span className="font-mono font-semibold">{take.number}</span></div>
                        <Badge variant={statusVariant[take.status] ?? 'outline'} className="mt-1">{take.status}</Badge>
                    </div>
                </div>
                {take.status !== 'open' && (
                    <div className="mt-2 text-xs text-muted-foreground">
                        {take.submitted_by && <>Counted by {take.submitted_by} · {formatDateTime(take.submitted_at)} · reason “{take.reason}”</>}
                        {take.approved_by && <span className="ml-2">· approved by {take.approved_by} · {formatDateTime(take.approved_at)}</span>}
                        {take.cancelled_by && <span className="ml-2">· cancelled by {take.cancelled_by} — {take.cancel_reason}</span>}
                    </div>
                )}
                {take.status === 'submitted' && take.own_submission && !can('B10.10S.approve') && (
                    <Alert variant="warning" className="mt-3" title="Awaiting supervisor approval"
                        description="You counted this take — a different user must approve the variance postings (Z-4)." />
                )}
            </div>

            <Section title="Count sheet"
                description={open
                    ? 'Enter the physical count per batch. Variance previews live — nothing posts until approval.'
                    : 'Frozen at submit; the variance column is what approval posted.'}
                actions={open && can('B10.10.edit') && (
                    <div className="flex gap-2">
                        <Button variant="ghost" size="sm" onClick={saveCounts}>Save counts</Button>
                        <Button size="sm" disabled={!allCounted} onClick={() => setSubmitOpen(true)}>
                            <Send className="h-4 w-4" /> Submit count
                        </Button>
                    </div>
                )}>
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b text-left text-xs text-muted-foreground">
                            <th className="py-2 pr-2">Drug</th>
                            <th className="py-2 pr-2">Batch</th>
                            <th className="py-2 pr-2">Expiry</th>
                            <th className="py-2 pr-2 text-right">System</th>
                            <th className="py-2 pr-2 text-right">Counted</th>
                            <th className="py-2 pr-2 text-right">Variance</th>
                            <th className="py-2">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {lines.map((l) => {
                            const v = open ? liveVariance(l) : l.variance;
                            return (
                                <tr key={l.id} className="border-b last:border-0">
                                    <td className="py-2 pr-2">
                                        {l.drug}
                                        {l.controlled && <Badge variant="destructive" className="ml-2">C-8</Badge>}
                                        {l.found && <Badge variant="info" className="ml-2">found</Badge>}
                                    </td>
                                    <td className="py-2 pr-2 font-mono text-xs">{l.batch}</td>
                                    <td className="py-2 pr-2 text-xs">{l.expires_at ? formatDate(l.expires_at) : '—'}</td>
                                    <td className="py-2 pr-2 text-right">{l.system}</td>
                                    <td className="py-2 pr-2 text-right">
                                        {open ? (
                                            <input type="number" step="any" min="0" value={counts[l.id]}
                                                className={inputClass}
                                                onChange={(e) => setCounts((c) => ({ ...c, [l.id]: e.target.value }))} />
                                        ) : (l.counted ?? '—')}
                                    </td>
                                    <td className={cn('py-2 pr-2 text-right font-medium',
                                        v !== null && v !== 0 && (v < 0 ? 'text-red-700' : 'text-amber-700'))}>
                                        {v === null ? '—' : (v > 0 ? `+${v}` : v)}
                                    </td>
                                    <td className="py-2">
                                        {l.posted && v !== 0 && v !== null
                                            ? <Badge variant="success">posted</Badge>
                                            : v === 0 ? <Badge variant="secondary">balanced</Badge> : null}
                                    </td>
                                </tr>
                            );
                        })}
                        {found.map((f, i) => (
                            <tr key={`found-${i}`} className="border-b bg-blue-50/40">
                                <td className="py-2 pr-2">{f.drug_label} <Badge variant="info" className="ml-2">found</Badge></td>
                                <td className="py-2 pr-2 font-mono text-xs">{f.batch_no}</td>
                                <td className="py-2 pr-2 text-xs">{f.expires_at ? formatDate(f.expires_at) : '—'}</td>
                                <td className="py-2 pr-2 text-right">0</td>
                                <td className="py-2 pr-2 text-right">{f.counted}</td>
                                <td className="py-2 pr-2 text-right font-medium text-amber-700">+{f.counted}</td>
                                <td className="py-2 text-xs text-muted-foreground">unsaved</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            {open && can('B10.10.edit') && (
                <Section title="Found stock"
                    description="Physically present but not in the ledger snapshot — added as system 0 lines.">
                    <div className="flex flex-wrap items-end gap-3">
                        <FormField label="Drug" className="min-w-64">
                            <SearchableSelect
                                value={newFound.drug_id}
                                onChange={(v) => {
                                    const opt = drugOptions.find((o) => o.value === String(v));
                                    setNewFound((f) => ({ ...f, drug_id: v, drug_label: opt?.label ?? '' }));
                                }}
                                options={drugOptions}
                                placeholder="Search drug…" />
                        </FormField>
                        <FormField label="Batch no">
                            <input value={newFound.batch_no} className={cn(inputClass, 'w-32 text-left')}
                                onChange={(e) => setNewFound((f) => ({ ...f, batch_no: e.target.value }))} />
                        </FormField>
                        <FormField label="Counted">
                            <input type="number" step="any" min="0" value={newFound.counted} className={inputClass}
                                onChange={(e) => setNewFound((f) => ({ ...f, counted: e.target.value }))} />
                        </FormField>
                        <Button variant="ghost" size="sm"
                            disabled={!newFound.drug_id || !newFound.batch_no.trim() || newFound.counted === ''}
                            onClick={() => {
                                setFound((f) => [...f, newFound]);
                                setNewFound({ drug_id: '', batch_no: '', counted: '' });
                            }}>
                            <Plus className="h-4 w-4" /> Add line
                        </Button>
                    </div>
                    {found.length > 0 && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            {found.length} found line(s) — they join the sheet on “Save counts”.
                        </p>
                    )}
                </Section>
            )}

            <div className="mt-4 flex gap-2">
                {take.status === 'submitted' && can('B10.10.approve')
                    && (!take.own_submission || can('B10.10S.approve')) && (
                    <Button onClick={approve}><CheckCircle2 className="h-4 w-4" /> Approve & post variances</Button>
                )}
                {take.own_submission && take.status === 'submitted' && !can('B10.10S.approve') && can('B10.10.approve') && (
                    <Alert variant="warning" icon={ShieldAlert}
                        title="You counted this take — a different approver is required (Z-4)." />
                )}
                {(open || take.status === 'submitted') && can('B10.10.void') && (
                    <Button variant="destructive" onClick={() => setCancelOpen(true)}>
                        <XCircle className="h-4 w-4" /> Cancel take
                    </Button>
                )}
            </div>

            {/* Submit dialog — the counter picks the I-5 variance reason */}
            <Dialog open={submitOpen} onOpenChange={setSubmitOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Submit count</DialogTitle>
                        <DialogDescription>
                            Freezes the sheet and stamps the variance per line.
                            Pick the reason the count explains.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Variance reason" required>
                        <SearchableSelect
                            value={reasonId}
                            onChange={setReasonId}
                            options={reasons.map((r) => ({
                                value: String(r.id),
                                label: r.name + (r.requires_approval ? ' (2-person)' : ''),
                            }))}
                            placeholder="Choose a reason…" />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setSubmitOpen(false)}>Back</Button>
                        <Button disabled={!reasonId} onClick={submit}>
                            <ClipboardCheck className="h-4 w-4" /> Submit for approval
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Cancel dialog — mandatory reason */}
            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel {take.number}</DialogTitle>
                        <DialogDescription>
                            Abandons the count — no adjustments post. A reason is mandatory.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <input value={cancelReason} className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                            placeholder="e.g. Count paused — rescheduled"
                            onChange={(e) => setCancelReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setCancelOpen(false)}>Back</Button>
                        <Button variant="destructive" disabled={cancelReason.trim().length < 3} onClick={cancel}>
                            Cancel take
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
