import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { BookOpen, Download, FilePlus2, Filter } from 'lucide-react';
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

export default function JournalsIndex({ entries, filters, stats }) {
    const { can } = usePermissions();
    const [filterForm, setFilterForm] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        status: filters.status ?? '',
    });

    const applyFilters = (e) => {
        e.preventDefault();
        router.get(url('finance/journals'), filterForm, { preserveState: true });
    };

    const columns = [
        {
            accessorKey: 'entry_number',
            header: 'Voucher #',
            cell: ({ row }) => (
                <Link
                    href={url(`finance/journals/${row.original.id}`)}
                    className="font-mono font-medium text-primary hover:underline"
                >
                    {row.original.entry_number}
                </Link>
            ),
        },
        {
            accessorKey: 'entry_date',
            header: 'Date',
            cell: ({ getValue }) => formatDate(getValue()),
        },
        {
            accessorKey: 'memo',
            header: 'Memo / Description',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium text-foreground">{row.original.memo}</div>
                    {row.original.source_type && (
                        <div className="text-xs text-muted-foreground">
                            Ref: {row.original.source_type} #{row.original.source_id}
                        </div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ getValue }) => {
                const s = getValue();
                const variant = s === 'posted' ? 'success' : s === 'draft' ? 'secondary' : 'destructive';
                return <Badge variant={variant}>{s}</Badge>;
            },
        },
        {
            accessorKey: 'total_debit',
            header: 'Amount',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'posted_by',
            header: 'Posted By',
            cell: ({ row }) => row.original.posted_by ?? row.original.created_by ?? '—',
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => (
                <Button size="sm" variant="ghost" asChild>
                    <Link href={url(`finance/journals/${row.original.id}`)}>Open</Link>
                </Button>
            ),
        },
    ];

    return (
        <AppLayout
            title="Journal Entries"
            description="B12.1 — General Ledger double-entry vouchers, automated event journals, and reversal audit."
            breadcrumbs={[{ label: 'Finance' }, { label: 'Journal Entries' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B12.1.export') && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                const params = new URLSearchParams(filterForm).toString();
                                window.location.href = url(`finance/journals-export?${params}`);
                            }}
                        >
                            <Download className="mr-1 h-4 w-4" /> Export CSV
                        </Button>
                    )}
                    {can('B12.1.create') && (
                        <Button size="sm" asChild>
                            <Link href={url('finance/journals/new')}>
                                <FilePlus2 className="mr-1 h-4 w-4" /> New Journal
                            </Link>
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard title="Posted Vouchers" value={stats.total_posted} />
                <StatCard title="Draft Vouchers" value={stats.total_draft} />
                <StatCard title="Period Entries" value={stats.period_entries} />
            </div>

            <Section title="Filter Vouchers" className="mb-6">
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
                        value={filterForm.status}
                        onChange={(e) => setFilterForm((f) => ({ ...f, status: e.target.value }))}
                    >
                        <option value="">All Statuses</option>
                        <option value="posted">Posted</option>
                        <option value="draft">Draft</option>
                        <option value="voided">Voided</option>
                    </select>
                    <Button type="submit" size="sm" variant="outline">
                        <Filter className="mr-1 h-3.5 w-3.5" /> Filter
                    </Button>
                </form>
            </Section>

            <Section title="General Ledger Vouchers" description="Append-only double-entry books. Posted vouchers are immutable (F-1).">
                {entries.data?.length === 0 ? (
                    <EmptyState
                        icon={BookOpen}
                        title="No journal vouchers found"
                        description="Operational billings and manual entries will appear here."
                    />
                ) : (
                    <DataTable
                        columns={columns}
                        data={entries.data ?? []}
                        globalFilterPlaceholder="Search by voucher # or memo…"
                    />
                )}
            </Section>
        </AppLayout>
    );
}
