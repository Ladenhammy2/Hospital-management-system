import { useState } from 'react';
import { router } from '@inertiajs/react';
import { BadgeCheck, Eye, Send, ShieldCheck, ShieldPlus } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { DateRangePicker } from '@/src/components/ui/inputs';
import {
    Dialog, DialogContent, DialogDescription,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_TONE = {
    draft: 'secondary', submitted: 'info', approved: 'success',
    rejected: 'destructive', expired: 'warning', exhausted: 'warning',
};

const EMPTY = {
    patient_sponsor_id: '', amount: '', valid_from: '', valid_to: '', note: '',
};

const VERDICT_EMPTY = {
    verdict: 'approved', amount_approved: '', insurer_ref: '',
    valid_from: '', valid_to: '', reason: '',
};

/** B11.1 — pre-authorization register. Requests ride coverage links;
 *  the insurer's verdict is recorded by an approve-cap holder. Armed
 *  sponsors gate claim submission on a covering approved pre-auth. */
export default function PreAuths({ rows, filters, coverages, stats }) {
    const { can } = usePermissions();

    const [createOpen, setCreateOpen] = useState(false);
    const [form, setForm] = useState(EMPTY);
    const [verdictTarget, setVerdictTarget] = useState(null);
    const [verdictForm, setVerdictForm] = useState(VERDICT_EMPTY);
    const [detail, setDetail] = useState(null); // {preauth, coverage, claims} | 'loading'

    const apply = (over = {}) => router.get(url('billing/preauths'), {
        status: over.status ?? filters?.status ?? 'all',
        q: over.q ?? filters?.q ?? undefined,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target?.value ?? e }));
    const setV = (k) => (e) => setVerdictForm((f) => ({ ...f, [k]: e.target?.value ?? e }));

    const createValid = form.patient_sponsor_id && parseFloat(form.amount) > 0;
    const verdictValid = verdictForm.verdict === 'approved'
        ? parseFloat(verdictForm.amount_approved) > 0
        : verdictForm.reason.trim().length > 0;

    const submitCreate = () => router.post(url('billing/preauths'), {
        patient_sponsor_id: form.patient_sponsor_id,
        amount: parseFloat(form.amount),
        valid_from: form.valid_from || null,
        valid_to: form.valid_to || null,
        note: form.note.trim() || null,
    }, {
        preserveScroll: true,
        onSuccess: () => { setCreateOpen(false); setForm(EMPTY); },
    });

    const post = (path, data, onDone) => router.post(url(path), data, {
        preserveScroll: true, onSuccess: onDone,
    });

    const openVerdict = (row) => {
        setVerdictForm({
            ...VERDICT_EMPTY,
            amount_approved: row.approved ?? row.requested,
            valid_from: row.valid_from ?? '', valid_to: row.valid_to ?? '',
        });
        setVerdictTarget(row);
    };

    const submitVerdict = () => post(`billing/preauths/${verdictTarget.id}/verdict`, {
        verdict: verdictForm.verdict,
        amount_approved: verdictForm.verdict === 'approved'
            ? parseFloat(verdictForm.amount_approved) : null,
        insurer_ref: verdictForm.insurer_ref.trim() || null,
        valid_from: verdictForm.valid_from || null,
        valid_to: verdictForm.valid_to || null,
        reason: verdictForm.reason.trim() || null,
    }, () => setVerdictTarget(null));

    const openDetail = async (row) => {
        setDetail('loading');
        const res = await fetch(url(`billing/preauths/${row.id}`),
            { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        setDetail(await res.json());
    };

    const columns = [
        {
            accessorKey: 'number',
            header: 'Pre-auth',
            cell: ({ row }) => (
                <button type="button" onClick={() => openDetail(row.original)}
                    className="font-medium text-primary hover:underline">
                    {row.original.number}
                </button>
            ),
        },
        {
            accessorKey: 'patient', header: 'Patient',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.patient}</div>
                    <div className="text-xs text-muted-foreground">{row.original.mrn}</div>
                </div>
            ),
        },
        { accessorKey: 'sponsor', header: 'Sponsor' },
        {
            accessorKey: 'requested', header: 'Requested',
            cell: ({ row }) => <MoneyDisplay amount={row.original.requested} />,
        },
        {
            accessorKey: 'approved', header: 'Approved / left',
            cell: ({ row }) => row.original.approved === null ? '—' : (
                <div>
                    <MoneyDisplay amount={row.original.approved} />
                    <div className="text-xs text-muted-foreground">
                        <MoneyDisplay amount={row.original.remaining} /> left
                    </div>
                </div>
            ),
        },
        {
            accessorKey: 'valid_to', header: 'Valid until',
            cell: ({ row }) => row.original.valid_to
                ? formatDate(row.original.valid_to) : '—',
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => (
                <Badge variant={STATUS_TONE[row.original.status] ?? 'secondary'}>
                    {row.original.status.replace('_', ' ')}
                </Badge>
            ),
        },
        {
            accessorKey: 'requested_by', header: 'Requested by',
            cell: ({ row }) => (
                <div className="text-xs">
                    <div>{row.original.requested_by}</div>
                    <div className="text-muted-foreground">{formatDateTime(row.original.created_at)}</div>
                </div>
            ),
        },
        {
            id: 'actions', header: '', enableSorting: false,
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    {row.original.status === 'draft' && can('B11.1.create') && (
                        <Button size="sm" variant="outline"
                            onClick={() => post(`billing/preauths/${row.original.id}/submit`, {}, () => {})}>
                            <Send className="h-3.5 w-3.5" /> Submit
                        </Button>
                    )}
                    {row.original.status === 'submitted' && can('B11.1.approve') && (
                        <Button size="sm" variant="outline" onClick={() => openVerdict(row.original)}>
                            <BadgeCheck className="h-3.5 w-3.5" /> Verdict
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout title="Pre-authorizations"
            breadcrumbs={[
                { label: 'Billing' },
                { label: 'Pre-authorizations' },
            ]}>
            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <StatCard label="Open requests" value={stats.open} icon={ShieldPlus} />
                <StatCard label="Approved" value={stats.approved} icon={ShieldCheck} />
                <StatCard label="Approved value" value={<MoneyDisplay amount={stats.approved_value} />} icon={BadgeCheck} />
                <StatCard label="Rejected" value={stats.rejected} icon={ShieldCheck} />
            </div>

            <Section title="Pre-authorizations"
                description="Insurer pre-approvals anchored to patient coverage — armed sponsors won't let a claim submit without a covering one.">
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    {['all', 'draft', 'submitted', 'approved', 'rejected', 'expired', 'exhausted'].map((s) => (
                        <Button key={s} size="sm"
                            variant={filters.status === s ? 'default' : 'outline'}
                            onClick={() => apply({ status: s })}>
                            {s.replace('_', ' ')}
                        </Button>
                    ))}
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                    {can('B11.1.create') && (
                        <div className="ml-auto">
                            <Button size="sm" onClick={() => { setForm(EMPTY); setCreateOpen(true); }}>
                                <ShieldPlus className="h-4 w-4" /> New request
                            </Button>
                        </div>
                    )}
                </div>

                {rows.length === 0 ? (
                    <EmptyState icon={ShieldPlus} title="No pre-authorizations"
                        description="Requests land here when a covered patient needs insurer sign-off before the claim goes out." />
                ) : (
                    <DataTable columns={columns} data={rows} pageSize={15}
                        searchPlaceholder="Search number, patient, sponsor…" />
                )}
            </Section>

            {/* New request */}
            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Request pre-authorization</DialogTitle>
                        <DialogDescription>
                            Anchored to a live coverage link — the insurer's granted
                            window and amount are recorded at verdict.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Coverage" required>
                            <SearchableSelect value={form.patient_sponsor_id}
                                onChange={(v) => setForm((f) => ({ ...f, patient_sponsor_id: v }))}
                                placeholder="Pick patient coverage…"
                                options={coverages.map((c) => [
                                    c.id,
                                    `${c.patient} (${c.mrn}) — ${c.sponsor}${c.armed ? ' · pre-auth required' : ''} · ${c.membership ?? '—'}`,
                                ])} />
                        </FormField>
                        <FormField label="Amount requested" required>
                            <input type="number" step="any" min="0" value={form.amount}
                                onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
                                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                        </FormField>
                        <div className="grid grid-cols-2 gap-3">
                            <FormField label="Requested from">
                                <input type="date" value={form.valid_from}
                                    onChange={(e) => setForm((f) => ({ ...f, valid_from: e.target.value }))}
                                    className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                            </FormField>
                            <FormField label="Requested until">
                                <input type="date" value={form.valid_to}
                                    onChange={(e) => setForm((f) => ({ ...f, valid_to: e.target.value }))}
                                    className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                            </FormField>
                        </div>
                        <FormField label="Note">
                            <input value={form.note} onChange={set('note')} maxLength={500}
                                placeholder="What the insurer is being asked to cover"
                                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                        </FormField>
                        <div className="flex justify-end gap-2 pt-1">
                            <Button variant="outline" onClick={() => setCreateOpen(false)}>Cancel</Button>
                            <Button disabled={!createValid} onClick={submitCreate}>Draft request</Button>
                        </div>
                    </div>
                </DialogContent>
            </Dialog>

            {/* Insurer verdict */}
            <Dialog open={!!verdictTarget} onOpenChange={() => setVerdictTarget(null)}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Record insurer verdict — {verdictTarget?.number}</DialogTitle>
                        <DialogDescription>
                            The insurer's answer as it came back. An approval becomes
                            claim headroom immediately.
                        </DialogDescription>
                    </DialogHeader>
                    {verdictTarget && (
                        <div className="space-y-3">
                            <div className="flex gap-2">
                                {['approved', 'rejected'].map((v) => (
                                    <Button key={v} size="sm"
                                        variant={verdictForm.verdict === v ? 'default' : 'outline'}
                                        onClick={() => setVerdictForm((f) => ({ ...f, verdict: v }))}>
                                        {v}
                                    </Button>
                                ))}
                            </div>
                            {verdictForm.verdict === 'approved' ? (
                                <>
                                    <FormField label="Amount approved" required>
                                        <input type="number" step="any" min="0"
                                            value={verdictForm.amount_approved} onChange={setV('amount_approved')}
                                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                    </FormField>
                                    <div className="grid grid-cols-2 gap-3">
                                        <FormField label="Valid from">
                                            <input type="date" value={verdictForm.valid_from} onChange={setV('valid_from')}
                                                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                        </FormField>
                                        <FormField label="Valid to">
                                            <input type="date" value={verdictForm.valid_to} onChange={setV('valid_to')}
                                                className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                        </FormField>
                                    </div>
                                </>
                            ) : (
                                <FormField label="Insurer's reason" required>
                                    <input value={verdictForm.reason} onChange={setV('reason')} maxLength={500}
                                        className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                                </FormField>
                            )}
                            <FormField label="Insurer reference">
                                <input value={verdictForm.insurer_ref} onChange={setV('insurer_ref')} maxLength={60}
                                    placeholder="e.g. AUTH-7782"
                                    className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm" />
                            </FormField>
                            <div className="flex justify-end gap-2 pt-1">
                                <Button variant="outline" onClick={() => setVerdictTarget(null)}>Cancel</Button>
                                <Button disabled={!verdictValid} onClick={submitVerdict}>Record verdict</Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Detail — covered claims */}
            <Dialog open={!!detail} onOpenChange={() => setDetail(null)}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{detail && detail !== 'loading' ? detail.preauth.number : 'Loading…'}</DialogTitle>
                        <DialogDescription>Claims this pre-authorization covers.</DialogDescription>
                    </DialogHeader>
                    {detail && detail !== 'loading' && (
                        <div className="space-y-3 text-sm">
                            <div className="grid grid-cols-2 gap-2 rounded-md border bg-muted/30 p-3">
                                <div><span className="text-muted-foreground">Requested</span>
                                    <div className="font-medium"><MoneyDisplay amount={detail.preauth.requested} /></div></div>
                                <div><span className="text-muted-foreground">Approved</span>
                                    <div className="font-medium">
                                        {detail.preauth.approved !== null ? <MoneyDisplay amount={detail.preauth.approved} /> : '—'}</div></div>
                                <div><span className="text-muted-foreground">Remaining</span>
                                    <div className="font-medium">
                                        {detail.preauth.remaining !== null ? <MoneyDisplay amount={detail.preauth.remaining} /> : '—'}</div></div>
                                <div><span className="text-muted-foreground">Insurer ref</span>
                                    <div className="font-medium">{detail.preauth.insurer_ref ?? '—'}</div></div>
                                {detail.coverage?.limit !== null && detail.coverage?.limit !== undefined && (
                                    <div><span className="text-muted-foreground">Coverage limit</span>
                                        <div className="font-medium"><MoneyDisplay amount={detail.coverage.limit} /></div></div>
                                )}
                            </div>
                            {detail.claims.length === 0 ? (
                                <p className="text-muted-foreground">No claims ride this pre-auth yet.</p>
                            ) : (
                                <ul className="divide-y rounded-md border">
                                    {detail.claims.map((c) => (
                                        <li key={c.id} className="flex items-center justify-between px-3 py-2">
                                            <span className="font-medium">{c.number}</span>
                                            <span className="flex items-center gap-2">
                                                <Badge variant={STATUS_TONE[c.status] ?? 'secondary'}>{c.status.replace('_', ' ')}</Badge>
                                                <MoneyDisplay amount={c.amount} />
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
