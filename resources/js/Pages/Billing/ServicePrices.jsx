import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { CircleCheck, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency, formatDate } from '@/src/lib/formatters';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY = { service_item_id: '', patient_category_id: '', price: '', effective_from: '' };

/** A9.4 — effective-dated service tariffs (M-2). New rows land
 *  `pending` and only resolve for billing after a *different* user
 *  approves (M-6/Z-4 — self-approval needs the A9.4S override).
 *  Approving supersedes the older approved row in the SAME scope —
 *  a category tariff never supersedes the generic fallback. */
export default function ServicePrices({ rows, serviceOptions, categoryOptions, routes }) {
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const [dialogOpen, setDialogOpen] = useState(false);
    const [form, setForm] = useState(EMPTY);

    const pending = rows.filter((r) => r.status === 'pending');
    const history = rows.filter((r) => r.status !== 'pending');

    const submit = () => router.post(routes.store, {
        ...form,
        patient_category_id: form.patient_category_id || null,
    }, { preserveScroll: true, onSuccess: () => { setDialogOpen(false); setForm(EMPTY); } });

    const approve = (id) => router.post(routes.approve.replace('__ID__', id), {}, { preserveScroll: true });
    const destroy = (id) => router.delete(routes.destroy.replace('__ID__', id), { preserveScroll: true });

    const columns = [
        {
            accessorKey: 'service', header: 'Service',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.service}</div>
                    <div className="text-xs text-muted-foreground font-mono">{row.original.service_code}</div>
                </div>
            ),
        },
        {
            accessorKey: 'patient_category', header: 'Category',
            cell: ({ getValue }) => getValue()
                ? <Badge variant="outline">{getValue()}</Badge>
                : <span className="text-xs text-muted-foreground">all patients</span>,
        },
        {
            accessorKey: 'price', header: 'Price',
            cell: ({ getValue }) => <span className="font-semibold">{formatCurrency(getValue())}</span>,
        },
        {
            accessorKey: 'effective_from', header: 'Effective',
            cell: ({ getValue }) => <span className="text-sm">{formatDate(getValue())}</span>,
        },
        {
            accessorKey: 'status', header: 'Status',
            cell: ({ getValue }) => (
                <Badge variant={{ pending: 'warning', approved: 'success', superseded: 'outline' }[getValue()] ?? 'outline'}>
                    {getValue().toUpperCase()}
                </Badge>
            ),
        },
        {
            accessorKey: 'created_by', header: 'By',
            cell: ({ row }) => (
                <div className="flex flex-col text-xs">
                    <span>{row.original.created_by}</span>
                    {row.original.approved_by && (
                        <span className="text-muted-foreground">✓ {row.original.approved_by}</span>
                    )}
                </div>
            ),
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                if (r.status !== 'pending') return null;
                return (
                    <div className="flex justify-end gap-1">
                        {can('A9.4.approve') && (
                            <Button size="sm" variant="outline" onClick={() => approve(r.id)}
                                title={r.created_by_id === auth.user.id && !can('A9.4S.approve') ? 'You created this row — another user must approve (Z-4)' : 'Approve tariff'}>
                                <CircleCheck className="h-4 w-4" /> Approve
                            </Button>
                        )}
                        {can('A9.4.void') && (
                            <Button size="sm" variant="outline" onClick={() => destroy(r.id)}>
                                <Trash2 className="h-4 w-4" />
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Service tariffs"
            description="Effective-dated prices for the service catalogue — a new tariff only resolves for billing after a second user approves it."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Service tariffs' }]}
            actions={can('A9.4.create') && (
                <Button size="sm" onClick={() => { setForm(EMPTY); setDialogOpen(true); }}>
                    <Plus className="h-4 w-4" /> New tariff
                </Button>
            )}
        >
            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Pending approval" value={pending.length} icon={CircleCheck} />
                <StatCard title="Approved" value={history.filter((r) => r.status === 'approved').length} icon={CircleCheck} />
            </div>

            <Section title={`Awaiting approval (${pending.length})`}
                description="Pending rows never resolve for charges — approve or remove them.">
                {pending.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nothing pending.</p>
                ) : (
                    <DataTable columns={columns} data={pending} pageSize={10} searchPlaceholder="Search service…" />
                )}
            </Section>

            <Section title={`Tariff history (${history.length})`} className="mt-6">
                {history.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No approved tariffs yet.</p>
                ) : (
                    <DataTable columns={columns} data={history} pageSize={15} searchPlaceholder="Search service…" />
                )}
            </Section>

            <Dialog open={dialogOpen} onOpenChange={(v) => !v && setDialogOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New service tariff</DialogTitle>
                        <DialogDescription>
                            Saves as pending — a different user must approve it before it resolves (M-6/Z-4).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Service" required className="sm:col-span-2">
                            <SearchableSelect value={form.service_item_id} placeholder="— service —"
                                onChange={(v) => setForm((f) => ({ ...f, service_item_id: v }))}
                                options={serviceOptions} />
                        </FormField>
                        <FormField label="Patient category" hint="Blank = default price for all patients">
                            <SearchableSelect value={form.patient_category_id} placeholder="— all —"
                                onChange={(v) => setForm((f) => ({ ...f, patient_category_id: v }))}
                                options={categoryOptions} />
                        </FormField>
                        <FormField label="Effective from" required>
                            <input type="date" value={form.effective_from} className={inputClass}
                                onChange={(e) => setForm((f) => ({ ...f, effective_from: e.target.value }))} />
                        </FormField>
                        <FormField label="Price" required className="sm:col-span-2">
                            <input type="number" step="any" min="0" value={form.price} className={inputClass}
                                onChange={(e) => setForm((f) => ({ ...f, price: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialogOpen(false)}>Cancel</Button>
                        <Button onClick={submit}
                            disabled={!form.service_item_id || !(parseFloat(form.price) >= 0) || !form.effective_from}>
                            Save pending
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
