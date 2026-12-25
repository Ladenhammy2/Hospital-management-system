import { useForm } from '@inertiajs/react';
import { Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { FormField } from '@/src/components/ui/forms';
import { Checkbox, Input } from '@/src/components/ui/inputs';
import { StatCard } from '@/src/components/data-display/stat-card';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** A10.4 — SMS gateway settings. Provider is a fixed vocabulary; the
 *  api key is write-only (blank keeps the stored one). Send-now runs
 *  the same dispatch the scheduler runs every 15 minutes. */
export default function SmsGateway({ config, providerOptions, stats }) {
    const { can } = usePermissions();
    const canEdit = can('A10.4.edit');

    const form = useForm({
        enabled: config.enabled,
        provider: config.provider,
        sender_id: config.sender_id ?? '',
        api_key: '',
        endpoint_url: config.endpoint_url ?? '',
    });

    const submit = () => form.put(url('settings/sms-gateway'), { preserveScroll: true });
    const flush = () => form.transform(() => ({}))
        .post(url('settings/sms-gateway/flush'), { preserveScroll: true });

    return (
        <AppLayout
            title="SMS Gateway"
            description="A10.4 — provider credentials for outgoing messages; appointment reminders queue through it."
        >
            <div className="mb-6 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Pending" value={stats.pending} />
                <StatCard title="Sent" value={stats.sent} />
                <StatCard title="Failed" value={stats.failed} />
                <StatCard title="Skipped" value={stats.skipped} />
            </div>

            <Section title="Gateway" description="Disabled leaves queued rows pending — nothing is silently dropped."
                actions={canEdit && stats.pending > 0 && (
                    <Button size="sm" variant="outline" onClick={flush} disabled={form.processing}>
                        <Send className="h-4 w-4" /> Send due now
                    </Button>
                )}>
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <FormField label="Provider" required error={form.errors.provider}
                        description={providerOptions.find((p) => p.value === form.data.provider)?.hint}>
                        <SearchableSelect value={form.data.provider}
                            onChange={(v) => form.setData('provider', v)}
                            options={providerOptions} disabled={!canEdit} />
                    </FormField>
                    <FormField label="Sender ID" error={form.errors.sender_id}
                        description="Shown as the sender (name or number, max 20 chars).">
                        <Input value={form.data.sender_id} maxLength={20} disabled={!canEdit}
                            onChange={(e) => form.setData('sender_id', e.target.value)} />
                    </FormField>
                    <FormField label="API key" error={form.errors.api_key}
                        description={config.api_key_set ? 'A key is stored — leave blank to keep it.' : 'Not set yet.'}>
                        <Input type="password" value={form.data.api_key} maxLength={255}
                            disabled={!canEdit} placeholder={config.api_key_set ? '••••••••' : 'API key'}
                            onChange={(e) => form.setData('api_key', e.target.value)} />
                    </FormField>
                    <FormField label="Endpoint URL" error={form.errors.endpoint_url}
                        description="generic_http only — POST {to, from, body} JSON is sent here.">
                        <Input value={form.data.endpoint_url} maxLength={255} disabled={!canEdit}
                            placeholder="https://provider.example/sms"
                            onChange={(e) => form.setData('endpoint_url', e.target.value)} />
                    </FormField>
                </div>
                <div className="mt-4 flex items-center justify-between">
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={form.data.enabled} disabled={!canEdit}
                            onChange={(e) => form.setData('enabled', e.target.checked)} />
                        Gateway enabled — due reminders dispatch to the provider
                        {config.enabled && <Badge variant="success" className="ml-2">live</Badge>}
                    </label>
                    {canEdit && (
                        <Button onClick={submit} disabled={form.processing}>Save</Button>
                    )}
                </div>
            </Section>
        </AppLayout>
    );
}
