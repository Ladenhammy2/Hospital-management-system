import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { KeyRound, Lock, Pencil, Plus, ShieldCheck, Trash2, Users } from 'lucide-react';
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
import { cn } from '@/src/lib/utils';

const SCOPE_VARIANT = {
    all: 'default',
    facility: 'secondary',
    department: 'warning',
    own: 'outline',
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

/** A1.2 — Roles. System-predefined roles are editable but undeletable. */
export default function Index({ roles }) {
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const isAdmin = (auth?.user?.roles ?? []).includes('administrator');
    const [deleting, setDeleting] = useState(null);

    const destroy = () =>
        router.delete(route('roles.destroy', deleting.id), {
            onFinish: () => setDeleting(null),
        });

    const columns = [
        {
            accessorKey: 'name',
            header: 'Role',
            cell: ({ row }) => (
                <div>
                    <div className="flex items-center gap-1.5 font-medium">
                        {row.original.name}
                        {row.original.is_system && (
                            <Badge variant="secondary" className="gap-1">
                                <ShieldCheck className="h-3 w-3" /> system
                            </Badge>
                        )}
                        {!row.original.active && <Badge variant="destructive">inactive</Badge>}
                    </div>
                    {row.original.description && (
                        <div className="text-xs text-muted-foreground">{row.original.description}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'data_scope',
            header: 'Data scope',
            cell: ({ getValue }) => (
                <Badge variant={SCOPE_VARIANT[getValue()] ?? 'outline'}>{getValue()}</Badge>
            ),
        },
        {
            accessorKey: 'requires_mfa',
            header: 'MFA',
            cell: ({ getValue }) => (getValue() ? <Badge variant="warning">required</Badge> : '—'),
        },
        {
            accessorKey: 'permissions_count',
            header: 'Pages granted',
        },
        {
            accessorKey: 'users_count',
            header: 'Users',
            cell: ({ getValue }) => (
                <span className="inline-flex items-center gap-1">
                    <Users className="h-3.5 w-3.5 text-muted-foreground" /> {getValue()}
                </span>
            ),
        },
        {
            id: 'actions',
            header: 'Actions',
            enableSorting: false,
            cell: ({ row }) => {
                const r = row.original;
                const deletable = !r.is_system && r.users_count === 0;
                const locked = r.is_system && !isAdmin;
                return (
                    <div className="flex items-center gap-1">
                        {locked ? (
                            <Tooltip delayDuration={0}>
                                <TooltipTrigger asChild>
                                    <span
                                        className="inline-flex h-8 w-8 cursor-not-allowed items-center justify-center rounded-md border border-input bg-gray-50 text-muted-foreground/50"
                                        aria-label="Administrator only"
                                    >
                                        <Lock className="h-4 w-4" />
                                    </span>
                                </TooltipTrigger>
                                <TooltipContent>Only an Administrator can modify system roles</TooltipContent>
                            </Tooltip>
                        ) : (
                            <>
                                {can('A1.3.view') && (
                                    <ActionButton label="Permissions" href={route('roles.permissions', r.id)}>
                                        <KeyRound className="h-4 w-4" />
                                    </ActionButton>
                                )}
                                {can('A1.2.edit') && (
                                    <ActionButton label="Edit" href={route('roles.edit', r.id)}>
                                        <Pencil className="h-4 w-4" />
                                    </ActionButton>
                                )}
                            </>
                        )}
                        {can('A1.2.void') && deletable && (
                            <ActionButton label="Delete" destructive onClick={() => setDeleting(r)}>
                                <Trash2 className="h-4 w-4" />
                            </ActionButton>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Roles"
            description="System-predefined and custom roles with their data scope."
            actions={
                can('A1.2.create') && (
                    <Button asChild>
                        <Link href={route('roles.create')}>
                            <Plus className="h-4 w-4" /> New role
                        </Link>
                    </Button>
                )
            }
        >
            <DataTable
                columns={columns}
                data={roles}
                searchPlaceholder="Search roles…"
                emptyTitle="No roles found"
            />

            <Dialog open={Boolean(deleting)} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete {deleting?.name}?</DialogTitle>
                        <DialogDescription>
                            The role and its permission matrix are permanently removed. This
                            cannot be undone.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={destroy}>Delete role</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
