import { useForm } from '@inertiajs/react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { StatCard } from '@/src/components/data-display/stat-card';
import { DataTable } from '@/src/components/data-display/data-table';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatCurrency } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

/** A9.22 — payment gateway settings (V-13). Initiation rides this
 *  config; the provider's answer lands on /api/payments/callback
 *  under a `payment`-scope integration key — this page never sees a
 *  callback secret. The API key is write-only (blank keeps the
 *  stored one). `method` is the Payment method a paid callback
 *  settles as — cash can never come back from a provider. */
export default function PaymentGateway({ config, providerOptions, methodOptions, stats, requests }) {
    const { can } = usePermissions();
    const canEdit = can('A9.22.edit');

    const form = useForm({
        enabled: config.enabled,
        provider: config.provider,
        method: config.method ?? 'mobile',
        api_key: '',
        endpoint_url: config.endpoint_url ?? '',
    });

    const submit = () => form.put(url('settings/payment-gateway'), { preserveScroll: true });

    const requestColumns = [
        { accessorKey: 'ref', header: 'Reference', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'invoice', header: 'Invoice', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'amount', header: 'Amount', cell: ({ getValue }) => <span className="text-xs">{formatCurrency(getValue())}</span> },
        { accessorKey: 'method', header: 'Method', cell: ({ getValue }) => <span className="text-xs">{getValue()}</span> },
        { accessorKey: 'status', header: 'Status', cell: ({ row }) => (
            <Badge variant={row.original.status === 'paid' ? 'success' : row.original.status === 'failed' ? 'destructive' : 'secondary'}
                title={row.original.error ?? undefined}>{row.original.status}</Badge>
        ) },
        { accessorKey: 'initiated_at', header: 'Initiated', cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span> },
        { accessorKey: 'initiated_by', header: 'By', cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span> },
    ];

    return (
        <AppLayout
            title="Payment Gateway"
            description="A9.22 — provider credentials for outbound payment requests; callbacks settle through the cashier path."
        >
            <div className="mb-6 grid grid-cols-3 gap-4">
                <StatCard title="Awaiting callback" value={stats.initiated} />
                <StatCard title="Settled" value={stats.paid} />
                <StatCard title="Failed" value={stats.failed} />
            </div>

            <Section title="Gateway" description="Disabled refuses new requests at the invoice — open ones still settle.">
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <FormField label="Provider" required error={form.errors.provider}
                        description={providerOptions.find((p) => p.value === form.data.provider)?.hint}>
                        <SearchableSelect value={form.data.provider}
                            onChange={(v) => form.setData('provider', v)}
                            options={providerOptions} disabled={!canEdit} />
                    </FormField>
                    <FormField label="Settles as" required error={form.errors.method}
                        description="The payment method recorded when the callback settles — cash is not a valid channel answer.">
                        <SearchableSelect value={form.data.method}
                            onChange={(v) => form.setData('method', v)}
                            options={methodOptions} disabled={!canEdit} />
                    </FormField>
                    <FormField label="API key" error={form.errors.api_key}
                        description={config.api_key_set ? 'A key is stored — leave blank to keep it.' : 'Not set yet.'}>
                        <Input type="password" value={form.data.api_key} maxLength={255}
                            disabled={!canEdit} placeholder={config.api_key_set ? '••••••••' : 'API key'}
                            onChange={(e) => form.setData('api_key', e.target.value)} />
                    </FormField>
                    <FormField label="Endpoint URL" error={form.errors.endpoint_url}
                        description="generic_http only — POST {reference, invoice, amount, currency, phone} is sent here.">
                        <Input value={form.data.endpoint_url} maxLength={255} disabled={!canEdit}
                            placeholder="https://provider.example/request"
                            onChange={(e) => form.setData('endpoint_url', e.target.value)} />
                    </FormField>
                </div>
                <div className="mt-4 flex items-center justify-between">
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={form.data.enabled} disabled={!canEdit}
                            onChange={(e) => form.setData('enabled', e.target.checked)} />
                        Gateway enabled — invoices can raise payment requests
                        {config.enabled && <Badge variant="success" className="ml-2">live</Badge>}
                    </label>
                    {canEdit && (
                        <Button onClick={submit} disabled={form.processing}>Save</Button>
                    )}
                </div>
            </Section>

            <Section title="Recent requests" className="mt-6"
                description="The last outbound requests — initiated rows are awaiting the provider's callback.">
                <DataTable columns={requestColumns} data={requests}
                    emptyTitle="No payment requests yet"
                    emptyDescription="Requests raised on the Payments page appear here." />
            </Section>
        </AppLayout>
    );
}
