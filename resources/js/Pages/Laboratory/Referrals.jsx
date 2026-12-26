import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Ban,
    Building2,
    CheckCheck,
    Lock,
    Send,
    TriangleAlert,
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
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DatePicker, DateRangePicker, Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const PRIORITY_VARIANT = { stat: 'destructive', urgent: 'warning', routine: 'outline' };



/** B6.11 — send-out tracking. Three lanes: received samples that can
 *  ship, live send-outs (overdue flag on expected-back), and the
 *  returned/cancelled history. The item's own pipeline is untouched —
 *  returned values are keyed through Result Entry like any other. */
export default function Referrals({ sendable, live, history, stats, filters, externalLabOptions = [] }) {
        const { can } = usePermissions();

    // The range scopes History only (by send-out date) — the bench
    // and live lanes are current state, not dated lists.
    const apply = (over = {}) => router.get(url('laboratory/referrals'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;



    const [sendTarget, setSendTarget] = useState(null);
    const [sendForm, setSendForm] = useState({ external_lab_id: '', referred_to: '', reference: '', expected_back_on: '', notes: '' });
    const [receiveTarget, setReceiveTarget] = useState(null);
    const [summary, setSummary] = useState('');
    const [cancelTarget, setCancelTarget] = useState(null);
    const [reason, setReason] = useState('');

    const submitSend = () => router.post(url('laboratory/referrals'), {
        lab_order_item_id: sendTarget.id,
        ...sendForm,
        expected_back_on: sendForm.expected_back_on || null,
    }, { preserveScroll: true, onSuccess: () => setSendTarget(null) });

    const submitReceive = () => router.post(
        url(`laboratory/referrals/${receiveTarget.id}/receive`), { result_summary: summary }, {
            preserveScroll: true,
            onSuccess: () => { setReceiveTarget(null); setSummary(''); },
        });

    const submitCancel = () => router.post(
        url(`laboratory/referrals/${cancelTarget.id}/cancel`), { reason }, {
            preserveScroll: true,
            onSuccess: () => { setCancelTarget(null); setReason(''); },
        });

    const patientCell = (p) => p ? (
        <div className="flex flex-col">
            <span className="font-medium">{p.name}</span>
            <span className="text-xs text-muted-foreground">{p.mrn}</span>
        </div>
    ) : '—';

    const itemCell = (item) => item && (
        <div className="flex flex-col">
            <span className="flex items-center gap-1 font-medium">
                {item.test}
                {item.restricted && <Lock className="h-3 w-3 text-muted-foreground" />}
            </span>
            <span className="font-mono text-xs text-muted-foreground">
                {item.accession ?? '—'}{item.visit_number ? ` · ${item.visit_number}` : ''}
            </span>
        </div>
    );

    const sendableColumns = [
        { accessorKey: 'item', header: 'Test', cell: ({ row }) => itemCell(row.original) },
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => patientCell(row.original.patient) },
        {
            accessorKey: 'priority',
            header: 'Priority',
            cell: ({ getValue }) => getValue() ? (
                <Badge variant={PRIORITY_VARIANT[getValue()] ?? 'outline'}>{getValue().toUpperCase()}</Badge>
            ) : '—',
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => can('B6.11.create') && (
                <div className="flex justify-end">
                    <Button size="sm" onClick={() => {
                        setSendTarget(row.original);
                        setSendForm({ external_lab_id: '', referred_to: '', reference: '', expected_back_on: '', notes: '' });
                    }}>
                        <Send className="h-4 w-4" /> Send out
                    </Button>
                </div>
            ),
        },
    ];

    const liveColumns = [
        { accessorKey: 'item', header: 'Test', cell: ({ row }) => itemCell(row.original.item) },
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => patientCell(row.original.item?.patient) },
        {
            accessorKey: 'referred_to',
            header: 'To',
            cell: ({ getValue, row }) => (
                <div className="flex flex-col">
                    <span className="flex items-center gap-1 font-medium">
                        <Building2 className="h-3.5 w-3.5" />{getValue()}
                    </span>
                    {row.original.reference && (
                        <span className="font-mono text-xs text-muted-foreground">{row.original.reference}</span>
                    )}
                </div>
            ),
            accessorFn: (r) => r.referred_to,
        },
        {
            accessorKey: 'sent_at',
            header: 'Sent',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.sent_at} · {row.original.sent_by}
                </span>
            ),
        },
        {
            accessorKey: 'expected_back_on',
            header: 'Expected',
            cell: ({ row }) => (
                <span className={cn('text-xs', row.original.overdue && 'font-semibold text-red-700')}>
                    {row.original.expected_back_on ?? '—'}
                    {row.original.overdue && (
                        <Badge variant="destructive" className="ml-1 text-[10px]">
                            <TriangleAlert className="mr-0.5 h-3 w-3" />OVERDUE
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => (
                <div className="flex justify-end gap-1.5">
                    {can('B6.11.edit') && (
                        <Button size="sm" onClick={() => { setReceiveTarget(row.original); setSummary(''); }}>
                            <CheckCheck className="h-4 w-4" /> Result back
                        </Button>
                    )}
                    {can('B6.11.void') && (
                        <Button size="sm" variant="outline"
                            onClick={() => { setCancelTarget(row.original); setReason(''); }}>
                            <Ban className="h-4 w-4" /> Cancel
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    const historyColumns = [
        { accessorKey: 'item', header: 'Test', cell: ({ row }) => itemCell(row.original.item) },
        {
            accessorKey: 'referred_to',
            header: 'To',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'status',
            header: 'Outcome',
            cell: ({ row }) => row.original.status === 'received' ? (
                <Badge variant="success">RECEIVED</Badge>
            ) : (
                <Badge variant="outline" className="text-muted-foreground">CANCELLED</Badge>
            ),
        },
        {
            accessorKey: 'result_summary',
            header: 'Result / Reason',
            cell: ({ row }) => (
                <span className="block max-w-[320px] truncate text-xs text-muted-foreground">
                    {row.original.result_summary ?? row.original.cancelled_reason ?? '—'}
                </span>
            ),
        },
        {
            accessorKey: 'received_at',
            header: 'Closed',
            cell: ({ row }) => (
                <span className="text-xs text-muted-foreground">
                    {row.original.received_at ? `${row.original.received_at} · ${row.original.received_by}` : '—'}
                </span>
            ),
        },
    ];

    return (
        <AppLayout
            title="Referral lab tracking"
            description="Samples shipped to outside laboratories — out, expected back, returned."
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'Referrals' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Out now" value={stats.out} icon={Send} />
                <StatCard title="Overdue" value={stats.overdue} icon={TriangleAlert} />
                <StatCard title="Back today" value={stats.back_today} icon={CheckCheck} />
            </div>

            <Section title={`On the bench — sendable (${sendable.length})`}>
                {sendable.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nothing waiting — received samples not yet sent out land here.
                    </p>
                ) : (
                    <DataTable columns={sendableColumns} data={sendable} pageSize={10}
                        searchPlaceholder="Search patient or test…" />
                )}
            </Section>

            <Section title={`Out — awaiting results (${live.length})`} className="mt-6">
                {live.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No live send-outs.</p>
                ) : (
                    <DataTable columns={liveColumns} data={live} pageSize={10}
                        searchPlaceholder="Search lab or test…" />
                )}
            </Section>

            <Section title={ranged ? `History — ${rangeLabel}` : 'History'} className="mt-6"
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}>
                {history.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {ranged ? 'No closed referrals in this window.' : 'No closed referrals yet.'}
                    </p>
                ) : (
                    <DataTable columns={historyColumns} data={history} pageSize={10}
                        searchPlaceholder="Search…" />
                )}
            </Section>

            <Dialog open={!!sendTarget} onOpenChange={(v) => !v && setSendTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Send out — {sendTarget?.test}</DialogTitle>
                        <DialogDescription>
                            {sendTarget?.patient?.name} · {sendTarget?.accession ?? 'no accession'} —
                            the item stays live here; key the returned values in Result Entry.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <FormField label="Referral lab" hint="A6.18 — the registered outside laboratory; links the send-out">
                            <SearchableSelect value={sendForm.external_lab_id}
                                onChange={(v) => {
                                    const lab = externalLabOptions.find((l) => String(l.id) === String(v));
                                    setSendForm((f) => ({ ...f, external_lab_id: v, referred_to: lab?.name ?? f.referred_to }));
                                }}
                                options={externalLabOptions.map((l) => ({ value: l.id, label: l.phone ? `${l.name} · ${l.phone}` : l.name }))}
                                placeholder="— pick a registered lab —" />
                        </FormField>
                        <FormField label="Referred to" required={!sendForm.external_lab_id}
                            hint={sendForm.external_lab_id ? 'Snapshotted from the lab master' : 'One-off destination — type it when no lab is registered'}>
                            <Input value={sendForm.referred_to} maxLength={150} disabled={Boolean(sendForm.external_lab_id)}
                                onChange={(e) => setSendForm((f) => ({ ...f, referred_to: e.target.value }))} />
                        </FormField>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <FormField label="Their reference" hint="Optional — the referral's own ref">
                                <Input value={sendForm.reference} maxLength={80}
                                    onChange={(e) => setSendForm((f) => ({ ...f, reference: e.target.value }))} />
                            </FormField>
                            <FormField label="Expected back" hint="Overdue flags on this date">
                                <DatePicker clearable value={sendForm.expected_back_on}
                                    onChange={(d) => setSendForm((f) => ({ ...f, expected_back_on: d }))} />
                            </FormField>
                        </div>
                        <FormField label="Notes">
                            <Input value={sendForm.notes} maxLength={500}
                                onChange={(e) => setSendForm((f) => ({ ...f, notes: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setSendTarget(null)}>Cancel</Button>
                        <Button disabled={!sendForm.external_lab_id && !sendForm.referred_to.trim()} onClick={submitSend}>
                            <Send className="h-4 w-4" /> Send out
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!receiveTarget} onOpenChange={(v) => !v && setReceiveTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Result back — {receiveTarget?.referred_to}</DialogTitle>
                        <DialogDescription>
                            {receiveTarget?.item?.test} — record what came back; the note closes
                            the send-out and stays on the audit trail.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Result summary" required
                        hint="e.g. CD4 420 cells/µL — report scanned to chart">
                        <Textarea value={summary} onChange={(e) => setSummary(e.target.value)}
                            maxLength={1000} rows={4} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setReceiveTarget(null)}>Cancel</Button>
                        <Button disabled={!summary.trim()} onClick={submitReceive}>
                            <CheckCheck className="h-4 w-4" /> Log result
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!cancelTarget} onOpenChange={(v) => !v && setCancelTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel send-out — {cancelTarget?.referred_to}</DialogTitle>
                        <DialogDescription>
                            The referral is withdrawn; the reason is mandatory.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Cancel reason" required>
                        <Input value={reason} onChange={(e) => setReason(e.target.value)}
                            maxLength={300} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelTarget(null)}>Cancel</Button>
                        <Button variant="destructive" disabled={!reason.trim()} onClick={submitCancel}>
                            <Ban className="h-4 w-4" /> Cancel send-out
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
