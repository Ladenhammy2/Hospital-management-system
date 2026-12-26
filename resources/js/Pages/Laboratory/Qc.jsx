import { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    Ban,
    FlaskConical,
    Plus,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs/dialog';
import { FormField } from '@/src/components/ui/forms';
import { DateRangePicker, Input } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';




const EMPTY = {
    lab_test_id: '', lab_test_parameter_id: '', control_level: '',
    expected_low: '', expected_high: '', observed_value: '',
    verdict: '', analyzer_id: '', instrument_name: '', notes: '',
};


/** B6.9 — the QC control-run log. Each row is level + expected band
 *  + observed; when the band is numeric the server decides pass/fail
 *  (the "verdict" select only matters for non-numeric reads). Wrong
 *  entries are voided with a reason — never edited (D-7). */
export default function Qc({ records, stats, testOptions, parameterOptions, analyzerOptions = [], filters }) {
        const { can } = usePermissions();



    const [recordOpen, setRecordOpen] = useState(false);
    const [form, setForm] = useState(EMPTY);
    const [voidTarget, setVoidTarget] = useState(null);
    const [voidReason, setVoidReason] = useState('');

    // The register bounds by performed-on date; unset = latest 200.
    const apply = (over = {}) => router.get(url('laboratory/qc'), {
        from: 'from' in over ? (over.from || undefined) : (filters?.from || undefined),
        to: 'to' in over ? (over.to || undefined) : (filters?.to || undefined),
    }, { preserveState: true, preserveScroll: true });

    const ranged = Boolean(filters?.from || filters?.to);
    const rangeLabel = filters?.from === filters?.to
        ? formatDate(filters?.from)
        : `${formatDate(filters?.from)} → ${formatDate(filters?.to)}`;

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target?.value ?? e }));

    const submitRecord = () => router.post(url('laboratory/qc'), {
        ...form,
        lab_test_id: form.lab_test_id || null,
        lab_test_parameter_id: form.lab_test_parameter_id || null,
        analyzer_id: form.analyzer_id || null,
        expected_low: form.expected_low !== '' ? form.expected_low : null,
        expected_high: form.expected_high !== '' ? form.expected_high : null,
        passed: form.verdict === '' ? null : form.verdict === 'pass',
    }, { preserveScroll: true, onSuccess: () => { setRecordOpen(false); setForm(EMPTY); } });

    const submitVoid = () => router.post(
        url(`laboratory/qc/${voidTarget.id}/void`), { reason: voidReason }, {
            preserveScroll: true,
            onSuccess: () => { setVoidTarget(null); setVoidReason(''); },
        });

    const columns = [
        {
            accessorKey: 'performed_at',
            header: 'Performed',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue()}</span>,
        },
        {
            accessorKey: 'test',
            header: 'Test / Parameter',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="font-medium">{row.original.test ?? '—'}</span>
                    <span className="text-xs text-muted-foreground">{row.original.parameter}</span>
                </div>
            ),
        },
        {
            accessorKey: 'level',
            header: 'Level',
            cell: ({ getValue }) => <Badge variant="outline">{getValue()}</Badge>,
        },
        {
            accessorKey: 'expected',
            header: 'Expected',
            cell: ({ getValue }) => <span className="text-xs text-muted-foreground">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'observed',
            header: 'Observed',
            cell: ({ getValue }) => <span className="font-medium">{getValue()}</span>,
        },
        {
            accessorKey: 'passed',
            header: 'Verdict',
            cell: ({ getValue, row }) => row.original.status === 'voided' ? (
                <Badge variant="outline" className="text-muted-foreground">VOID</Badge>
            ) : getValue() ? (
                <Badge variant="success"><ShieldCheck className="mr-1 h-3 w-3" />PASS</Badge>
            ) : (
                <Badge variant="destructive"><TriangleAlert className="mr-1 h-3 w-3" />FAIL</Badge>
            ),
        },
        {
            accessorKey: 'instrument',
            header: 'Instrument',
            cell: ({ getValue }) => <span className="text-xs">{getValue() ?? '—'}</span>,
        },
        {
            accessorKey: 'performed_by',
            header: 'By',
            cell: ({ row }) => (
                <div className="flex flex-col">
                    <span className="text-xs">{row.original.performed_by}</span>
                    {row.original.status === 'voided' && (
                        <span className="text-xs text-muted-foreground">
                            voided by {row.original.voided_by} — {row.original.voided_reason}
                        </span>
                    )}
                    {row.original.notes && (
                        <span className="text-xs text-muted-foreground">{row.original.notes}</span>
                    )}
                </div>
            ),
        },
        {
            id: 'actions',
            header: '',
            cell: ({ row }) => row.original.status === 'recorded' && can('B6.9.void') && (
                <div className="flex justify-end">
                    <Button size="sm" variant="outline"
                        onClick={() => { setVoidTarget(row.original); setVoidReason(''); }}>
                        <Ban className="h-4 w-4" /> Void
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="QC records"
            description="Control runs — the bench proves the analysers read true before patient results go out."
            breadcrumbs={[{ label: 'Laboratory' }, { label: 'QC Records' }]}
        >



            <div className="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
                <StatCard title="Runs today" value={stats.today} icon={FlaskConical} />
                <StatCard title="Open failures" value={stats.open_fails} icon={TriangleAlert} />
                <StatCard title="Pass rate (7d)" value={stats.pass_rate_week !== null ? `${stats.pass_rate_week}%` : '—'} icon={ShieldCheck} />
            </div>

            <Section
                title={
                    <div className="flex items-center justify-between">
                        <span>Control runs{ranged ? ` — ${rangeLabel}` : ''} ({records.length})</span>
                        {can('B6.9.create') && (
                            <Button size="sm" onClick={() => { setForm(EMPTY); setRecordOpen(true); }}>
                                <Plus className="h-4 w-4" /> Record QC
                            </Button>
                        )}
                    </div>
                }
                actions={(
                    <DateRangePicker className="w-72"
                        value={{ from: filters?.from ?? '', to: filters?.to ?? '' }}
                        onChange={(r) => apply({ from: r.from, to: r.to })} />
                )}
            >
                {records.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No control runs recorded yet.</p>
                ) : (
                    <DataTable columns={columns} data={records} pageSize={15}
                        searchPlaceholder="Search test, level or instrument…" />
                )}
            </Section>

            <Dialog open={recordOpen} onOpenChange={(v) => !v && setRecordOpen(false)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Record a control run</DialogTitle>
                        <DialogDescription>
                            Numeric observed + an expected band → the verdict is decided for you;
                            otherwise pick pass or fail yourself.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Test" hint="Optional — which assay this control covers">
                            <SearchableSelect value={form.lab_test_id} onChange={set('lab_test_id')}
                                placeholder="— general —"
                                options={testOptions.map((t) => ({ value: t.id, label: `${t.name} (${t.code})` }))} />
                        </FormField>
                        <FormField label="Parameter" hint="Optional analyte">
                            <SearchableSelect value={form.lab_test_parameter_id} onChange={set('lab_test_parameter_id')}
                                placeholder="— none —"
                                options={parameterOptions.map((p) => ({ value: p.id, label: `${p.name} (${p.code})` }))} />
                        </FormField>
                        <FormField label="Control level" required hint="e.g. Level 1, Normal, Pathological">
                            <Input value={form.control_level} onChange={set('control_level')} maxLength={60} />
                        </FormField>
                        <FormField label="Analyzer" hint="A6.10 — the registered instrument this run rode">
                            <SearchableSelect value={form.analyzer_id} onChange={set('analyzer_id')}
                                placeholder="— unlisted —"
                                options={analyzerOptions.map((a) => ({ value: a.id, label: a.name }))} />
                        </FormField>
                        <FormField label="Instrument note" hint="Free text when no analyzer is registered">
                            <Input value={form.instrument_name} onChange={set('instrument_name')} maxLength={120}
                                disabled={Boolean(form.analyzer_id)} />
                        </FormField>
                        <FormField label="Expected low" hint="Numeric band — optional">
                            <Input type="number" step="any" value={form.expected_low} onChange={set('expected_low')} />
                        </FormField>
                        <FormField label="Expected high" hint="Numeric band — optional">
                            <Input type="number" step="any" value={form.expected_high} onChange={set('expected_high')} />
                        </FormField>
                        <FormField label="Observed value" required>
                            <Input value={form.observed_value} onChange={set('observed_value')} maxLength={100} />
                        </FormField>
                        <FormField label="Verdict" hint="Auto when a numeric band is given">
                            <SearchableSelect value={form.verdict} onChange={set('verdict')}
                                placeholder="— decide from band —"
                                options={[['pass', 'Pass'], ['fail', 'Fail']]} />
                        </FormField>
                        <FormField label="Notes" className="sm:col-span-2">
                            <Input value={form.notes} onChange={set('notes')} maxLength={500} />
                        </FormField>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setRecordOpen(false)}>Cancel</Button>
                        <Button disabled={!form.control_level.trim() || !form.observed_value.trim()}
                            onClick={submitRecord}>
                            <FlaskConical className="h-4 w-4" /> Record run
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!voidTarget} onOpenChange={(v) => !v && setVoidTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Void QC record</DialogTitle>
                        <DialogDescription>
                            {voidTarget?.level} · {voidTarget?.observed} — the row stays in the log,
                            marked void with your reason.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Void reason" required>
                        <Input value={voidReason} onChange={(e) => setVoidReason(e.target.value)}
                            maxLength={300} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setVoidTarget(null)}>Cancel</Button>
                        <Button variant="destructive" disabled={!voidReason.trim()} onClick={submitVoid}>
                            <Ban className="h-4 w-4" /> Void record
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
