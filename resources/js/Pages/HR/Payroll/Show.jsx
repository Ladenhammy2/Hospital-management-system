import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Ban, CheckCircle2, Download, Eye, Landmark, Printer, RefreshCw } from 'lucide-react';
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
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const STATUS_VARIANT = { draft: 'secondary', calculated: 'warning', approved: 'success', paid: 'success', cancelled: 'destructive' };

/** B13.4 — payroll run review: payslip register + lifecycle actions.
 *  Approve posts the accrual JE (Z-4: preparer can't approve own run);
 *  Pay posts the settlement JE against the chosen bank account. */
export default function PayrollShow({ run, bankAccounts }) {
    const { can, user } = usePermissions();
    const [payDialog, setPayDialog] = useState(false);
    const [cancelDialog, setCancelDialog] = useState(false);
    const [bankId, setBankId] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState({});

    const post = (path, data = {}, extra = {}) => router.post(url(`hr/payroll/${run.id}/${path}`), data, {
        preserveScroll: true, onError: setErrors, ...extra,
    });

    const editable = ['draft', 'calculated'].includes(run.status);
    const isPreparer = run.prepared_by?.id === user?.id;

    const slipColumns = [
        {
            accessorKey: 'staff.name', header: 'Staff',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.staff?.name}</div>
                    <div className="text-xs text-muted-foreground">{row.original.staff?.code}{row.original.staff?.department ? ` · ${row.original.staff.department.name}` : ''}</div>
                </div>
            ),
        },
        { accessorKey: 'payslip_number', header: 'Slip', cell: ({ row }) => <span className="font-mono text-xs">{row.original.payslip_number}</span> },
        { accessorKey: 'base_salary', header: 'Base', cell: ({ row }) => formatCurrency(row.original.base_salary) },
        {
            id: 'days', header: 'W/A/LV',
            cell: ({ row }) => <span className="font-mono text-xs">{row.original.days_worked}/{row.original.days_absent}/{row.original.days_leave}</span>,
        },
        { accessorKey: 'overtime_pay', header: 'OT', cell: ({ row }) => formatCurrency(row.original.overtime_pay) },
        { accessorKey: 'gross_pay', header: 'Gross', cell: ({ row }) => formatCurrency(row.original.gross_pay) },
        {
            id: 'statutory', header: 'Statutory',
            cell: ({ row }) => {
                const p = row.original;
                return <span className="font-mono text-xs">{formatCurrency(+p.paye + +p.nssf + +p.nhif + +p.housing_levy)}</span>;
            },
        },
        { accessorKey: 'deductions_total', header: 'Deductions', cell: ({ row }) => formatCurrency(row.original.deductions_total) },
        { accessorKey: 'net_pay', header: 'Net', cell: ({ row }) => <span className="font-medium">{formatCurrency(row.original.net_pay)}</span> },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <div className="flex items-center gap-1">
                    <Button size="sm" variant="ghost" onClick={() => router.get(url(`hr/payroll/payslips/${row.original.id}`))} title="View payslip">
                        <Eye className="h-3.5 w-3.5" />
                    </Button>
                    <Button size="sm" variant="ghost" onClick={() => router.get(url(`hr/payroll/payslips/${row.original.id}/print`))} title="Print">
                        <Printer className="h-3.5 w-3.5" />
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title={`Payroll ${run.run_number}`}
            description={`${run.period_month} · ${run.status}`}
            breadcrumbs={[{ label: 'HR' }, { label: 'Payroll', href: url('hr/payroll') }, { label: run.run_number }]}
            actions={
                <div className="flex items-center gap-2">
                    <Badge variant={STATUS_VARIANT[run.status] ?? 'secondary'} className="text-sm">{run.status}</Badge>
                    {editable && can('B13.4.edit') && (
                        <Button variant="outline" size="sm" onClick={() => post('recalculate')}>
                            <RefreshCw className="mr-1 h-4 w-4" /> Recalculate
                        </Button>
                    )}
                    {run.status === 'calculated' && can('B13.4.approve') && (
                        <Button size="sm" onClick={() => post('approve')} disabled={isPreparer}
                            title={isPreparer ? 'Preparer cannot approve (Z-4)' : 'Approve and post accrual JE'}>
                            <CheckCircle2 className="mr-1 h-4 w-4" /> Approve
                        </Button>
                    )}
                    {run.status === 'approved' && can('B13.4.approve') && (
                        <Button size="sm" onClick={() => { setBankId(''); setErrors({}); setPayDialog(true); }}>
                            <Landmark className="mr-1 h-4 w-4" /> Mark paid
                        </Button>
                    )}
                    {['approved', 'paid'].includes(run.status) && can('B13.4.export') && (
                        <Button variant="outline" size="sm" onClick={() => { window.location.href = url(`hr/payroll/${run.id}/bank-export`); }}>
                            <Download className="mr-1 h-4 w-4" /> Bank file
                        </Button>
                    )}
                    {editable && can('B13.4.void') && (
                        <Button variant="destructive" size="sm" onClick={() => { setReason(''); setErrors({}); setCancelDialog(true); }}>
                            <Ban className="mr-1 h-4 w-4" /> Cancel
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-5">
                <StatCard title="Staff" value={run.staff_count} />
                <StatCard title="Gross" value={formatCurrency(run.total_gross)} />
                <StatCard title="Statutory" value={formatCurrency(+run.total_paye + +run.total_nssf + +run.total_nhif + +run.total_housing_levy)} />
                <StatCard title="Deductions" value={formatCurrency(run.total_deductions)} />
                <StatCard title="Net pay" value={formatCurrency(run.total_net)} />
            </div>

            <div className="mb-6 grid gap-4 text-sm sm:grid-cols-3">
                <div className="rounded-md border p-3">
                    <div className="text-xs uppercase text-muted-foreground">Prepared</div>
                    <div>{run.prepared_by?.name ?? '—'}{run.calculated_at ? ` · ${formatDateTime(run.calculated_at)}` : ''}</div>
                    <div className="mt-2 text-xs uppercase text-muted-foreground">Approved</div>
                    <div>{run.approved_by?.name ?? '—'}{run.approved_at ? ` · ${formatDateTime(run.approved_at)}` : ''}</div>
                </div>
                <div className="rounded-md border p-3">
                    <div className="text-xs uppercase text-muted-foreground">Accrual JE</div>
                    <div className="font-mono">{run.journal_entry?.entry_number ?? '—'}</div>
                    <div className="mt-2 text-xs uppercase text-muted-foreground">Payment JE</div>
                    <div className="font-mono">{run.payment_journal_entry?.entry_number ?? '—'}</div>
                </div>
                <div className="rounded-md border p-3">
                    <div className="text-xs uppercase text-muted-foreground">Fiscal period</div>
                    <div>{run.fiscal_period?.code ?? '—'} {run.fiscal_period ? `(${run.fiscal_period.status})` : ''}</div>
                    <div className="mt-2 text-xs uppercase text-muted-foreground">Paid via</div>
                    <div>{run.bank_account ? `${run.bank_account.name} · ${run.bank_account.bank_name}` : '—'}</div>
                </div>
            </div>

            <Section title="Payslips" description="Statutory = PAYE + NSSF + SHIF + Housing Levy. Slips seal on approval (F-1).">
                <DataTable columns={slipColumns} data={run.payslips} globalFilterPlaceholder="Search payslips…" />
            </Section>

            <Dialog open={payDialog} onOpenChange={setPayDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Mark run as paid</DialogTitle>
                        <DialogDescription>Posts the settlement journal (DR accrued payroll / CR bank) and marks all payslips paid.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Paying bank account" required error={errors.bank_account_id}>
                        <select className={inputClass} value={bankId} onChange={(e) => setBankId(e.target.value)}>
                            <option value="">Choose…</option>
                            {bankAccounts.map((b) => <option key={b.id} value={b.id}>{b.name} — {b.bank_name} ({b.currency})</option>)}
                        </select>
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setPayDialog(false)}>Cancel</Button>
                        <Button disabled={!bankId} onClick={() => post('pay', { bank_account_id: Number(bankId) }, { onSuccess: () => setPayDialog(false) })}>
                            Pay {formatCurrency(run.total_net)}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={cancelDialog} onOpenChange={setCancelDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel payroll run</DialogTitle>
                        <DialogDescription>Draft payslips are removed; the month can be re-run. A reason is required.</DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required error={errors.reason}>
                        <textarea rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            value={reason} onChange={(e) => setReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCancelDialog(false)}>Keep</Button>
                        <Button variant="destructive" disabled={!reason.trim()} onClick={() => post('cancel', { reason })}>Cancel run</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
