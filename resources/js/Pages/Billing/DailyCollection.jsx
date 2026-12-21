import { router } from '@inertiajs/react';
import { ArrowDownToLine, Banknote, HandCoins, ReceiptText, Undo2, Wallet } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** B9.9 — daily collection report: one cashier-day reconciled.
 *  Everything derives from the posted ledger (F-10): receipts by
 *  method and cashier, refunds out, deposits taken. CSV under
 *  B9.9.export. */
export default function DailyCollection({ filters, rows, refunds, deposits, byMethod, byCashier, stats }) {
    const { can } = usePermissions();

    const pickRange = ({ from, to }) => router.get(url('billing/reports/daily-collection'),
        { from: from || undefined, to: to || undefined }, { preserveState: true });

    const receiptColumns = [
        { accessorKey: 'receipt', header: 'Receipt', cell: ({ getValue }) => <span className="font-mono text-xs font-semibold">{getValue()}</span> },
        { accessorKey: 'invoice', header: 'Invoice', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'patient', header: 'Patient' },
        {
            accessorKey: 'method', header: 'Method',
            cell: ({ row }) => (
                <span className="capitalize text-sm">{row.original.method}
                    {row.original.reference && <span className="ml-1 text-xs text-muted-foreground">({row.original.reference})</span>}
                </span>
            ),
        },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'cashier', header: 'Cashier', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'shift', header: 'Shift', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'at', header: 'Time', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
    ];

    const refundColumns = [
        { accessorKey: 'voucher', header: 'Voucher', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'invoice', header: 'Invoice', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => <span className="text-red-700">−<MoneyDisplay amount={getValue()} /></span> },
        { accessorKey: 'method', header: 'Method', cell: ({ getValue }) => <span className="capitalize">{getValue()}</span> },
        { accessorKey: 'cashier', header: 'Issued by', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'at', header: 'Time', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
    ];

    const depositColumns = [
        { accessorKey: 'number', header: 'Deposit', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'patient', header: 'Patient' },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'method', header: 'Method', cell: ({ getValue }) => <span className="capitalize">{getValue()}</span> },
        { accessorKey: 'cashier', header: 'Received by', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'at', header: 'Time', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
    ];

    return (
        <AppLayout
            title="Daily collection"
            description="B9.9 — one cashier-day reconciled: receipts by method and cashier, refunds out, advances held."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Daily collection' }]}
        >
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex items-end gap-2">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Dates</label>
                        <DateRangePicker
                            value={{ from: filters.from, to: filters.to }}
                            onChange={pickRange}
                        />
                    </div>
                </div>
                {can('B9.9.export') && (
                    <Button size="sm" variant="outline" asChild>
                        <a href={url(`billing/reports/daily-collection-export?from=${filters.from}&to=${filters.to}`)}>
                            <ArrowDownToLine className="h-4 w-4" /> Export CSV
                        </a>
                    </Button>
                )}
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-5">
                <StatCard title="Collected" value={<MoneyDisplay amount={stats.collected} />} icon={Banknote} />
                <StatCard title="Receipts" value={stats.receipts} icon={ReceiptText} />
                <StatCard title="Refunded" value={<MoneyDisplay amount={stats.refunded} />} icon={Undo2} />
                <StatCard title="Deposits taken" value={<MoneyDisplay amount={stats.deposits_taken} />} icon={Wallet} />
                <StatCard title="Net" value={<MoneyDisplay amount={stats.net} />} icon={HandCoins} />
            </div>

            <div className="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Section title="By method" description="Posted receipts grouped by tender.">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2">Method</th>
                                <th className="py-2 text-right">Receipts</th>
                                <th className="py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            {byMethod.map((m) => (
                                <tr key={m.method} className="border-b last:border-0">
                                    <td className="py-2 capitalize">{m.method}</td>
                                    <td className="py-2 text-right">{m.count}</td>
                                    <td className="py-2 text-right font-medium"><MoneyDisplay amount={m.total} /></td>
                                </tr>
                            ))}
                            {byMethod.length === 0 && (
                                <tr><td colSpan={3} className="py-4 text-center text-sm text-muted-foreground">No receipts this day.</td></tr>
                            )}
                        </tbody>
                    </table>
                </Section>
                <Section title="By cashier" description="Each cashier's posted legs, with the binding shift.">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="py-2">Cashier</th>
                                <th className="py-2">Shift</th>
                                <th className="py-2 text-right">Receipts</th>
                                <th className="py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            {byCashier.map((c, i) => (
                                <tr key={i} className="border-b last:border-0">
                                    <td className="py-2">{c.cashier}</td>
                                    <td className="py-2 font-mono text-xs">{c.shift ?? '—'}</td>
                                    <td className="py-2 text-right">{c.receipts}</td>
                                    <td className="py-2 text-right font-medium"><MoneyDisplay amount={c.total} /></td>
                                </tr>
                            ))}
                            {byCashier.length === 0 && (
                                <tr><td colSpan={4} className="py-4 text-center text-sm text-muted-foreground">No receipts this day.</td></tr>
                            )}
                        </tbody>
                    </table>
                </Section>
            </div>

            <Section title="Receipts" description="Every posted receipt this day.">
                <DataTable columns={receiptColumns} data={rows} pageSize={15}
                    empty={<EmptyState icon={ReceiptText} title="No receipts" description="Nothing was collected in this period." />} />
            </Section>

            {refunds.length > 0 && (
                <div className="mt-4">
                    <Section title="Refunds" description="Money paid back — nets against the day.">
                        <DataTable columns={refundColumns} data={refunds} pageSize={10} />
                    </Section>
                </div>
            )}

            {deposits.length > 0 && (
                <div className="mt-4">
                    <Section title="Deposits taken" description="Advances held on account — not yet billed money.">
                        <DataTable columns={depositColumns} data={deposits} pageSize={10} />
                    </Section>
                </div>
            )}
        </AppLayout>
    );
}
