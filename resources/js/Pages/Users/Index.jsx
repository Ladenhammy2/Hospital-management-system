import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    Ban,
    Eye,
    Pencil,
    RotateCcw,
    ShieldCheck,
    Trash2,
    UserPlus,
} from 'lucide-react';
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
import { formatDateTime } from '@/src/lib/formatters';
import { cn } from '@/src/lib/utils';

const STATUS_VARIANT = {
    active: 'success',
    locked: 'warning',
    suspended: 'destructive',
    expired: 'secondary',
};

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

/** A1.1 — Users. Admin-managed login accounts (public registration is off). */
export default function Index({ users }) {
    const { auth } = usePage().props;
    const { can } = usePermissions();
    const me = auth?.user?.id;
    const isAdmin = (auth?.user?.roles ?? []).includes('administrator');
    const [deleting, setDeleting] = useState(null);

    const toggleStatus = (user) =>
        router.patch(route('users.status', user.id), {}, { preserveScroll: true });

    const restore = (user) =>
        router.patch(route('users.restore', user.id), {}, { preserveScroll: true });

    const destroy = () =>
        router.delete(route('users.destroy', deleting.id), {
            onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'name',
            header: 'Name',
            cell: ({ row }) => (
                <div className={cn(row.original.deleted_at && 'opacity-50')}>
                    <div className="font-medium">{row.original.name}</div>
                    <div className="text-xs text-muted-foreground">{row.original.email}</div>
                </div>
            ),
        },
        { accessorKey: 'username', header: 'Username' },
        {
            accessorKey: 'primary_role',
            header: 'Role',
            cell: ({ row }) => (
                <div className="flex flex-wrap items-center gap-1">
                    <Badge variant="secondary">{row.original.primary_role ?? '—'}</Badge>
                    {row.original.roles.map((r) => (
                        <Badge key={r} variant="outline">{r}</Badge>
                    ))}
                </div>
            ),
        },
        { accessorKey: 'branch', header: 'Branch', cell: ({ getValue }) => getValue() ?? '—' },
        {
            accessorKey: 'status',
            header: 'Status',
            cell: ({ row }) => (
                <div className="flex items-center gap-1.5">
                    {row.original.deleted_at ? (
                        <Badge variant="destructive">deleted</Badge>
                    ) : (
                        <Badge variant={STATUS_VARIANT[row.original.status] ?? 'outline'}>
                            {row.original.status}
                        </Badge>
                    )}
                    {row.original.locked && <Badge variant="warning">locked</Badge>}
                    {row.original.mfa_enabled && (
                        <ShieldCheck className="h-4 w-4 text-emerald-600" aria-label="MFA enabled" />
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'last_login_at',
            header: 'Last login',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : 'Never'),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => {
                const u = row.original;
                const isSelf = u.id === me;
                const protected_ = u.is_admin && !isAdmin;
                return (
                    <div className="flex items-center gap-1">
                        <ActionButton label="View" href={route('users.show', u.id)}>
                            <Eye className="h-4 w-4" />
                        </ActionButton>
                        {!u.deleted_at && !protected_ && can('A1.1.edit') && (
                            <ActionButton label="Edit" href={route('users.edit', u.id)}>
                                <Pencil className="h-4 w-4" />
                            </ActionButton>
                        )}
                        {!u.deleted_at && !protected_ && can('A1.1.edit') && !isSelf && (
                            u.status === 'active' ? (
                                <ActionButton label="Deactivate" destructive onClick={() => toggleStatus(u)}>
                                    <Ban className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Activate" onClick={() => toggleStatus(u)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            )
                        )}
                        {can('A1.1.void') && !isSelf && !protected_ && (
                            u.deleted_at ? (
                                <ActionButton label="Restore" onClick={() => restore(u)}>
                                    <RotateCcw className="h-4 w-4" />
                                </ActionButton>
                            ) : (
                                <ActionButton label="Delete" destructive onClick={() => setDeleting(u)}>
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
            title="Users"
            description="Manage login accounts, roles and access."
            actions={
                can('A1.1.create') && (
                    <Button asChild>
                        <Link href={route('users.create')}>
                            <UserPlus className="h-4 w-4" /> New user
                        </Link>
                    </Button>
                )
            }
        >
            <DataTable
                columns={columns}
                data={users}
                searchPlaceholder="Search users…"
                emptyTitle="No users found"
                emptyDescription="Create the first login account."
            />

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete {deleting?.name}?</DialogTitle>
                        <DialogDescription>
                            The account is soft-deleted: it can no longer sign in and disappears
                            from all lists, but the record is kept for audit history. You can
                            restore it later.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            Cancel
                        </Button>
                        <Button variant="destructive" onClick={destroy}>
                            Delete user
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
