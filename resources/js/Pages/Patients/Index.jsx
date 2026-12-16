import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Ban, Eye, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/src/components/ui/tooltips';
import { usePermissions } from '@/src/hooks/use-permissions';
import { TAG_COLOURS } from '@/src/lib/constants';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

function ActionButton({ label, onClick, href, destructive, children }) {
    const cls = cn(
        'inline-flex h-8 w-8 items-center justify-center rounded-md border border-input bg-white text-muted-foreground shadow-sm transition-colors hover:bg-gray-50 hover:text-foreground',
        destructive && 'text-destructive hover:bg-destructive/10'
    );
    const control = href ? (
        <Link href={href} className={cls} aria-label={label}>{children}</Link>
    ) : (
        <button type="button" onClick={onClick} className={cls} aria-label={label}>{children}</button>
    );

    return (
        <Tooltip delayDuration={0}>
            <TooltipTrigger asChild>{control}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

/** B1.2 — patient list for the actor's facility. Result columns per
 *  spec: MRN, name, age, sex, phone, last visit, category, alerts.
 *  Row actions implement B1.3 (view/edit/deactivate/delete/restore). */
export default function Index({ rows }) {
    const { can } = usePermissions();
    const [deleting, setDeleting] = useState(null);

    const toggleStatus = (p) =>
        router.patch(url(`patients/${p.id}/status`), {}, { preserveScroll: true });

    const restore = (p) =>
        router.patch(url(`patients/${p.id}/restore`), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(url(`patients/${deleting.id}`), {
            preserveScroll: true,
            onFinish: () => setDeleting(null),
        });

    const columns = [
        { accessorKey: 'mrn', header: 'MRN' },
        {
            accessorKey: 'name',
            header: 'Name',
            cell: ({ row }) => (
                <div className={cn('flex items-center gap-2', row.original.deleted_at && 'opacity-50')}>
                    <span className="font-medium">{row.original.name}</span>
                    {row.original.deleted_at ? (
                        <Badge variant="destructive">deleted</Badge>
                    ) : (
                        <>
                            {row.original.unidentified && <Badge variant="warning">Unidentified</Badge>}
                            {row.original.status !== 'active' && (
                                <Badge variant="secondary">{row.original.status}</Badge>
                            )}
                        </>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'age',
            header: 'Age',
            cell: ({ row }) =>
                row.original.age != null ? (
                    <span>
                        {row.original.age} y
                        {row.original.dob_estimated && (
                            <span className="text-muted-foreground"> (est.)</span>
                        )}
                    </span>
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
        },
        { accessorKey: 'sex', header: 'Sex', cell: ({ getValue }) => getValue() ?? <span className="text-muted-foreground">—</span> },
        { accessorKey: 'phone', header: 'Phone' },
        {
            accessorKey: 'category',
            header: 'Category',
            cell: ({ row }) => (
                <span className="inline-flex items-center gap-1.5">
                    {row.original.colour && (
                        <span className={cn('h-2.5 w-2.5 rounded-full', TAG_COLOURS[row.original.colour] ?? 'bg-gray-300')} />
                    )}
                    {row.original.category ?? <span className="text-muted-foreground">—</span>}
                </span>
            ),
        },
        {
            accessorKey: 'last_visit',
            header: 'Last visit',
            cell: () => <span className="text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'registered_at',
            header: 'Registered',
            cell: ({ getValue }) => formatDateTime(getValue()),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => {
                const p = row.original;
                return (
                    <div className="flex items-center gap-1">
                        {can('B1.3.view') && (
                            <ActionButton label="View profile" href={url(`patients/${p.id}`)}>
                                <Eye className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {!p.deleted_at && can('B1.3.edit') && (
                            <ActionButton label="Edit demographics" href={url(`patients/${p.id}/edit`)}>
                                <Pencil className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {!p.deleted_at && can('B1.3.edit') && (
                            p.status === 'active' ? (
                                <ActionButton label="Deactivate" destructive onClick={() => toggleStatus(p)}>
                                    <Ban className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Reactivate" onClick={() => toggleStatus(p)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            )
                        )}
                        {can('B1.3.void') && (
                            p.deleted_at ? (
                                <ActionButton label="Restore" onClick={() => restore(p)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Delete" destructive onClick={() => setDeleting(p)}>
                                    <Trash2 className="h-4 w-4" />
                                </ActionButton>
                            )
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Patients"
            description="Patients registered at this facility. The MRN and name identify every record."
            breadcrumbs={[{ label: 'Patients' }]}
            actions={
                can('B1.1.view') ? (
                    <Button asChild size="sm">
                        <Link href={url('patients/new')}>
                            <Plus className="h-4 w-4" /> New patient
                        </Link>
                    </Button>
                ) : null
            }
        >
            <DataTable
                columns={columns}
                data={rows}
                searchPlaceholder="Search MRN, name or phone…"
            />

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete patient {deleting?.mrn}?</DialogTitle>
                        <DialogDescription>
                            “{deleting?.name}” will be soft-deleted: the record disappears from
                            operational lists but is kept for audit history and can be restored.
                            Records referenced by other documents can only be deactivated.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Delete patient</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
