import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { DoorOpen, KeyRound } from 'lucide-react';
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
import { EmptyState } from '@/src/components/ui/feedback';
import { DateRangePicker, Input } from '@/src/components/ui/inputs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const statusVariant = { open: 'success', closed: 'warning', approved: 'secondary' };

/** B9.8 — cashier shifts (F-6). Cashiers open/close their own till;
 *  supervisors see all branch shifts and approve closed ones. */
export default function ShiftsIndex({ rows, filters, ownOpenShift, counterOptions = [], supervisor, stats }) {
    const { can } = usePermissions();
    const [openDialog, setOpenDialog] = useState(false);
    const [form, setForm] = useState({ opening_float: '0', counter: '', note: '' });

    const apply = (over = {}) => router.get(url('shifts'), {
        status: over.status ?? filters?.status ?? undefined,
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const openShift = () => router.post(url('shifts'), {
        opening_float: parseFloat(form.opening_float) || 0,
        counter: form.counter.trim() || null,
        note: form.note.trim() || null,
    }, { onSuccess: () => setOpenDialog(false) });

    const columns = [
        {
            accessorKey: 'number', header: 'Shift',
            cell: ({ row }) => (
                <Link href={url(`shifts/${row.original.id}`)}
                    className="font-mono text-xs font-semibold text-blue-700 hover:underline">
                    {row.original.number}
                </Link>
            ),
        },
        ...(supervisor ? [{ accessorKey: 'cashier', header: 'Cashier' }] : []),
        { accessorKey: 'counter', header: 'Counter', cell: ({ getValue }) => getValue() ?? '—' },
        { accessorKey: 'opened_at', header: 'Opened', cell: ({ getValue }) => formatDateTime(getValue()) },
        {
            accessorKey: 'opening_float', header: 'Float',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'expected', header: 'Expected cash',
            cell: ({ getValue }) => <MoneyDisplay amount={getValue()} />,
        },
        {
            accessorKey: 'variance', header: 'Variance',
            cell: ({ row }) => row.original.variance === null ? '—'
                : <span className={row.original.variance !== 0 ? 'font-medium text-red-700' : ''}>
                    <MoneyDisplay amount={row.original.variance} />
                </span>,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={statusVariant[getValue()] ?? 'outline'}>{getValue()}</Badge>,
        },
    ];

    return (
        <AppLayout
            title="Cashier shifts"
            description="Till sessions — every payment and refund binds to the cashier's open shift (F-6)."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Shifts' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Open shifts" value={stats.open} icon={DoorOpen} />
                <StatCard title="Awaiting approval" value={stats.awaiting_approval} icon={KeyRound} />
                <div className="flex items-center justify-end">
                    {can('B9.8.create') && !ownOpenShift && (
                        <Button onClick={() => setOpenDialog(true)}><DoorOpen className="h-4 w-4" /> Open shift</Button>
                    )}
                </div>
            </div>

            {ownOpenShift && (
                <div className="mb-4 rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                    Your shift <Link className="font-mono font-semibold underline" href={url(`shifts/${ownOpenShift.id}`)}>{ownOpenShift.shift_number}</Link>
                    {' '}is open{ownOpenShift.counter ? ` at ${ownOpenShift.counter}` : ''} — opened {formatDateTime(ownOpenShift.opened_at)}.
                </div>
            )}

            <Section title="Shifts" description={supervisor ? 'All branch shifts — you can approve closed ones.' : 'Your till sessions.'}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    {['', 'open', 'closed', 'approved'].map((s) => (
                        <Button key={s || 'all'} size="sm" variant={(filters?.status ?? '') === s ? 'default' : 'outline'}
                            onClick={() => apply({ status: s || undefined })}>
                            {s || 'all'}
                        </Button>
                    ))}
                    <div className="ml-auto">
                        <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                            onChange={(r) => apply({ from: r.from, to: r.to })} />
                    </div>
                </div>

                <DataTable columns={columns} data={rows} pageSize={15}
                    searchPlaceholder="Search shifts…"
                    empty={<EmptyState icon={DoorOpen} title="No shifts yet" description="Open a shift before collecting payments (F-6)." />} />
            </Section>

            <Dialog open={openDialog} onOpenChange={setOpenDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Open shift</DialogTitle>
                        <DialogDescription>
                            Declare the starting float — collections and refunds bind to this
                            till until you close it and a supervisor approves.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Opening float" required>
                        <Input type="number" step="any" min="0" value={form.opening_float}
                            onChange={(e) => setForm((f) => ({ ...f, opening_float: e.target.value }))} />
                    </FormField>
                    <FormField label="Counter / till">
                        {/* A9.11 — master list when configured; free text otherwise. */}
                        {counterOptions.length > 0 ? (
                            <SearchableSelect value={form.counter}
                                onChange={(v) => setForm((f) => ({ ...f, counter: v }))}
                                options={counterOptions.map((c) => ({ value: c, label: c }))}
                                placeholder="— counter —" />
                        ) : (
                            <Input value={form.counter}
                                placeholder="e.g. Main counter"
                                onChange={(e) => setForm((f) => ({ ...f, counter: e.target.value }))} />
                        )}
                    </FormField>
                    <FormField label="Note">
                        <Input value={form.note}
                            onChange={(e) => setForm((f) => ({ ...f, note: e.target.value }))} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="ghost" onClick={() => setOpenDialog(false)}>Cancel</Button>
                        <Button onClick={openShift}>Open shift</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
