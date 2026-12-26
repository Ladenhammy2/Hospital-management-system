import { router, useForm } from '@inertiajs/react';
import { ArrowDownToLine, Building2, CalendarDays, Layers, Activity, Send } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Alert } from '@/src/components/ui/feedback';
import { Button } from '@/src/components/ui/buttons';
import { Checkbox, Input, MonthPicker } from '@/src/components/ui/inputs';
import { FormField } from '@/src/components/ui/forms';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { usePermissions } from '@/src/hooks/use-permissions';
import { useState } from 'react';
import { formatNumber } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const cell = (v) => <span className="text-xs">{v ?? '—'}</span>;
const num = (v) => <span className="text-xs">{formatNumber(v)}</span>;

/** B14.10 — MoH / DHIS2 export: the monthly aggregate dataValueSet.
 *  Every identifier is a CODE (idScheme=CODE) — ministry-instance
 *  UIDs map through config/dhis2.php. Morbidity cells reuse B14.2's
 *  case definition (encounter × code); zero cells are suppressed
 *  unless dhis2.emit_zeros is on. */
export default function Dhis2({ filters, dataset, outbound, pushes }) {
    const { can } = usePermissions();
    const [format, setFormat] = useState('csv');
    const m = dataset.meta;
    const canExport = can('B14.10.export');

    const outboundForm = useForm({
        enabled: outbound?.enabled ?? false,
        endpoint_url: outbound?.endpoint_url ?? '',
        api_token: '',
    });
    const saveOutbound = () => outboundForm.put(url('reports/dhis2-outbound'), { preserveScroll: true });
    const push = () => router.post(url('reports/dhis2-push'), { month: dataset.month }, { preserveScroll: true });

    const applyMonth = (month) =>
        router.get(url('reports/dhis2'), month ? { month } : {}, { preserveState: true });

    const exportHref = `${url('reports/dhis2-export')}?month=${dataset.month}&format=${format}`;

    const valueColumns = [
        { accessorKey: 'section', header: 'Section', cell: ({ getValue }) =>
            <Badge variant={getValue() === 'morbidity' ? 'default' : 'secondary'}>{getValue()}</Badge> },
        { accessorKey: 'label', header: 'Item', cell: ({ getValue }) => <span className="text-xs font-medium">{getValue()}</span> },
        { accessorKey: 'dataElement', header: 'dataElement', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'categoryOptionCombo', header: 'categoryOptionCombo', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue()}</span> },
        { accessorKey: 'cell', header: 'Band · Sex', cell: ({ getValue }) => cell(getValue()) },
        { accessorKey: 'value', header: 'Value', cell: ({ getValue }) => num(getValue()) },
    ];

    return (
        <AppLayout title="MoH / DHIS2 export">
            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap items-end gap-2">
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Reporting month</label>
                        <MonthPicker value={filters.month} onChange={applyMonth} className="w-44" />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-medium text-muted-foreground">Format</label>
                        <SearchableSelect
                            value={format}
                            onChange={setFormat}
                            options={[
                                { value: 'csv', label: 'CSV (import-export app)' },
                                { value: 'json', label: 'JSON (dataValueSets API)' },
                            ]}
                            className="w-56"
                        />
                    </div>
                </div>
                {canExport && (
                    <Button size="sm" variant="outline" asChild>
                        <a href={exportHref}>
                            <ArrowDownToLine className="h-4 w-4" /> Export {format.toUpperCase()}
                        </a>
                    </Button>
                )}
            </div>

            {dataset.partial && (
                <Alert variant="warning" title="Month still in progress" className="mb-4">
                    This reporting month has not ended — the export covers data recorded through today only.
                </Alert>
            )}
            {dataset.orgUnitSource === 'branch' && (
                <Alert variant="info" title="orgUnit fell back to the branch code" className="mb-4">
                    No <span className="font-mono">moh_code</span> is mapped on this facility's location — the export
                    used <span className="font-mono">{dataset.orgUnit}</span>. Map the DHIS2 facility code on the
                    location (A4.11) or set <span className="font-mono">DHIS2_ORG_UNIT</span> before uploading.
                </Alert>
            )}

            <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard title="Period" value={dataset.period} icon={CalendarDays}
                    hint={`Dataset ${dataset.dataSet}`} />
                <StatCard title="orgUnit" value={dataset.orgUnit} icon={Building2}
                    hint={`resolved from ${dataset.orgUnitSource}`} />
                <StatCard title="Data values" value={formatNumber(m.values)} icon={Layers}
                    hint={`${formatNumber(m.elements)} dataElements`} />
                <StatCard title="Diseases reported" value={formatNumber(m.diseases)} icon={Activity}
                    hint={`${formatNumber(m.morbidity_values)} morbidity cells · ${formatNumber(m.indicator_values)} indicators`} />
            </div>

            <Section title="Data values preview" description={`${formatNumber(m.values)} values for ${dataset.period} — the exact payload the export writes`}>
                <DataTable
                    columns={valueColumns}
                    data={dataset.dataValues}
                    globalFilterPlaceholder="Search elements, diseases…"
                />
            </Section>

            {/* V-13 — the live push: endpoint + token config, then a
                POST of this exact payload to /api/dataValueSets. Every
                attempt lands in the trail below with the import summary. */}
            {canExport && (
                <Section title="Push to DHIS2" className="mt-6"
                    description="Posts the dataValueSet JSON to {endpoint}/api/dataValueSets with an ApiToken header. The token is write-only."
                    actions={outbound?.enabled && (
                        <Button size="sm" onClick={push}>
                            <Send className="h-4 w-4" /> Push {dataset.month} now
                        </Button>
                    )}>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                        <FormField label="DHIS2 instance URL" error={outboundForm.errors.endpoint_url}
                            description="e.g. https://dhis2.moh.example — /api/dataValueSets is appended.">
                            <Input value={outboundForm.data.endpoint_url} maxLength={255}
                                placeholder="https://dhis2.example"
                                onChange={(e) => outboundForm.setData('endpoint_url', e.target.value)} />
                        </FormField>
                        <FormField label="API token" error={outboundForm.errors.api_token}
                            description={outbound?.api_token_set ? 'A token is stored — leave blank to keep it.' : 'Personal access token from the DHIS2 user profile.'}>
                            <Input type="password" value={outboundForm.data.api_token} maxLength={255}
                                placeholder={outbound?.api_token_set ? '••••••••' : 'd2pat_…'}
                                onChange={(e) => outboundForm.setData('api_token', e.target.value)} />
                        </FormField>
                        <div className="flex items-end justify-between gap-3 pb-1">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={outboundForm.data.enabled}
                                    onChange={(e) => outboundForm.setData('enabled', e.target.checked)} />
                                Outbound enabled
                                {outbound?.enabled && <Badge variant="success">live</Badge>}
                            </label>
                            <Button size="sm" variant="outline" onClick={saveOutbound}
                                disabled={outboundForm.processing}>Save</Button>
                        </div>
                    </div>
                    {(pushes ?? []).length > 0 && (
                        <div className="mt-4 overflow-hidden rounded-md border">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b bg-muted/50 text-left text-xs text-muted-foreground">
                                        <th className="px-3 py-2 font-medium">Period</th>
                                        <th className="px-3 py-2 font-medium">Values</th>
                                        <th className="px-3 py-2 font-medium">Status</th>
                                        <th className="px-3 py-2 font-medium">Pushed</th>
                                        <th className="px-3 py-2 font-medium">By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {pushes.map((p) => (
                                        <tr key={p.id} className="border-b last:border-0">
                                            <td className="px-3 py-2 font-mono text-xs">{p.period}</td>
                                            <td className="px-3 py-2 text-xs">{formatNumber(p.datavalues)}</td>
                                            <td className="px-3 py-2">
                                                <Badge variant={p.status === 'sent' ? 'success' : 'destructive'}
                                                    title={p.error ?? undefined}>{p.status}</Badge>
                                            </td>
                                            <td className="px-3 py-2 text-xs text-muted-foreground">{p.pushed_at ?? '—'}</td>
                                            <td className="px-3 py-2 text-xs">{p.pushed_by ?? '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Section>
            )}

            <p className="mt-4 text-xs text-muted-foreground">
                Exported under <span className="font-mono">idScheme=CODE</span> — configure element and combo
                mappings in <span className="font-mono">config/dhis2.php</span>. Zero-value cells are omitted
                (absent ≠ reported-zero); set <span className="font-mono">dhis2.emit_zeros</span> to emit them.
                Uncoded free-text diagnoses cannot map to a dataElement — reconcile them in the B14.2 morbidity
                report first.
            </p>
        </AppLayout>
    );
}
