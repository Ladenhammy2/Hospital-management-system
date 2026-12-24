import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Download, FilePlus2, Filter, Receipt } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { DataTable } from '@/src/components/data-display/data-table';
import { EmptyState } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 rounded-md border border-input bg-white px-3 text-sm shadow-sm';

export default function ExpensesIndex({ expenses, categories, filters, stats }) {
    const { can } = usePermissions();
    const [filterForm, setFilterForm] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        category_id: filters.category_id ?? '',
        status: filters.status ?? '',
    });

    const applyFilters = (e) => {
        e.preventDefault();
        router.get(url('finance/expenses'), filterForm, { preserveState: true });
    };

    const columns = [
        {
            accessorKey: 'expense_number',
            header: 'Voucher #',
            cell: ({ row }) => (
                <Link
                    href={url(`finance/expenses/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.expense_number}
                </Link>
            ),
        },
        {
            accessorKey: 'expense_date',
            header: 'Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'category',
            header: 'Category',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'payee',
            header: 'Payee',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium text-foreground">{row.original.payee}</div>
                    <div className="text-xs text-muted-foreground">{row.original.description}</div>
                </div>
            ),
        },
        {
            accessorKey: 'amount',
            header: 'Amount',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'method',
            header: 'Method',
            cell: ({ getValue }) => <span className="capitalize">{getValue()?.replace('_', ' ')}</span>,
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => {
                const s = getValue();
                return <Badge variant={s === 'posted' ? 'success' : 'destructive'}>{s}</Badge>;
            },
        },
        {
            accessorKey: 'journal_number',
            header: 'GL Journal',
            cell: ({ row }) =>
                row.original.journal_entry_id ? (
                    <Link
                        href={url(`finance/journals/${row.original.journal_entry_id}`)}
                        className="font-mono text-xs text-primary hover:underline"
                    >
                        {row.original.journal_number}
                    </Link>
                ) : (
                    '—'
                ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => (
                <Button size="sm" variant="ghost" asChild>
                    <Link href={url(`finance/expenses/${row.original.id}`)}>Open</Link>
                </Button>
            ),
        },
    ];

    return (
        <AppLayout
            title="Expense Entry"
            description="B12.4 — Petty cash, overheads, and vendor disbursements. Every expense auto-posts to the GL."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Expenses' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B12.4.export') && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                const params = new URLSearchParams(filterForm).toString();
                                window.location.href = url(`finance/expenses-export?${params}`);
                            }}
                        >
                            <Download className="mr-1 h-4 w-4" /> Export CSV
                        </Button>
                    )}
                    {can('B12.4.create') && (
                        <Button size="sm" asChild>
                            <Link href={url('finance/expenses/new')}>
                                <FilePlus2 className="mr-1 h-4 w-4" /> Record Expense
                            </Link>
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard
                    title="Total Disbursed"
                    value={<MoneyDisplay amount={stats.total_amount} />}
                />
                <StatCard title="Active Vouchers" value={stats.posted_count} />
                <StatCard title="Voided Vouchers" value={stats.voided_count} />
            </div>

            <Section title="Filter Expenses" className="mb-6">
                <form onSubmit={applyFilters} className="flex flex-wrap items-center gap-3">
                    <input
                        type="date"
                        className={inputClass}
                        value={filterForm.from}
                        onChange={(e) => setFilterForm((f) => ({ ...f, from: e.target.value }))}
                        title="From Date"
                    />
                    <span className="text-muted-foreground">to</span>
                    <input
                        type="date"
                        className={inputClass}
                        value={filterForm.to}
                        onChange={(e) => setFilterForm((f) => ({ ...f, to: e.target.value }))}
                        title="To Date"
                    />
                    <select
                        className={inputClass}
                        value={filterForm.category_id}
                        onChange={(e) => setFilterForm((f) => ({ ...f, category_id: e.target.value }))}
                    >
                        <option value="">All Categories</option>
                        {categories.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                    <select
                        className={inputClass}
                        value={filterForm.status}
                        onChange={(e) => setFilterForm((f) => ({ ...f, status: e.target.value }))}
                    >
                        <option value="">All Statuses</option>
                        <option value="posted">Posted</option>
                        <option value="voided">Voided</option>
                    </select>
                    <Button type="submit" size="sm" variant="outline">
                        <Filter className="mr-1 h-3.5 w-3.5" /> Filter
                    </Button>
                </form>
            </Section>

            <Section title="Expense Vouchers" description="Disbursement ledger with F-1 audit immutability.">
                {expenses.data?.length === 0 ? (
                    <EmptyState
                        icon={Receipt}
                        title="No expense vouchers found"
                        description="Operating expenses recorded will appear here and in the General Ledger."
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={expenses.data ?? []}
                        globalFilterPlaceholder="Search by voucher #, payee, or description…"
                    />
                )}
            </Section>
        </AppLayout>
    );
}
