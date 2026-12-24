import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CalendarRange, Filter, Plus } from 'lucide-react';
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
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const STATUS_VARIANT = { draft: 'secondary', published: 'success', archived: 'warning' };

/** B13.3 — duty roster register: one plan per department + month. */
export default function RosterIndex({ rosters, filters, departments, defaultMonth, stats }) {
    const { can } = usePermissions();
    const [filter, setFilter] = useState({
        month: filters.month ?? '', status: filters.status ?? '', department_id: filters.department_id ?? '',
    });
    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState({ department_id: '', period_month: defaultMonth, title: '', notes: '' });
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const applyFilter = (e) => {
        e.preventDefault();
        router.get(url('hr/roster'), filter, { preserveState: true });
    };

    const submit = () => {
        setSaving(true);
        router.post(url('hr/roster'), form, {
            onError: (e) => setErrors(e),
            onFinish: () => setSaving(false),
        });
    };

    const columns = [
        {
            accessorKey: 'title', header: 'Roster',
            cell: ({ row }) => (
                <Link href={url(`hr/roster/${row.original.id}`)} className="font-medium text-primary hover:underline">
                    {row.original.title}
                </Link>
            ),
        },
        { accessorKey: 'department', header: 'Department' },
        { accessorKey: 'period_month', header: 'Month', cell: ({ getValue }) => <span className="font-mono">{getValue()}</span> },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => <Badge variant={STATUS_VARIANT[getValue()] ?? 'secondary'}>{getValue()}</Badge>,
        },
        { accessorKey: 'shifts_count', header: 'Shifts' },
        {
            accessorKey: 'published_at', header: 'Published',
            cell: ({ row }) => row.original.published_at
                ? <span>{formatDateTime(row.original.published_at)} <span className="text-xs text-muted-foreground">by {row.original.published_by}</span></span>
                : '—',
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => (
                <Button size="sm" variant="ghost" asChild>
                    <Link href={url(`hr/roster/${row.original.id}`)}>Open</Link>
                </Button>
            ),
        },
    ];

    return (
        <AppLayout
            title="Duty Roster"
            description="B13.3 — Monthly department shift plans. Published rosters feed attendance."
            breadcrumbs={[{ label: 'HR' }, { label: 'Duty Roster' }]}
            actions={can('B13.3.create') && (
                <Button size="sm" onClick={() => { setCreating(true); setErrors({}); }}>
                    <Plus className="mr-1 h-4 w-4" /> New Roster
                </Button>
            )}
        >
            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard title="Draft" value={stats.draft} />
                <StatCard title="Published" value={stats.published} />
                <StatCard title="Archived" value={stats.archived} />
            </div>

            <Section title="Filter" className="mb-6">
                <form onSubmit={applyFilter} className="flex flex-wrap items-center gap-3">
                    <input type="month" className={`${inputClass} w-44`} value={filter.month}
                        onChange={(e) => setFilter((f) => ({ ...f, month: e.target.value }))} />
                    <select className={`${inputClass} w-56`} value={filter.department_id}
                        onChange={(e) => setFilter((f) => ({ ...f, department_id: e.target.value }))}>
                        <option value="">All departments</option>
                        {departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                    </select>
                    <select className={`${inputClass} w-40`} value={filter.status}
                        onChange={(e) => setFilter((f) => ({ ...f, status: e.target.value }))}>
                        <option value="">All statuses</option>
                        <option value="draft">Draft</option>
                        <option value="published">Published</option>
                        <option value="archived">Archived</option>
                    </select>
                    <Button type="submit" size="sm" variant="outline"><Filter className="mr-1 h-3.5 w-3.5" /> Filter</Button>
                </form>
            </Section>

            <Section title="Rosters">
                {rosters.length === 0 ? (
                    <EmptyState icon={CalendarRange} title="No rosters" description="Create a roster for a department and month to start scheduling." />
                ) : (
                    <DataTable columns={columns} data={rosters} globalFilterPlaceholder="Search rosters…" />
                )}
            </Section>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New duty roster</DialogTitle>
                        <DialogDescription>One live roster per department per month at this facility.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Department" required error={errors.department_id}>
                            <select className={inputClass} value={form.department_id}
                                onChange={(e) => setForm((f) => ({ ...f, department_id: e.target.value }))}>
                                <option value="">Select department…</option>
                                {departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                            </select>
                        </FormField>
                        <FormField label="Month" required error={errors.period_month}>
                            <input type="month" className={inputClass} value={form.period_month}
                                onChange={(e) => setForm((f) => ({ ...f, period_month: e.target.value }))} />
                        </FormField>
                        <FormField label="Title (optional)" error={errors.title}>
                            <input className={inputClass} placeholder="Defaults to “Department — Mon YYYY”" value={form.title}
                                onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))} />
                        </FormField>
                        <FormField label="Notes" error={errors.notes}>
                            <textarea rows={2} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                                value={form.notes} onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
                        <Button onClick={submit} disabled={saving || !form.department_id || !form.period_month}>Create roster</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
