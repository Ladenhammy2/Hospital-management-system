import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CalendarOff, Download, Filter, Paperclip, Plus, RotateCcw } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/src/components/ui/tabs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const STATUS_VARIANT = { pending: 'warning', approved: 'success', rejected: 'destructive', cancelled: 'secondary' };

/** B13.2 — leave management: requests with two-person approval (Z-4)
 *  and derived yearly balances (F-10). */
export default function LeavesIndex({
    requests, filters, staff, leaveTypes, balanceStaffId, balanceYear, balances, myStaffId, stats,
}) {
    const { can } = usePermissions();
    const [filter, setFilter] = useState({
        status: filters.status ?? '', staff_id: filters.staff_id ?? '',
        leave_type_id: filters.leave_type_id ?? '', from: filters.from ?? '', to: filters.to ?? '',
    });
    const [requesting, setRequesting] = useState(false);
    const [form, setForm] = useState({
        staff_id: myStaffId ?? '', leave_type_id: '', starts_at: '', ends_at: '', reason: '', document: null,
    });
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const [action, setAction] = useState(null); // {kind:'reject'|'cancel', row}
    const [reason, setReason] = useState('');
    const [balanceStaff, setBalanceStaff] = useState(balanceStaffId ?? '');
    const [year, setYear] = useState(balanceYear);
    const [adjusting, setAdjusting] = useState(false);
    const [adjForm, setAdjForm] = useState({
        leave_type_id: '', entitled_days: '', carried_forward_days: '', manual_adjustment_days: 0, notes: '',
    });

    const applyFilter = (e) => {
        e.preventDefault();
        router.get(url('hr/leaves'), filter, { preserveState: true });
    };

    const submit = () => {
        setSaving(true);
        const data = new FormData();
        Object.entries(form).forEach(([k, v]) => v !== null && v !== '' && data.append(k, v));
        router.post(url('hr/leaves'), data, {
            forceFormData: true,
            onError: (e) => setErrors(e),
            onSuccess: () => setRequesting(false),
            onFinish: () => setSaving(false),
        });
    };

    const confirmAction = () => {
        router.post(url(`hr/leaves/${action.row.id}/${action.kind}`), {
            [action.kind === 'reject' ? 'rejection_reason' : 'cancel_reason']: reason,
        }, { preserveScroll: true, onSuccess: () => setAction(null) });
    };

    const loadBalances = () => {
        router.get(url('hr/leaves'), { balance_staff_id: balanceStaff, year }, { preserveState: true });
    };

    const submitAdjustment = () => {
        router.post(url('hr/leaves/balances/adjust'), { ...adjForm, staff_id: balanceStaff, year }, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: () => setAdjusting(false),
        });
    };

    const selectedType = leaveTypes.find((t) => String(t.id) === String(form.leave_type_id));

    const columns = [
        {
            accessorKey: 'staff', header: 'Staff',
            cell: ({ row }) => (
                <div><div className="font-medium">{row.original.staff}</div>
                    <div className="text-xs text-muted-foreground">{row.original.staff_code}</div></div>
            ),
        },
        {
            accessorKey: 'type', header: 'Type',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    {row.original.type}
                    {!row.original.is_paid && <Badge variant="secondary">unpaid</Badge>}
                </div>
            ),
        },
        {
            accessorKey: 'starts_at', header: 'Window',
            cell: ({ row }) => (
                <span className="font-mono text-xs">
                    {formatDate(row.original.starts_at)} → {formatDate(row.original.ends_at)}
                </span>
            ),
        },
        { accessorKey: 'days_count', header: 'Days' },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    <Badge variant={STATUS_VARIANT[row.original.status] ?? 'secondary'}>{row.original.status}</Badge>
                    {row.original.has_attachment && (
                        <a href={url(`hr/leaves/${row.original.id}/document`)} target="_blank" rel="noreferrer"
                            title={row.original.attachment_name ?? 'Attachment'}>
                            <Paperclip className="h-3.5 w-3.5 text-muted-foreground hover:text-primary" />
                        </a>
                    )}
                </div>
            ),
        },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="line-clamp-1 max-w-[220px]">{getValue()}</span> },
        {
            accessorKey: 'approved_by', header: 'Decision',
            cell: ({ row }) => row.original.approved_by
                ? <span className="text-xs text-muted-foreground">by {row.original.approved_by}</span>
                : (row.original.rejection_reason ?? row.original.cancel_reason
                    ? <span className="text-xs text-muted-foreground line-clamp-1" title={row.original.rejection_reason ?? row.original.cancel_reason}>
                        {row.original.rejection_reason ?? row.original.cancel_reason}
                    </span> : '—'),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                return (
                    <div className="flex items-center gap-1">
                        {r.status === 'pending' && !r.own && can('B13.2.approve') && (
                            <Button size="sm" variant="ghost" className="text-emerald-700"
                                onClick={() => router.post(url(`hr/leaves/${r.id}/approve`), {}, { preserveScroll: true })}>
                                Approve
                            </Button>
                        )}
                        {r.status === 'pending' && !r.own && can('B13.2.edit') && (
                            <Button size="sm" variant="ghost" className="text-red-700" onClick={() => { setAction({ kind: 'reject', row: r }); setReason(''); }}>
                                Reject
                            </Button>
                        )}
                        {r.own && r.status === 'pending' && (
                            <span className="px-2 text-[10px] text-muted-foreground" title="A second authorised user must decide (Z-4)">own request</span>
                        )}
                        {(r.status === 'pending' || r.status === 'approved') && can('B13.2.void') && (
                            <Button size="sm" variant="ghost" onClick={() => { setAction({ kind: 'cancel', row: r }); setReason(''); }}>
                                Cancel
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Leave Management"
            description="B13.2 — Staff leave requests, balances and approvals. Approved leave frees roster cells and feeds attendance."
            breadcrumbs={[{ label: 'HR' }, { label: 'Leave Management' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B13.2.export') && (
                        <Button variant="outline" size="sm" onClick={() => { window.location.href = url('hr/leaves-export'); }}>
                            <Download className="mr-1 h-4 w-4" /> Export
                        </Button>
                    )}
                    {can('B13.2.create') && (
                        <Button size="sm" onClick={() => { setRequesting(true); setErrors({}); }}>
                            <Plus className="mr-1 h-4 w-4" /> New Request
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard title="Pending approval" value={stats.pending} />
                <StatCard title="Approved" value={stats.approved} />
                <StatCard title="Rejected" value={stats.rejected} />
            </div>

            <Tabs defaultValue="requests">
                <TabsList className="mb-4">
                    <TabsTrigger value="requests">Requests</TabsTrigger>
                    <TabsTrigger value="balances">Balances</TabsTrigger>
                </TabsList>

                <TabsContent value="requests">
                    <Section title="Filter" className="mb-4">
                        <form onSubmit={applyFilter} className="flex flex-wrap items-center gap-3">
                            <select className={`${inputClass} w-40`} value={filter.status}
                                onChange={(e) => setFilter((f) => ({ ...f, status: e.target.value }))}>
                                <option value="">All statuses</option>
                                {['pending', 'approved', 'rejected', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}
                            </select>
                            <select className={`${inputClass} w-52`} value={filter.staff_id}
                                onChange={(e) => setFilter((f) => ({ ...f, staff_id: e.target.value }))}>
                                <option value="">All staff</option>
                                {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                            </select>
                            <select className={`${inputClass} w-44`} value={filter.leave_type_id}
                                onChange={(e) => setFilter((f) => ({ ...f, leave_type_id: e.target.value }))}>
                                <option value="">All types</option>
                                {leaveTypes.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                            </select>
                            <input type="date" className={`${inputClass} w-40`} value={filter.from}
                                onChange={(e) => setFilter((f) => ({ ...f, from: e.target.value }))} />
                            <input type="date" className={`${inputClass} w-40`} value={filter.to}
                                onChange={(e) => setFilter((f) => ({ ...f, to: e.target.value }))} />
                            <Button type="submit" size="sm" variant="outline"><Filter className="mr-1 h-3.5 w-3.5" /> Filter</Button>
                        </form>
                    </Section>

                    <Section title="Leave Requests">
                        {requests.length === 0 ? (
                            <EmptyState icon={CalendarOff} title="No requests" description="Submit a leave request for a staff member." />
                        ) : (
                            <DataTable columns={columns} data={requests} globalFilterPlaceholder="Search requests…" />
                        )}
                    </Section>
                </TabsContent>

                <TabsContent value="balances">
                    <Section title="Leave Balances" description="Entitlement, carry-forward and adjustments minus derived taken/pending days (F-10)." className="mb-4">
                        <div className="mb-4 flex flex-wrap items-center gap-3">
                            <select className={`${inputClass} w-64`} value={balanceStaff}
                                onChange={(e) => setBalanceStaff(e.target.value)}>
                                <option value="">Select staff member…</option>
                                {staff.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.code})</option>)}
                            </select>
                            <input type="number" min="2000" max="2100" className={`${inputClass} w-28`} value={year}
                                onChange={(e) => setYear(e.target.value)} />
                            <Button size="sm" variant="outline" onClick={loadBalances} disabled={!balanceStaff}>
                                <RotateCcw className="mr-1 h-3.5 w-3.5" /> Load
                            </Button>
                            {balanceStaffId && can('B13.2.edit') && (
                                <Button size="sm" variant="outline" onClick={() => { setAdjusting(true); setErrors({}); }}>
                                    <Plus className="mr-1 h-3.5 w-3.5" /> Adjust balance
                                </Button>
                            )}
                        </div>
                        {balanceStaffId && (
                            <DataTable
                                data={balances}
                                columns={[
                                    { accessorKey: 'type', header: 'Leave type', cell: ({ row }) => (
                                        <div className="flex items-center gap-1.5">
                                            {row.original.type}
                                            {!row.original.is_paid && <Badge variant="secondary">unpaid</Badge>}
                                            {!row.original.capped && <Badge variant="outline">uncapped</Badge>}
                                        </div>
                                    ) },
                                    { accessorKey: 'entitled', header: 'Entitled' },
                                    { accessorKey: 'carried', header: 'Carried fwd' },
                                    { accessorKey: 'adjustment', header: 'Adjust', cell: ({ getValue }) => (
                                        <span className={getValue() < 0 ? 'text-red-700' : 'text-emerald-700'}>{getValue()}</span>
                                    ) },
                                    { accessorKey: 'taken', header: 'Approved' },
                                    { accessorKey: 'pending', header: 'Pending' },
                                    { accessorKey: 'remaining', header: 'Remaining', cell: ({ getValue }) => (
                                        <span className="font-semibold">{getValue()}</span>
                                    ) },
                                ]}
                            />
                        )}
                    </Section>
                </TabsContent>
            </Tabs>

            {/* New request */}
            <Dialog open={requesting} onOpenChange={setRequesting}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New leave request</DialogTitle>
                        <DialogDescription>Days are counted inclusively on the server. Overlapping requests are refused.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Staff member" required error={errors.staff_id}>
                            <select className={inputClass} value={form.staff_id}
                                onChange={(e) => setForm((f) => ({ ...f, staff_id: e.target.value }))}>
                                <option value="">Select staff…</option>
                                {staff.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.code})</option>)}
                            </select>
                        </FormField>
                        <FormField label="Leave type" required error={errors.leave_type_id}
                            description={selectedType
                                ? `${selectedType.is_paid ? 'Paid' : 'Unpaid'}${selectedType.annual_entitlement_days !== null ? ` · ${selectedType.annual_entitlement_days}d/year` : ' · uncapped'}${selectedType.max_consecutive_days ? ` · max ${selectedType.max_consecutive_days} consecutive` : ''}${selectedType.requires_document ? ' · document required' : ''}${selectedType.requires_approval ? '' : ' · auto-approved'}`
                                : undefined}>
                            <select className={inputClass} value={form.leave_type_id}
                                onChange={(e) => setForm((f) => ({ ...f, leave_type_id: e.target.value }))}>
                                <option value="">Select type…</option>
                                {leaveTypes.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                            </select>
                        </FormField>
                        <div className="grid grid-cols-2 gap-3">
                            <FormField label="From" required error={errors.starts_at}>
                                <input type="date" className={inputClass} value={form.starts_at}
                                    onChange={(e) => setForm((f) => ({ ...f, starts_at: e.target.value }))} />
                            </FormField>
                            <FormField label="To" required error={errors.ends_at}>
                                <input type="date" className={inputClass} value={form.ends_at}
                                    onChange={(e) => setForm((f) => ({ ...f, ends_at: e.target.value }))} />
                            </FormField>
                        </div>
                        <FormField label="Reason" required error={errors.reason}>
                            <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                value={form.reason} onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
                        </FormField>
                        <FormField label={selectedType?.requires_document ? 'Supporting document (required)' : 'Supporting document'} error={errors.document}>
                            <input type="file" className="text-sm" accept=".pdf,.jpg,.jpeg,.png"
                                onChange={(e) => setForm((f) => ({ ...f, document: e.target.files?.[0] ?? null }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRequesting(false)}>Cancel</Button>
                        <Button onClick={submit} disabled={saving || !form.staff_id || !form.leave_type_id || !form.starts_at || !form.ends_at || !form.reason}>
                            Submit request
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Reject / cancel */}
            <Dialog open={Boolean(action)} onOpenChange={(o) => !o && setAction(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{action?.kind === 'reject' ? 'Reject leave' : 'Cancel leave'}</DialogTitle>
                        <DialogDescription>
                            {action?.kind === 'reject'
                                ? `Reject ${action?.row.staff}'s ${action?.row.type} request (${action?.row.days_count}d).`
                                : `Cancelling releases the days back to the balance.`}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            value={reason} onChange={(e) => setReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAction(null)}>Back</Button>
                        <Button variant={action?.kind === 'reject' ? 'destructive' : 'default'} disabled={!reason.trim()} onClick={confirmAction}>
                            {action?.kind === 'reject' ? 'Reject' : 'Cancel leave'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Balance adjustment */}
            <Dialog open={adjusting} onOpenChange={setAdjusting}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Adjust leave balance</DialogTitle>
                        <DialogDescription>
                            {staff.find((s) => String(s.id) === String(balanceStaff))?.name} · {year}. A reason is recorded in the audit trail.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Leave type" required error={errors.leave_type_id}>
                            <select className={inputClass} value={adjForm.leave_type_id}
                                onChange={(e) => setAdjForm((f) => ({ ...f, leave_type_id: e.target.value }))}>
                                <option value="">Select type…</option>
                                {leaveTypes.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                            </select>
                        </FormField>
                        <div className="grid grid-cols-3 gap-3">
                            <FormField label="Entitled" error={errors.entitled_days}>
                                <input type="number" step="0.5" min="0" className={inputClass} value={adjForm.entitled_days}
                                    onChange={(e) => setAdjForm((f) => ({ ...f, entitled_days: e.target.value }))} />
                            </FormField>
                            <FormField label="Carried fwd" error={errors.carried_forward_days}>
                                <input type="number" step="0.5" min="0" className={inputClass} value={adjForm.carried_forward_days}
                                    onChange={(e) => setAdjForm((f) => ({ ...f, carried_forward_days: e.target.value }))} />
                            </FormField>
                            <FormField label="Adjustment (+/−)" required error={errors.manual_adjustment_days}>
                                <input type="number" step="0.5" className={inputClass} value={adjForm.manual_adjustment_days}
                                    onChange={(e) => setAdjForm((f) => ({ ...f, manual_adjustment_days: e.target.value }))} />
                            </FormField>
                        </div>
                        <FormField label="Reason" required error={errors.notes}>
                            <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                value={adjForm.notes} onChange={(e) => setAdjForm((f) => ({ ...f, notes: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAdjusting(false)}>Cancel</Button>
                        <Button onClick={submitAdjustment} disabled={!adjForm.leave_type_id || !adjForm.notes}>Save adjustment</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
