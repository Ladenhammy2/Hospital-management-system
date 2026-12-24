import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Banknote, Download, Eye, Pencil, Plus, Trash2, Wallet } from 'lucide-react';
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
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const STATUS_VARIANT = { draft: 'secondary', calculated: 'warning', approved: 'success', paid: 'success', cancelled: 'destructive' };
const EMPTY_ITEM = { name: '', amount: '' };

/** B13.4 — payroll register + salary profile directory (P-5: sensitive
 *  identifiers arrive masked and write-only). */
export default function PayrollIndex({ runs, profiles, unprofiled, filters }) {
    const { can } = usePermissions();
    const [newRun, setNewRun] = useState(false);
    const [runForm, setRunForm] = useState({ period_month: '', notes: '' });
    const [runErrors, setRunErrors] = useState({});
    const [editing, setEditing] = useState(null); // profile row or {staff_id} for new
    const [form, setForm] = useState({});
    const [errors, setErrors] = useState({});

    const reload = (params = {}) => router.get(url('hr/payroll'), { ...filters, ...params }, { preserveState: true });

    const openNewRun = () => { setRunForm({ period_month: '', notes: '' }); setRunErrors({}); setNewRun(true); };
    const submitRun = () => router.post(url('hr/payroll'), runForm, {
        onError: setRunErrors,
        onSuccess: () => setNewRun(false),
    });

    const openProfile = (staffId, existing = null) => {
        setEditing(existing ?? { staff_id: staffId });
        setForm({
            salary_type: existing?.salary_type ?? 'monthly',
            base_salary: existing ? String(existing.base_salary) : '',
            hourly_rate: existing?.hourly_rate ? String(existing.hourly_rate) : '',
            bank_name: existing?.bank_name ?? '',
            bank_account_no: '', tax_pin: '', nssf_no: '', nhif_no: '', // write-only (P-5)
            fixed_allowances: (existing?.allowances ?? []).length ? existing.allowances : [],
            fixed_deductions: (existing?.deductions ?? []).length ? existing.deductions : [],
            effective_from: existing?.effective_from ?? '',
            active: existing ? existing.active : true,
        });
        setErrors({});
    };

    const setItem = (key, i, field, value) => setForm((f) => {
        const rows = [...f[key]];
        rows[i] = { ...rows[i], [field]: value };
        return { ...f, [key]: rows };
    });

    const submitProfile = () => {
        const payload = {
            ...form,
            base_salary: form.base_salary === '' ? null : Number(form.base_salary),
            hourly_rate: form.hourly_rate === '' ? null : Number(form.hourly_rate),
            fixed_allowances: form.fixed_allowances.filter((a) => a.name && a.amount !== '').map((a) => ({ name: a.name, amount: Number(a.amount) })),
            fixed_deductions: form.fixed_deductions.filter((d) => d.name && d.amount !== '').map((d) => ({ name: d.name, amount: Number(d.amount) })),
            active: form.active ? 1 : 0,
        };
        router.put(url(`hr/payroll/profiles/${editing.staff_id}`), payload, {
            preserveScroll: true,
            onError: setErrors,
            onSuccess: () => setEditing(null),
        });
    };

    const itemRows = (key, label) => (
        <FormField label={label}>
            <div className="space-y-2">
                {form[key].map((it, i) => (
                    <div key={i} className="flex items-center gap-2">
                        <input className={`${inputClass} flex-1`} placeholder="Name" value={it.name}
                            onChange={(e) => setItem(key, i, 'name', e.target.value)} />
                        <input className={`${inputClass} w-32`} type="number" min="0" step="0.01" placeholder="Amount"
                            value={it.amount} onChange={(e) => setItem(key, i, 'amount', e.target.value)} />
                        <Button type="button" size="sm" variant="ghost"
                            onClick={() => setForm((f) => ({ ...f, [key]: f[key].filter((_, j) => j !== i) }))}>
                            <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                    </div>
                ))}
                <Button type="button" size="sm" variant="outline"
                    onClick={() => setForm((f) => ({ ...f, [key]: [...f[key], { ...EMPTY_ITEM }] }))}>
                    <Plus className="mr-1 h-3.5 w-3.5" /> Add {label.toLowerCase()}
                </Button>
            </div>
        </FormField>
    );

    const runColumns = [
        { accessorKey: 'run_number', header: 'Run', cell: ({ row }) => <span className="font-mono font-medium">{row.original.run_number}</span> },
        { accessorKey: 'period_month', header: 'Month' },
        { accessorKey: 'staff_count', header: 'Staff', cell: ({ row }) => row.original.staff_count },
        { accessorKey: 'total_gross', header: 'Gross', cell: ({ row }) => formatCurrency(row.original.total_gross) },
        { accessorKey: 'total_deductions', header: 'Deductions', cell: ({ row }) => formatCurrency(row.original.total_deductions) },
        { accessorKey: 'total_net', header: 'Net pay', cell: ({ row }) => <span className="font-medium">{formatCurrency(row.original.total_net)}</span> },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ row }) => <Badge variant={STATUS_VARIANT[row.original.status] ?? 'secondary'}>{row.original.status}</Badge>,
        },
        {
            id: 'by', header: 'Prepared / Approved',
            cell: ({ row }) => (
                <div className="text-xs text-muted-foreground">
                    <div>{row.original.prepared_by?.name ?? '—'}</div>
                    <div>{row.original.approved_by?.name ?? '—'}</div>
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <Button size="sm" variant="ghost" onClick={() => router.get(url(`hr/payroll/${row.original.id}`))}>
                    <Eye className="h-3.5 w-3.5" />
                </Button>
            ),
        },
    ];

    const profileColumns = [
        {
            accessorKey: 'staff.name', header: 'Staff',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.staff?.name}</div>
                    <div className="text-xs text-muted-foreground">{row.original.staff?.code}{row.original.staff?.department ? ` · ${row.original.staff.department.name}` : ''}</div>
                </div>
            ),
        },
        { accessorKey: 'salary_type', header: 'Type', cell: ({ row }) => <Badge variant="secondary">{row.original.salary_type}</Badge> },
        {
            accessorKey: 'base_salary', header: 'Base',
            cell: ({ row }) => row.original.salary_type === 'hourly'
                ? `${formatCurrency(row.original.hourly_rate)}/h`
                : formatCurrency(row.original.base_salary),
        },
        {
            id: 'bank', header: 'Bank / PIN',
            cell: ({ row }) => (
                <div className="text-xs">
                    <div>{row.original.bank_name ?? '—'} {row.original.bank_account ?? ''}</div>
                    <div className="text-muted-foreground">{row.original.tax_pin ?? '—'}</div>
                </div>
            ),
        },
        { accessorKey: 'active', header: 'Status', cell: ({ row }) => <Badge variant={row.original.active ? 'success' : 'secondary'}>{row.original.active ? 'Active' : 'Inactive'}</Badge> },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B13.4.edit') && (
                <Button size="sm" variant="ghost" onClick={() => openProfile(row.original.staff_id, row.original)}>
                    <Pencil className="h-3.5 w-3.5" />
                </Button>
            ),
        },
    ];

    return (
        <AppLayout
            title="Payroll"
            description="B13.4 — Monthly runs: profiles → verified attendance → statutory → GL voucher."
            breadcrumbs={[{ label: 'HR' }, { label: 'Payroll' }]}
            actions={can('B13.4.create') && (
                <Button size="sm" onClick={openNewRun}><Plus className="mr-1 h-4 w-4" /> New run</Button>
            )}
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-4">
                <StatCard title="Runs" value={runs.total ?? runs.data?.length ?? 0} />
                <StatCard title="Profiles" value={profiles.length} />
                <StatCard title="Unprofiled staff" value={unprofiled.length} />
                <StatCard title="Latest net" value={runs.data?.[0] ? formatCurrency(runs.data[0].total_net) : '—'} />
            </div>

            <Tabs defaultValue="runs">
                <TabsList className="mb-4">
                    <TabsTrigger value="runs">Payroll Runs</TabsTrigger>
                    <TabsTrigger value="profiles">Salary Profiles ({profiles.length})</TabsTrigger>
                </TabsList>

                <TabsContent value="runs">
                    <Section title="Runs" description="draft → calculated → approved → paid. Approval posts the GL accrual voucher.">
                        <div className="mb-4 flex flex-wrap gap-3">
                            <input type="month" className={`${inputClass} w-44`} value={filters.month ?? ''}
                                onChange={(e) => reload({ month: e.target.value })} />
                            <select className={`${inputClass} w-40`} value={filters.status ?? ''}
                                onChange={(e) => reload({ status: e.target.value })}>
                                <option value="">All statuses</option>
                                {['draft', 'calculated', 'approved', 'paid', 'cancelled'].map((s) => <option key={s} value={s}>{s}</option>)}
                            </select>
                        </div>
                        {runs.data?.length === 0 ? (
                            <EmptyState icon={Wallet} title="No payroll runs" description="Open a month to calculate staff pay from verified attendance." />
                        ) : (
                            <DataTable columns={runColumns} data={runs.data} globalFilterPlaceholder="Search runs…" />
                        )}
                    </Section>
                </TabsContent>

                <TabsContent value="profiles">
                    <Section title="Salary Profiles" description="Bank and statutory identifiers stay masked — saving a blank keeps the stored value.">
                        {unprofiled.length > 0 && can('B13.4.edit') && (
                            <div className="mb-4 flex flex-wrap items-center gap-2">
                                <span className="text-xs text-muted-foreground">Unprofiled:</span>
                                {unprofiled.map((s) => (
                                    <Button key={s.id} size="sm" variant="outline" onClick={() => openProfile(s.id)}>
                                        <Plus className="mr-1 h-3 w-3" />{s.name}
                                    </Button>
                                ))}
                            </div>
                        )}
                        {profiles.length === 0 ? (
                            <EmptyState icon={Banknote} title="No salary profiles" description="Profiles supply base pay, statutory numbers and allowances." />
                        ) : (
                            <DataTable columns={profileColumns} data={profiles} globalFilterPlaceholder="Search profiles…" />
                        )}
                    </Section>
                </TabsContent>
            </Tabs>

            {/* New run */}
            <Dialog open={newRun} onOpenChange={setNewRun}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New payroll run</DialogTitle>
                        <DialogDescription>All facility staff with an active salary profile are included; verified attendance feeds overtime and absences.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Period month" required error={runErrors.period_month}>
                            <input type="month" className={inputClass} value={runForm.period_month}
                                onChange={(e) => setRunForm((f) => ({ ...f, period_month: e.target.value }))} />
                        </FormField>
                        <FormField label="Notes" error={runErrors.notes}>
                            <input className={inputClass} value={runForm.notes}
                                onChange={(e) => setRunForm((f) => ({ ...f, notes: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setNewRun(false)}>Cancel</Button>
                        <Button onClick={submitRun} disabled={!runForm.period_month}>Calculate</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Salary profile editor */}
            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Salary profile{editing?.staff ? ` — ${editing.staff.name}` : ''}</DialogTitle>
                        <DialogDescription>Sensitive identifiers are write-only; leave blank to keep the stored value.</DialogDescription>
                    </DialogHeader>
                    {editing && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField label="Salary type" required error={errors.salary_type}>
                                <select className={inputClass} value={form.salary_type}
                                    onChange={(e) => setForm((f) => ({ ...f, salary_type: e.target.value }))}>
                                    {['monthly', 'hourly', 'contract'].map((t) => <option key={t} value={t}>{t}</option>)}
                                </select>
                            </FormField>
                            <FormField label="Active">
                                <select className={inputClass} value={form.active ? '1' : '0'}
                                    onChange={(e) => setForm((f) => ({ ...f, active: e.target.value === '1' }))}>
                                    <option value="1">Active</option><option value="0">Inactive</option>
                                </select>
                            </FormField>
                            {form.salary_type === 'hourly' ? (
                                <FormField label="Hourly rate" required error={errors.hourly_rate}>
                                    <input type="number" min="0" step="0.01" className={inputClass} value={form.hourly_rate}
                                        onChange={(e) => setForm((f) => ({ ...f, hourly_rate: e.target.value }))} />
                                </FormField>
                            ) : (
                                <FormField label="Base salary" required error={errors.base_salary}>
                                    <input type="number" min="0" step="0.01" className={inputClass} value={form.base_salary}
                                        onChange={(e) => setForm((f) => ({ ...f, base_salary: e.target.value }))} />
                                </FormField>
                            )}
                            <FormField label="Effective from" error={errors.effective_from}>
                                <input type="date" className={inputClass} value={form.effective_from}
                                    onChange={(e) => setForm((f) => ({ ...f, effective_from: e.target.value }))} />
                            </FormField>
                            <FormField label="Bank name" error={errors.bank_name}>
                                <input className={inputClass} value={form.bank_name}
                                    onChange={(e) => setForm((f) => ({ ...f, bank_name: e.target.value }))} />
                            </FormField>
                            <FormField label={`Account number ${editing.bank_account ? `(${editing.bank_account})` : ''}`} error={errors.bank_account_no}>
                                <input className={inputClass} autoComplete="off" value={form.bank_account_no}
                                    onChange={(e) => setForm((f) => ({ ...f, bank_account_no: e.target.value }))} placeholder="Leave blank to keep" />
                            </FormField>
                            <FormField label={`Tax PIN ${editing.tax_pin ? `(${editing.tax_pin})` : ''}`} error={errors.tax_pin}>
                                <input className={inputClass} autoComplete="off" value={form.tax_pin}
                                    onChange={(e) => setForm((f) => ({ ...f, tax_pin: e.target.value }))} placeholder="Leave blank to keep" />
                            </FormField>
                            <FormField label={`NSSF no ${editing.nssf_no ? `(${editing.nssf_no})` : ''}`} error={errors.nssf_no}>
                                <input className={inputClass} autoComplete="off" value={form.nssf_no}
                                    onChange={(e) => setForm((f) => ({ ...f, nssf_no: e.target.value }))} placeholder="Leave blank to keep" />
                            </FormField>
                            <FormField label={`SHIF/NHIF no ${editing.nhif_no ? `(${editing.nhif_no})` : ''}`} error={errors.nhif_no}>
                                <input className={inputClass} autoComplete="off" value={form.nhif_no}
                                    onChange={(e) => setForm((f) => ({ ...f, nhif_no: e.target.value }))} placeholder="Leave blank to keep" />
                            </FormField>
                            <div className="sm:col-span-2">{itemRows('fixed_allowances', 'Fixed allowances')}</div>
                            <div className="sm:col-span-2">{itemRows('fixed_deductions', 'Fixed deductions')}</div>
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button onClick={submitProfile}>Save profile</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
