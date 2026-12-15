import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { formatDateTime } from '@/src/lib/formatters';

const ACTION_VARIANT = {
    create: 'success',
    update: 'secondary',
    delete: 'destructive',
    void: 'destructive',
    reverse: 'destructive',
    approve: 'success',
    denied: 'warning',
    login: 'outline',
    read: 'outline',
    print: 'outline',
    export: 'outline',
};

function ValueDiff({ label, values }) {
    if (!values || !Object.keys(values).length) return null;
    return (
        <details className="group">
            <summary className="cursor-pointer text-xs text-[#0d6b58] hover:underline">
                {label}
            </summary>
            <pre className="mt-1 max-h-40 max-w-sm overflow-auto rounded bg-gray-50 p-2 text-[11px] leading-4">
                {JSON.stringify(values, null, 2)}
            </pre>
        </details>
    );
}

/** A1.7 — read-only audit trail; append-only, hash-chained server-side. */
export default function Trail({ entries }) {
    const columns = [
        {
            accessorKey: 'at',
            header: 'Date & time',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : '—'),
        },
        {
            accessorKey: 'user',
            header: 'User',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.user}</div>
                    {row.original.facility && (
                        <div className="text-xs text-muted-foreground">{row.original.facility}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'module',
            header: 'Module / page',
            cell: ({ row }) => (
                <span className="text-xs">
                    {row.original.module}
                    {row.original.page_key && (
                        <span className="text-muted-foreground"> · {row.original.page_key}</span>
                    )}
                </span>
            ),
        },
        {
            accessorKey: 'action',
            header: 'Action',
            cell: ({ getValue }) => (
                <Badge variant={ACTION_VARIANT[getValue()] ?? 'outline'}>{getValue()}</Badge>
            ),
        },
        { accessorKey: 'record', header: 'Record', cell: ({ getValue }) => getValue() ?? '—' },
        {
            id: 'changes',
            header: 'Values',
            enableSorting: false,
            cell: ({ row }) => (
                <div className="space-y-1">
                    <ValueDiff label="old" values={row.original.old_values} />
                    <ValueDiff label="new" values={row.original.new_values} />
                </div>
            ),
        },
        {
            accessorKey: 'reason',
            header: 'Reason',
            cell: ({ getValue }) => getValue() ?? '—',
        },
        { accessorKey: 'ip', header: 'IP' },
    ];

    return (
        <AppLayout
            title="Audit Trail"
            description="Read-only history of who did what and when — hash-chained, tamper-evident."
            actions={
                <Button
                    variant="outline"
                    onClick={() => router.post(route('audit-trail.verify'), {}, { preserveScroll: true })}
                >
                    <ShieldCheck className="h-4 w-4" /> Verify integrity
                </Button>
            }
        >
            <DataTable
                columns={columns}
                data={entries}
                searchPlaceholder="Search user, action, record…"
                emptyTitle="No audit entries"
            />
        </AppLayout>
    );
}
