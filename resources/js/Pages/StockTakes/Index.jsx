import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ClipboardCheck, FilePlus2, ScanBarcode } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { EmptyState } from '@/src/components/ui/feedback';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { open: 'info', submitted: 'warning', approved: 'success', cancelled: 'secondary' };

/** B10.10 — stock take worklist: open/submitted takes on MY assigned
 *  stores (I-9). The counter submits; a supervisor approves (Z-4). */
export default function StockTakesIndex({ rows, stores, stats }) {
    const { can } = usePermissions();
    const [openDialog, setOpenDialog] = useState(false);
    const [form, setForm] = useState({ store_id: '', note: '' });

    const create = () => router.post(url('stock-takes'), {
        store_id: parseInt(form.store_id, 10),
        note: form.note.trim() || null,
    }, { onSuccess: () => setOpenDialog(false) });

    const columns = [
        {
            accessorKey: 'number', header: 'Take',
            cell: ({ row }) => (
                <Link href={url(`stock-takes/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-blue-700 hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        { accessorKey: 'store', header: 'Store' },
        {
            accessorKey: 'lines', header: 'Lines',
            cell: ({ row }) => `${row.original.lines} (${row.original.variance_lines} variance)`,
        },
        { accessorKey: 'submitted_by', header: 'Counted by', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'approved_by', header: 'Approved by', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'created_at', header: 'Opened', cell: ({ getValue }) => formatDateTime(getValue()) },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={statusVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>,
        },
    ];

    return (
        <AppLayout
            title="Stock takes"
            description="Physical counts — snapshot a store, count every batch, supervisor approves the variance postings (Z-4)."
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock takes' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Active takes" value={stats.active} icon={ClipboardCheck} />
                <StatCard title="Awaiting approval" value={stats.awaiting_approval} icon={ScanBarcode} />
                <div className="flex items-center justify-end">
                    {can('B10.10.create') && (
                        <Button onClick={() => setOpenDialog(true)} disabled={stores.length === 0}>
                            <FilePlus2 className="h-4 w-4" /> Open a take
                        </Button>
                    )}
                </div>
            </div>

            <Section title="Stock takes" description="Takes on stores assigned to you.">
                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search takes…"
                    empty={<EmptyState icon={ClipboardCheck} title="No stock takes"
                        description="Open a take to freeze a count sheet of every live batch in the store." />} />
            </Section>

            <Dialog open={openDialog} onOpenChange={setOpenDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Open a stock take</DialogTitle>
                        <DialogDescription>
                            The store's live batches are snapshot into the count sheet —
                            then count every line and submit for approval.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Store" required>
                        <SearchableSelect
                            value={form.store_id}
                            onChange={(v) => setForm((f) => ({ ...f, store_id: v }))}
                            options={stores.map((s) => ({ value: String(s.id), label: `${s.name} (${s.code})` }))}
                            placeholder="Choose a store…" />
                    </FormField>
                    <FormField label="Note">
                        <input value={form.note}
                            className="h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm"
                            placeholder="e.g. Monthly count, spot check"
                            onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setOpenDialog(false)}>Cancel</Button>
                        <Button disabled={!form.store_id} onClick={create}>Open take</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
