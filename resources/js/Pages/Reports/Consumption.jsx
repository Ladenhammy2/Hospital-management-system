import { router } from '@inertiajs/react';
import { ArrowDownToLine, ArrowRightLeft, PackageMinus, Pill, ReceiptText, X } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const TYPE_LABEL = {
    dispense: 'Dispensed', issue: 'Issued', usage: 'Usage',
    expiry_writeoff: 'Expired', return_writeoff: 'Written off',
    supplier_return: 'Supplier return', adjustment: 'Adjustment', transfer_out: 'Transfer',
};

/** B10.13 — consumption reports: a derived ledger rollup. Consumption
 *  (dispensed / issued / usage) is separated from losses (write-offs,
 *  supplier returns, negative adjustments) so shrinkage never inflates
 *  usage; transfers memo only. Value = leg qty × batch cost paid at
 *  receipt. Store filter is the actor's assigned stores (I-9). */
export default function Consumption({ filters, stores, summary, byDrug, byStore, losses, transfers, detail, detailDrugId }) {
    const { can } = usePermissions();

    const apply = (patch) => router.get(url('reports/consumption'), {
        from: filters.from, to: filters.to, store_id: filters.store_id || undefined, ...patch,
    }, { preserveState: true });

    const drill = (drugId) => router.get(url('reports/consumption'), {
        from: filters.from, to: filters.to, store_id: filters.store_id, drug_id: drugId,
    }, { preserveState: true });

    const drugColumns = [
        {
            accessorKey: 'drug', header: 'Item',
            cell: ({ row }) => (
                <span className="text-sm font-medium">{row.original.drug}
                    {row.original.controlled && <Badge className="ml-2" variant="warning">Controlled</Badge>}
                    {row.original.consumable && <Badge className="ml-2" variant="secondary">Supply</Badge>}
                </span>
            ),
        },
        { accessorKey: 'dispense_qty', header: 'Dispensed', cell: ({ getValue }) => <span className="text-xs">{formatNumber(getValue())}</span> },
        { accessorKey: 'issue_qty', header: 'Issued', cell: ({ getValue }) => <span className="text-xs">{formatNumber(getValue())}</span> },
        { accessorKey: 'usage_qty', header: 'Usage', cell: ({ getValue }) => <span className="text-xs">{formatNumber(getValue())}</span> },
        { accessorKey: 'consumed_qty', header: 'Consumed', cell: ({ getValue }) => <span className="font-medium text-xs">{formatNumber(getValue())}</span> },
        { accessorKey: 'consumed_value', header: 'Value', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'loss_qty', header: 'Loss qty', cell: ({ getValue }) => <span className="text-xs text-red-700">{formatNumber(getValue())}</span> },
        { accessorKey: 'loss_value', header: 'Loss value', cell: ({ getValue }) => <span className="text-red-700"><MoneyDisplay amount={getValue()} /></span> },
        {
            id: 'drill', header: '',
            cell: ({ row }) => filters.store_id && (
                <Button size="sm" variant="ghost" onClick={() => drill(row.original.drug_id)}>Detail</Button>
            ),
        },
    ];

    const detailColumns = [
        { accessorKey: 'at', header: 'When', cell: ({ getValue }) => <span className="text-xs">{formatDateTime(getValue())}</span> },
        { accessorKey: 'type', header: 'Type', cell: ({ getValue }) => <Badge variant="secondary">{TYPE_LABEL[getValue()] ?? getValue()}</Badge> },
        {
            accessorKey: 'quantity', header: 'Qty',
            cell: ({ getValue }) => <span className={`font-mono text-xs ${getValue() < 0 ? 'text-red-700' : 'text-emerald-700'}`}>{formatNumber(getValue())}</span>,
        },
        { accessorKey: 'value', header: 'Value', cell: ({ getValue }) => <MoneyDisplay amount={getValue()} /> },
        { accessorKey: 'batch', header: 'Batch', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue() ?? '—'}</span> },
        {
            accessorKey: 'source', header: 'Source',
            cell: ({ getValue }) => {
                const s = getValue();
                if (!s) return <span className="text-xs text-muted-foreground">—</span>;
                return s.url
                    ? <a href={url(s.url.replace(/^\//, ''))} className="text-xs font-mono text-teal-700 hover:underline">{s.label}</a>
                    : <span className="font-mono text-xs">{s.label}</span>;
            },
        },
        { accessorKey: 'reason', header: 'Reason', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'actor', header: 'By', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
        { accessorKey: 'note', header: 'Note', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
    ];

    const detailDrug = byDrug.find((d) => d.drug_id === detailDrugId);

    return (
        <AppLayout
            title="Consumption reports"
            description="B10.13 — stock consumed vs lost, derived from the ledger. Value at batch cost paid."
            breadcrumbs={[{ label: 'Procurement' }, { label: 'Consumption reports' }]}
        >
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap items-end gap-2">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Store</label>
                        <SearchableSelect
                            value={filters.store_id ?? ''}
                            onChange={(v) => apply({ store_id: v || undefined, drug_id: undefined })}
                            options={stores.map((s) => ({ value: s.id, label: s.name }))}
                            placeholder="All my stores"
                            className="w-52"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Dates</label>
                        <DateRangePicker
                            value={{ from: filters.from, to: filters.to }}
                            onChange={({ from, to }) => apply({ from: from || undefined, to: to || undefined, drug_id: undefined })}
                        />
                    </div>
                </div>
                {can('B10.13.export') && (
                    <Button size="sm" variant="outline" asChild>
                        <a href={url(`reports/consumption-export?from=${filters.from}&to=${filters.to}${filters.store_id ? `&store_id=${filters.store_id}` : ''}`)}>
                            <ArrowDownToLine className="h-4 w-4" /> Export CSV
                        </a>
                    </Button>
                )}
            </div>

            <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-5">
                <StatCard title="Consumed qty" value={formatNumber(summary.consumed_qty)} icon={Pill} />
                <StatCard title="Consumed value" value={<MoneyDisplay amount={summary.consumed_value} />} icon={ReceiptText} />
                <StatCard title="Loss qty" value={formatNumber(summary.loss_qty)} icon={PackageMinus} />
                <StatCard title="Loss value" value={<MoneyDisplay amount={summary.loss_value} />} icon={PackageMinus} />
                <StatCard title="Items" value={summary.drugs} icon={ArrowRightLeft} />
            </div>

            {byStore.length > 1 && (
                <div className="mb-4">
                    <Section title="By store" description="Consumption vs losses per store — your assigned stores only (I-9).">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2">Store</th>
                                    <th className="py-2 text-right">Consumed</th>
                                    <th className="py-2 text-right">Value</th>
                                    <th className="py-2 text-right">Loss</th>
                                    <th className="py-2 text-right">Loss value</th>
                                </tr>
                            </thead>
                            <tbody>
                                {byStore.map((s) => (
                                    <tr key={s.store_id} className="border-b last:border-0">
                                        <td className="py-2">{s.store}</td>
                                        <td className="py-2 text-right">{formatNumber(s.consumed_qty)}</td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={s.consumed_value} /></td>
                                        <td className="py-2 text-right text-red-700">{formatNumber(s.loss_qty)}</td>
                                        <td className="py-2 text-right text-red-700"><MoneyDisplay amount={s.loss_value} /></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </Section>
                </div>
            )}

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <Section title="By item" description="Consumption splits by destination (dispensed / issued / usage); losses stay separate. Sorted by value.">
                        <DataTable columns={drugColumns} data={byDrug} pageSize={15}
                            empty={<EmptyState icon={Pill} title="No consumption" description="Nothing moved out of these stores in this window." />} />
                    </Section>
                </div>
                <div className="space-y-4">
                    <Section title="Losses" description="Exits that are not consumption — write-offs, supplier returns, negative adjustments.">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="py-2">Type</th>
                                    <th className="py-2 text-right">Qty</th>
                                    <th className="py-2 text-right">Value</th>
                                </tr>
                            </thead>
                            <tbody>
                                {losses.map((l) => (
                                    <tr key={l.type} className="border-b last:border-0">
                                        <td className="py-2">{TYPE_LABEL[l.type] ?? l.type}</td>
                                        <td className="py-2 text-right">{formatNumber(l.qty)}</td>
                                        <td className="py-2 text-right font-medium"><MoneyDisplay amount={l.value} /></td>
                                    </tr>
                                ))}
                                {losses.length === 0 && (
                                    <tr><td colSpan={3} className="py-4 text-center text-sm text-muted-foreground">No losses in this window.</td></tr>
                                )}
                            </tbody>
                        </table>
                    </Section>

                    <Section title="Transfers (memo)" description="Stock that moved between stores — excluded: it will be consumed where it lands, not here.">
                        <div className="flex items-center justify-between py-1 text-sm">
                            <span className="text-muted-foreground">Transferred out</span>
                            <span className="font-medium">{formatNumber(transfers.qty)} · <MoneyDisplay amount={transfers.value} /></span>
                        </div>
                    </Section>
                </div>
            </div>

            {detail && (
                <div className="mt-4">
                    <Section
                        title={`Ledger detail — ${detailDrug?.drug ?? 'item'}`}
                        description="Every leg in this window for the selected item and store, with provenance."
                        actions={(
                            <Button size="sm" variant="ghost" onClick={() => apply({ drug_id: undefined })}>
                                <X className="h-3.5 w-3.5" /> Close
                            </Button>
                        )}
                    >
                        <DataTable columns={detailColumns} data={detail} pageSize={15}
                            empty={<EmptyState icon={ReceiptText} title="No legs" description="Nothing moved in this window." />} />
                    </Section>
                </div>
            )}
        </AppLayout>
    );
}
