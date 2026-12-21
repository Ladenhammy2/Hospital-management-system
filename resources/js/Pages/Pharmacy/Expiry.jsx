import { useState } from 'react';
import { router } from '@inertiajs/react';
import { CalendarClock, PackageX, Trash2 } from 'lucide-react';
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
import { formatDate, formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';
const EMPTY_WO = { quantity: '', adjustment_reason_id: '', approver_id: '', note: '' };

/** B8.7 — expiry alerts: batches expired (red), ≤30 days (amber),
 *  ≤90 days (watch). Expired/quarantined batches can be written off
 *  with a mandatory master reason (I-5) — flagged reasons still need
 *  the Z-4 approver stamp. */
export default function Expiry({ store, expired, thirty, ninety, adjustmentReasons, approverOptions }) {
    const { can } = usePermissions();
    const [wo, setWo] = useState(null); // {batch}
    const [woForm, setWoForm] = useState(EMPTY_WO);
    const woReason = adjustmentReasons.find((r) => r.id === woForm.adjustment_reason_id);

    const submitWo = () => router.post(url(`pharmacy/batches/${wo.id}/write-off`), {
        ...woForm,
        adjustment_reason_id: woForm.adjustment_reason_id || null,
        approver_id: woForm.approver_id || null,
        note: woForm.note || null,
    }, { preserveScroll: true, onSuccess: () => { setWo(null); setWoForm(EMPTY_WO); } });

    const makeColumns = (tone) => [
        {
            accessorKey: 'drug', header: 'Drug',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'batch_no', header: 'Batch',
            cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span>,
        },
        {
            accessorKey: 'qty', header: 'Qty at risk',
            cell: ({ getValue }) => <span className="font-semibold">{formatNumber(getValue())}</span>,
        },
        {
            accessorKey: 'expires_at', header: 'Expires',
            cell: ({ row }) => (
                <span className={cn('text-sm', tone === 'red' && 'font-medium text-red-700')}>
                    {formatDate(row.original.expires_at)}
                    {row.original.days_left !== null && !row.original.expired && (
                        <span className="ml-1 text-xs text-muted-foreground">({row.original.days_left}d)</span>
                    )}
                </span>
            ),
        },
        {
            accessorKey: 'quarantined', header: 'Hold',
            cell: ({ row }) => row.original.quarantined
                ? <Badge variant="destructive">Q</Badge>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => can('B8.7.edit') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline"
                        onClick={() => { setWo(row.original); setWoForm({ ...EMPTY_WO, quantity: row.original.qty }); }}>
                        <Trash2 className="h-4 w-4" /> Write off
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Drug expiry alerts"
            description={`${store.name} — expired batches can't issue (I-2); write them off with a reason.`}
            breadcrumbs={[{ label: 'Pharmacy' }, { label: 'Expiry' }]}
        >
            <div className="mb-4 grid grid-cols-3 gap-4">
                <StatCard title="Expired" value={expired.length} icon={PackageX} />
                <StatCard title="≤ 30 days" value={thirty.length} icon={CalendarClock} />
                <StatCard title="31–90 days" value={ninety.length} icon={CalendarClock} />
            </div>

            <Section title={`Expired (${expired.length})`}
                description="Already unservable — issue attempts are rejected server-side; write off to clear.">
                {expired.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nothing expired.</p>
                ) : (
                    <DataTable columns={makeColumns('red')} data={expired} pageSize={10} searchPlaceholder="Search…" />
                )}
            </Section>

            <Section title={`Expiring within 30 days (${thirty.length})`} className="mt-6">
                {thirty.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nothing in the 30-day window.</p>
                ) : (
                    <DataTable columns={makeColumns('amber')} data={thirty} pageSize={10} searchPlaceholder="Search…" />
                )}
            </Section>

            <Section title={`Expiring within 90 days (${ninety.length})`} className="mt-6">
                {ninety.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nothing in the 31–90-day window.</p>
                ) : (
                    <DataTable columns={makeColumns('amber')} data={ninety} pageSize={10} searchPlaceholder="Search…" />
                )}
            </Section>

            <Dialog open={!!wo} onOpenChange={(v) => !v && setWo(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Write off — {wo?.drug}</DialogTitle>
                        <DialogDescription>
                            Batch {wo?.batch_no} · posts a negative movement against the batch.
                            The reason is mandatory (I-5); flagged reasons need an approver (Z-4).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label={`Quantity (max ${wo ? formatNumber(wo.qty) : 0})`} required>
                            <input type="number" step="any" min="0" max={wo?.qty} value={woForm.quantity}
                                className={inputClass}
                                onChange={(e) => setWoForm((f) => ({ ...f, quantity: e.target.value }))} />
                        </FormField>
                        <FormField label="Reason" required>
                            <SearchableSelect value={woForm.adjustment_reason_id} placeholder="— reason —"
                                onChange={(v) => setWoForm((f) => ({ ...f, adjustment_reason_id: v }))}
                                options={adjustmentReasons.map((r) => ({
                                    value: r.id,
                                    label: `${r.name}${r.requires_approval ? ' (needs approver)' : ''}`,
                                }))} />
                        </FormField>
                        {woReason?.requires_approval && (
                            <FormField label="Approver" required className="sm:col-span-2"
                                hint="Z-4 — a different user must approve this reason">
                                <SearchableSelect value={woForm.approver_id} placeholder="— approver —"
                                    onChange={(v) => setWoForm((f) => ({ ...f, approver_id: v }))}
                                    options={approverOptions.map((u) => ({ value: u.id, label: u.name }))} />
                            </FormField>
                        )}
                        <FormField label="Note" className="sm:col-span-2">
                            <input value={woForm.note} maxLength={300} className={inputClass}
                                onChange={(e) => setWoForm((f) => ({ ...f, note: e.target.value }))} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setWo(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={submitWo}
                            disabled={!(parseFloat(woForm.quantity) > 0) || !woForm.adjustment_reason_id
                                || (woReason?.requires_approval && !woForm.approver_id)}>
                            Write off
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
