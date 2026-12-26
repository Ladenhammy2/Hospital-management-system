import { useState } from 'react';
import { useForm, router } from '@inertiajs/react';
import { Ban, Copy, KeyRound, Plus, RefreshCw, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { DatePicker, Input } from '@/src/components/ui/inputs';
import { StatCard } from '@/src/components/data-display/stat-card';
import { DataTable } from '@/src/components/data-display/data-table';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { usePermissions } from '@/src/hooks/use-permissions';
import { useNotifications } from '@/src/hooks/use-notifications';
import { url } from '@/src/lib/url';

const EMPTY = { name: '', scope: 'lab_analyzer', branch_id: null, expires_at: null };

const stateVariant = { active: 'success', expired: 'warning', revoked: 'destructive' };
const stateOf = (k) => (k.revoked ? 'revoked' : k.expired ? 'expired' : 'active');

/** B16.3 — the integration-key registry (A-10): one row per machine
 *  credential, least-privilege scope. Mint/rotate reveal the plaintext
 *  ONCE in the reveal dialog — the server only keeps the hash, so a
 *  lost token means rotate, not recovery. §3.2: own/department data
 *  scopes manage only their own facility's keys. */
export default function IntegrationKeys({ rows, scopeOptions, branchOptions, scopeCeiling, stats, minted }) {
    const { can } = usePermissions();
    const notify = useNotifications();
    const canMint = can('B16.3.create');
    const canRotate = can('B16.3.edit');
    const canRevoke = can('B16.3.void');

    const [mintOpen, setMintOpen] = useState(false);
    const [revokeTarget, setRevokeTarget] = useState(null);
    const [reveal, setReveal] = useState(null);

    const form = useForm({ ...EMPTY });
    const submitMint = () => form.post(url('settings/integration-keys'), {
        preserveScroll: true,
        onSuccess: (page) => {
            const m = page.props.minted;
            if (m) { setReveal(m); setMintOpen(false); form.reset(); }
        },
    });

    const rotate = (k) => router.post(url(`settings/integration-keys/${k.id}/rotate`), {}, {
        preserveScroll: true,
        onSuccess: (page) => {
            const m = page.props.minted;
            if (m) setReveal(m);
        },
    });

    const revoke = () => router.post(url(`settings/integration-keys/${revokeTarget.id}/revoke`), {}, {
        preserveScroll: true, onSuccess: () => setRevokeTarget(null),
    });

    const copy = (text) => navigator.clipboard?.writeText(text)
        .then(() => notify.success('Token copied to the clipboard.'));

    const columns = [
        { accessorKey: 'name', header: 'Name', cell: ({ getValue }) => <span className="text-sm font-medium">{getValue()}</span> },
        { accessorKey: 'scope', header: 'Scope', cell: ({ getValue }) => <Badge variant="secondary" className="font-mono text-xs">{getValue()}</Badge> },
        { accessorKey: 'hint', header: 'Token', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}…</span> },
        { accessorKey: 'branch', header: 'Facility', cell: ({ row }) => <span className="text-xs">{row.original.branch}{row.original.branch_code ? ` (${row.original.branch_code})` : ''}</span> },
        { accessorKey: 'last_used_at', header: 'Last used', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? 'never'}</span> },
        { accessorKey: 'expires_at', header: 'Expires', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
        { id: 'state', header: 'State', cell: ({ row }) => <Badge variant={stateVariant[stateOf(row.original)]}>{stateOf(row.original)}</Badge> },
        {
            id: 'actions', header: '', cell: ({ row }) => (
                <div className="flex justify-end gap-1">
                    {canRotate && row.original.active && (
                        <Button size="sm" variant="ghost" title="Rotate — revoke this key and mint its successor"
                            onClick={() => rotate(row.original)}>
                            <RefreshCw className="h-4 w-4" />
                        </Button>
                    )}
                    {canRevoke && row.original.active && (
                        <Button size="sm" variant="ghost" title="Revoke — the endpoint gets 401 immediately"
                            onClick={() => setRevokeTarget(row.original)}>
                            <Ban className="h-4 w-4" />
                        </Button>
                    )}
                </div>
            )
        },
    ];

    return (
        <AppLayout
            title="Integration keys"
            description="B16.3 — A-10 machine credentials for analyzers, PACS and payment callbacks. Tokens are shown once at mint/rotate."
            breadcrumbs={[{ label: 'Settings' }, { label: 'Integration keys' }]}
        >
            <div className="mb-6 grid grid-cols-3 gap-4">
                <StatCard title="Active keys" value={stats.active} icon={KeyRound} />
                <StatCard title="Never used" value={stats.idle} icon={TriangleAlert}
                    hint="Minted but no call yet" />
                <StatCard title="Revoked / expired" value={stats.dead} icon={Ban} />
            </div>

            <Section title="Key registry" count={rows.length}
                description={scopeCeiling === 'branch'
                    ? 'Your data scope limits this register to your own facility.'
                    : 'All facilities in this company.'}
                actions={canMint && (
                    <Button size="sm" onClick={() => { form.setData({ ...EMPTY }); form.clearErrors(); setMintOpen(true); }}>
                        <Plus className="h-4 w-4" /> Mint key
                    </Button>
                )}>
                <DataTable columns={columns} data={rows}
                    globalFilterPlaceholder="Search keys…"
                    emptyTitle="No integration keys"
                    emptyDescription="Mint a key to let a machine endpoint authenticate." />
            </Section>

            {/* Mint dialog — scope + facility pin; the token arrives via
                the reveal dialog, never in props or a toast. */}
            <Dialog open={mintOpen} onOpenChange={setMintOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Mint integration key</DialogTitle>
                        <DialogDescription>
                            The plaintext token is shown exactly once — store it immediately. Only its hash is kept.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Name" required error={form.errors.name}
                            hint="The machine this credential belongs to — e.g. cobas-6000, pacs-link, mpesa-callback.">
                            <Input value={form.data.name} maxLength={80}
                                onChange={(e) => form.setData('name', e.target.value)} />
                        </FormField>
                        <FormField label="Scope" required error={form.errors.scope}
                            hint="Least privilege — the key can only call its scope's endpoints (A-10).">
                            <SearchableSelect value={form.data.scope}
                                onChange={(v) => form.setData('scope', v)}
                                options={scopeOptions} />
                        </FormField>
                        <FormField label="Facility" required error={form.errors.branch_id}
                            hint="The tenant the key is pinned to — its calls act inside this facility only.">
                            <SearchableSelect value={form.data.branch_id}
                                onChange={(v) => form.setData('branch_id', v)}
                                options={branchOptions} />
                        </FormField>
                        <FormField label="Expires" error={form.errors.expires_at}
                            hint="Optional — a key past its date gets 401 like a revoked one.">
                            <DatePicker value={form.data.expires_at}
                                onChange={(d) => form.setData('expires_at', d)} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setMintOpen(false)}>Cancel</Button>
                        <Button onClick={submitMint} disabled={form.processing || !form.data.name || !form.data.branch_id}>
                            Mint key
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Revoke confirm — the kill switch for the endpoint. */}
            <Dialog open={!!revokeTarget} onOpenChange={() => setRevokeTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Revoke '{revokeTarget?.name}'?</DialogTitle>
                        <DialogDescription>
                            Its endpoint gets 401 on the next call. The row stays as the audit trail.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRevokeTarget(null)}>Cancel</Button>
                        <Button variant="destructive" onClick={revoke}>Revoke</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* One-time token reveal — the ONLY place plaintext appears. */}
            <Dialog open={!!reveal} onOpenChange={() => setReveal(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Key minted — store this token now</DialogTitle>
                        <DialogDescription>
                            Shown exactly once for '{reveal?.name}' ({reveal?.scope}). Only the hash is kept — a lost token means rotate.
                        </DialogDescription>
                    </DialogHeader>
                    <Alert variant="warning" title="Store it now">
                        After closing, the token cannot be recovered — the database holds only its SHA-256 hash.
                    </Alert>
                    <div className="flex items-center gap-2 rounded-md border bg-muted/50 p-3">
                        <code className="flex-1 break-all font-mono text-xs">{reveal?.token}</code>
                        <Button size="sm" variant="outline" onClick={() => copy(reveal?.token)}>
                            <Copy className="h-4 w-4" /> Copy
                        </Button>
                    </div>
                    <DialogFooter>
                        <Button onClick={() => setReveal(null)}>Done</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
