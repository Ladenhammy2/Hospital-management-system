import { Link, usePage } from '@inertiajs/react';
import { Pencil, ShieldCheck } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime, formatDate } from '@/src/lib/formatters';

const STATUS_VARIANT = {
    active: 'success',
    locked: 'warning',
    suspended: 'destructive',
    expired: 'secondary',
};

function Detail({ label, children }) {
    return (
        <div>
            <dt className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm">{children ?? '—'}</dd>
        </div>
    );
}

/** A1.1 — read-only user detail. */
export default function Show({ user }) {
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const isAdmin = (auth?.user?.roles ?? []).includes('administrator');
    const canEdit = can('A1.1.edit') && (!user.is_admin || isAdmin);

    return (
        <AppLayout
            title={user.name}
            description="Account details and access."
            breadcrumbs={[{ label: 'Users', href: route('users.index') }]}
            actions={
                canEdit && (
                    <Button asChild>
                        <Link href={route('users.edit', user.id)}>
                            <Pencil className="h-4 w-4" /> Edit
                        </Link>
                    </Button>
                )
            }
        >
            <div className="max-w-3xl space-y-6">
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="text-sm font-semibold">Account</h2>
                        <div className="flex items-center gap-1.5">
                            <Badge variant={STATUS_VARIANT[user.status] ?? 'outline'}>{user.status}</Badge>
                            {user.locked && <Badge variant="warning">locked</Badge>}
                            {user.mfa_enabled && (
                                <Badge variant="secondary" className="gap-1">
                                    <ShieldCheck className="h-3 w-3" /> MFA on
                                </Badge>
                            )}
                        </div>
                    </div>
                    <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Detail label="Full name">{user.name}</Detail>
                        <Detail label="Username">{user.username}</Detail>
                        <Detail label="Email">{user.email}</Detail>
                        <Detail label="Phone">{user.phone}</Detail>
                        <Detail label="Valid from">{user.valid_from && formatDate(user.valid_from)}</Detail>
                        <Detail label="Valid to">{user.valid_to && formatDate(user.valid_to)}</Detail>
                    </dl>
                </section>

                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Access</h2>
                    <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Detail label="Primary role">
                            {user.primary_role}
                            {user.data_scope && (
                                <span className="ml-1.5 text-xs text-muted-foreground">({user.data_scope})</span>
                            )}
                        </Detail>
                        <Detail label="Home branch">{user.branch}</Detail>
                        <Detail label="Additional roles">
                            {user.roles.length ? (
                                <div className="flex flex-wrap gap-1">
                                    {user.roles.map((r) => <Badge key={r} variant="outline">{r}</Badge>)}
                                </div>
                            ) : '—'}
                        </Detail>
                        <Detail label="Facility access">
                            {user.facilities.length ? (
                                <div className="flex flex-wrap gap-1">
                                    {user.facilities.map((f) => <Badge key={f} variant="secondary">{f}</Badge>)}
                                </div>
                            ) : '—'}
                        </Detail>
                        <Detail label="Department access">
                            {user.departments.length ? (
                                <div className="flex flex-wrap gap-1">
                                    {user.departments.map((d) => <Badge key={d} variant="secondary">{d}</Badge>)}
                                </div>
                            ) : '—'}
                        </Detail>
                    </dl>
                </section>

                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <h2 className="mb-4 text-sm font-semibold">Security</h2>
                    <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Detail label="Last login">
                            {user.last_login_at ? formatDateTime(user.last_login_at) : 'Never'}
                        </Detail>
                        <Detail label="Last login IP">{user.last_login_ip}</Detail>
                        <Detail label="Password last changed">
                            {user.password_changed_at ? formatDateTime(user.password_changed_at) : '—'}
                        </Detail>
                        <Detail label="Must change password">{user.must_change_password ? 'Yes' : 'No'}</Detail>
                        <Detail label="Account created">{formatDateTime(user.created_at)}</Detail>
                    </dl>
                </section>
            </div>
        </AppLayout>
    );
}
