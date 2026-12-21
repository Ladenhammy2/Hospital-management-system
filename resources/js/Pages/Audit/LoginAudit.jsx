import { router } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { DateRangePicker } from '@/src/components/ui/inputs';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const RESULT_VARIANT = {
    success: 'success',
    wrong_password: 'destructive',
    locked: 'warning',
    disabled: 'secondary',
    expired: 'secondary',
    mfa_pending: 'outline',
};

const RESULT_LABEL = {
    success: 'Success',
    wrong_password: 'Wrong password',
    locked: 'Locked',
    disabled: 'Disabled',
    expired: 'Expired',
    mfa_pending: 'MFA pending',
};

function shortenAgent(ua) {
    if (!ua) return '—';
    if (ua.length <= 60) return ua;
    return ua.slice(0, 60) + '…';
}

/** A1.5 — read-only login/session log. Rows are immutable server-side. */
export default function LoginAudit({ entries, filters }) {
    const columns = [
        {
            accessorKey: 'username',
            header: 'User',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.username}</div>
                    {row.original.user && row.original.user !== row.original.username && (
                        <div className="text-xs text-muted-foreground">{row.original.user}</div>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'login_at',
            header: 'Login time',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : '—'),
        },
        {
            accessorKey: 'logout_at',
            header: 'Logout time',
            cell: ({ getValue }) => (getValue() ? formatDateTime(getValue()) : '—'),
        },
        {
            accessorKey: 'duration_minutes',
            header: 'Duration',
            cell: ({ row }) =>
                row.original.duration_minutes !== null
                    ? `${row.original.duration_minutes} min`
                    : row.original.logout_at ? '—' : 'active/timeout',
        },
        { accessorKey: 'ip', header: 'IP address' },
        {
            accessorKey: 'device',
            header: 'Device / browser',
            cell: ({ getValue }) => (
                <span className="text-xs text-muted-foreground" title={getValue() ?? ''}>
                    {shortenAgent(getValue())}
                </span>
            ),
        },
        {
            accessorKey: 'result',
            header: 'Result',
            cell: ({ getValue }) => (
                <Badge variant={RESULT_VARIANT[getValue()] ?? 'outline'}>
                    {RESULT_LABEL[getValue()] ?? getValue()}
                </Badge>
            ),
        },
    ];

    return (
        <AppLayout
            title="Login Audit"
            description="Read-only record of every login attempt and session."
        >
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <DateRangePicker className="w-72" value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                    onChange={(r) => router.get(url('login-audit'), {
                        from: r.from || undefined, to: r.to || undefined,
                    }, { preserveState: true, preserveScroll: true })} />
            </div>
            <DataTable
                columns={columns}
                data={entries}
                searchPlaceholder="Search user, IP, device…"
                emptyTitle="No login events"
            />
        </AppLayout>
    );
}
