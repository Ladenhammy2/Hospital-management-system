import { router } from '@inertiajs/react';
import { Eye, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** Self-service — the logged-in employee's own approved/paid payslips
 *  (P-1: only slips for the staff record linked to this user). */
export default function MyPayslips({ staff, payslips }) {
    const columns = [
        { accessorKey: 'payslip_number', header: 'Slip', cell: ({ row }) => <span className="font-mono text-xs">{row.original.payslip_number}</span> },
        { accessorKey: 'run.period_month', header: 'Month', cell: ({ row }) => row.original.run?.period_month },
        { accessorKey: 'run.run_number', header: 'Run', cell: ({ row }) => <span className="font-mono text-xs">{row.original.run?.run_number}</span> },
        { accessorKey: 'gross_pay', header: 'Gross', cell: ({ row }) => formatCurrency(row.original.gross_pay) },
        { accessorKey: 'deductions_total', header: 'Deductions', cell: ({ row }) => formatCurrency(row.original.deductions_total) },
        { accessorKey: 'net_pay', header: 'Net', cell: ({ row }) => <span className="font-medium">{formatCurrency(row.original.net_pay)}</span> },
        { accessorKey: 'status', header: 'Status', cell: ({ row }) => <Badge variant={row.original.status === 'paid' ? 'success' : 'secondary'}>{row.original.status}</Badge> },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <Button size="sm" variant="ghost" onClick={() => router.get(url(`hr/payroll/payslips/${row.original.id}`))}>
                    <Eye className="h-3.5 w-3.5" />
                </Button>
            ),
        },
    ];

    return (
        <AppLayout title="My Payslips" description="Your approved and paid payslips." breadcrumbs={[{ label: 'HR' }, { label: 'My Payslips' }]}>
            <Section>
                {!staff ? (
                    <EmptyState icon={Wallet} title="No staff record" description="Your user account is not linked to a staff record." />
                ) : payslips.data?.length === 0 ? (
                    <EmptyState icon={Wallet} title="No payslips yet" description="Payslips appear here once a payroll run covering you is approved." />
                ) : (
                    <DataTable columns={columns} data={payslips.data} globalFilterPlaceholder="Search…" />
                )}
            </Section>
        </AppLayout>
    );
}
