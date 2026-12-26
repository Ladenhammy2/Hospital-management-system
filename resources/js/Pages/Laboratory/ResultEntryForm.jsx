import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Send, ShieldAlert, TriangleAlert } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Input } from '@/src/components/ui/inputs';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const FLAG_STYLE = {
    normal: '',
    low: 'border-amber-300 bg-amber-50',
    high: 'border-amber-300 bg-amber-50',
    critical_low: 'border-red-400 bg-red-50',
    critical_high: 'border-red-400 bg-red-50',
};
const FLAG_BADGE = { low: 'warning', high: 'warning', critical_low: 'destructive', critical_high: 'destructive' };
const FLAG_LABEL = { low: 'LOW', high: 'HIGH', critical_low: 'CRIT LOW', critical_high: 'CRIT HIGH' };

/** Live flag preview — the same rule the service applies at save
 *  (C-4); bounds come from the patient-resolved range the controller
 *  already picked. */
function previewFlag(raw, range) {
    if (raw === '' || raw == null || !range || Number.isNaN(Number(raw))) return 'normal';
    const v = Number(raw);
    if (range.critical_low !== null && v < range.critical_low) return 'critical_low';
    if (range.critical_high !== null && v > range.critical_high) return 'critical_high';
    if (range.low !== null && v < range.low) return 'low';
    if (range.high !== null && v > range.high) return 'high';
    return 'normal';
}

/** B6.5 — the parameter grid. One row per mapped parameter (A6.4);
 *  inputs follow the parameter's value_type. Re-entry prefills the
 *  author's draft; amendment mode (B6.6) prefills the verified values
 *  and demands a reason — the old version is preserved (C-5). */
export default function ResultEntryForm({ item, parameters, draft, amending, read_only = false, templateOptions = [] }) {


    const { can } = usePermissions();

    const preset = useMemo(() => {
        const src = amending?.values ?? draft?.values ?? [];
        return Object.fromEntries(src.map((v) => [v.parameter_id, v.value ?? '']));
    }, [draft, amending]);

    const [values, setValues] = useState(preset);
    const [notes, setNotes] = useState(draft?.notes ?? '');
    const [reason, setReason] = useState('');
    const [submitting, setSubmitting] = useState(false);



    const filled = parameters.filter((p) => (values[p.id] ?? '') !== '').length;
    const anyCritical = parameters.some((p) => previewFlag(values[p.id] ?? '', p.range).startsWith('critical'));

    const submit = () => {
        setSubmitting(true);
        const payload = {
            values: parameters.map((p) => ({ parameter_id: p.id, value: values[p.id] ?? '' })),
        };
        if (amending) {
            payload.reason = reason;
            router.post(url(`laboratory/results/${amending.id}/amend`), payload, {
                onFinish: () => setSubmitting(false),
            });
        } else {
            payload.notes = notes;
            router.post(url(`laboratory/results/items/${item.id}`), payload, {
                onFinish: () => setSubmitting(false),
            });
        }
    };


    return (
        <AppLayout
            title={amending ? `Amend ${item.test} v${amending.version}` : `Result entry — ${item.test}`}
            description={amending
                ? `Version ${amending.version + 1} supersedes the verified result — the original is preserved.`
                : `Preliminary until validated — nothing reaches the chart before release.`}
            breadcrumbs={[
                { label: 'Laboratory' },
                amending ? { label: 'Validation', href: url('laboratory/validation') }
                         : { label: 'Result Entry', href: url('laboratory/results') },
                { label: item.test },
            ]}
        >
            <div className="mb-4">
                <Button variant="outline" size="sm" asChild>
                    <Link href={amending ? url('laboratory/validation') : url('laboratory/results')}>
                        <ArrowLeft className="h-4 w-4" /> Back
                    </Link>
                </Button>
            </div>

            {/* Order + patient context — C-1 identifiers on every grid */}
            <div className="mb-4 rounded-lg border bg-white p-4 shadow-sm">
                <div className="flex flex-wrap items-center gap-x-5 gap-y-1 text-sm">
                    <span className="font-semibold">{item.patient?.name}</span>
                    <span className="text-muted-foreground">
                        {item.patient?.mrn} · {item.patient?.sex} · {item.patient?.age} (DOB {item.patient?.dob})
                    </span>
                    <span className="text-muted-foreground">{item.visit_number}</span>
                    <span className="font-mono text-xs text-muted-foreground">{item.accession}</span>
                    <Badge variant={item.priority === 'stat' ? 'destructive' : item.priority === 'urgent' ? 'warning' : 'outline'}>
                        {item.priority?.toUpperCase()}
                    </Badge>
                    {item.code && <span className="text-xs text-muted-foreground">{item.code}</span>}
                </div>
                {item.clinical_note && (
                    <p className="mt-1 text-xs italic text-muted-foreground">“{item.clinical_note}” — ordered by {item.ordered_by}</p>
                )}
                {draft && (
                    <p className="mt-1 text-xs text-amber-700">
                        Continuing your draft v{draft.version} — saving rewrites it; only you can edit it.
                    </p>
                )}
            </div>



            {anyCritical && (
                <div className="mb-4 flex items-center gap-2 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm font-medium text-red-800">
                    <TriangleAlert className="h-4 w-4" />
                    A value in this grid will flag as critical — an alert is raised automatically and must be acknowledged.
                </div>
            )}
            {read_only && (
                <div className="mb-4 flex items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">
                    <ShieldAlert className="h-4 w-4" />
                    Break-glass read view — this restricted record is open for 15 minutes and every
                    view is logged. Writes still need the restricted-data permission.
                </div>
            )}

            <div className="rounded-lg border bg-white shadow-sm">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b text-left text-xs uppercase tracking-wide text-muted-foreground">
                            <th className="px-4 py-3 font-medium">Parameter</th>
                            <th className="w-56 px-4 py-3 font-medium">Result</th>
                            <th className="w-24 px-4 py-3 font-medium">Unit</th>
                            <th className="px-4 py-3 font-medium">Reference range</th>
                            <th className="w-24 px-4 py-3 font-medium">Flag</th>
                        </tr>
                    </thead>
                    <tbody>
                        {parameters.map((p) => {
                            const flag = previewFlag(values[p.id] ?? '', p.range);
                            return (
                                <tr key={p.id} className="border-b last:border-0">
                                    <td className="px-4 py-3">
                                        <div className="font-medium">{p.name}</div>
                                        <div className="text-xs text-muted-foreground">{p.code}</div>
                                    </td>
                                    <td className="px-4 py-3">
                                        {p.value_type === 'select' ? (
                                            <SearchableSelect
                                                value={values[p.id] ?? ''}
                                                onChange={(v) => setValues((vals) => ({ ...vals, [p.id]: v }))}
                                                disabled={read_only}
                                                options={p.options}
                                                className={FLAG_STYLE[flag]}
                                            />
                                        ) : (
                                            <Input
                                                type={p.value_type === 'numeric' ? 'number' : 'text'}
                                                step="any"
                                                value={values[p.id] ?? ''}
                                                onChange={(e) => setValues((v) => ({ ...v, [p.id]: e.target.value }))}
                                                disabled={read_only}
                                                className={FLAG_STYLE[flag]}
                                            />
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-xs text-muted-foreground">{p.unit ?? '—'}</td>
                                    <td className="px-4 py-3 text-xs text-muted-foreground">{p.range?.label ?? '—'}</td>
                                    <td className="px-4 py-3">
                                        {flag !== 'normal' && (
                                            <Badge variant={FLAG_BADGE[flag]} className="text-[10px]">
                                                {FLAG_LABEL[flag]}
                                            </Badge>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {!read_only && (
            <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                {amending ? (
                    <div className="rounded-lg border bg-white p-4 shadow-sm lg:col-span-2">
                        <FormField label="Amendment reason" required hint={`Why v${amending.version} is being corrected — kept on the record (C-5)`}>
                            <Input
                                value={reason}
                                onChange={(e) => setReason(e.target.value)}
                                maxLength={300}
                                placeholder="e.g. Diluted specimen rerun — corrected value"
                            />
                        </FormField>
                    </div>
                ) : (
                    <div className="rounded-lg border bg-white p-4 shadow-sm lg:col-span-2">
                        <FormField label="Result note" hint="Optional comment printed on the report">
                            <div className="flex gap-2">
                                {templateOptions.length > 0 && (
                                    <div className="w-56 shrink-0">
                                        <SearchableSelect value=""
                                            onChange={(v) => {
                                                const tpl = templateOptions.find((t) => String(t.id) === String(v));
                                                if (tpl) setNotes(tpl.body.slice(0, 500));
                                            }}
                                            options={templateOptions.map((t) => ({ value: t.id, label: t.name }))}
                                            placeholder="Template…" />
                                    </div>
                                )}
                                <Input
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    maxLength={500}
                                    placeholder={templateOptions.length ? 'Pick a template or type free text' : ''}
                                />
                            </div>
                        </FormField>
                    </div>
                )}
                <div className="flex flex-col justify-between rounded-lg border bg-white p-4 shadow-sm">
                    <div className="text-sm text-muted-foreground">
                        {filled} of {parameters.length} parameter(s) filled — empty rows are skipped.
                    </div>
                    <Button
                        className="mt-3"
                        disabled={submitting || filled === 0 || (amending && !reason.trim())
                            || (!amending && !can('B6.5.create'))}
                        onClick={submit}
                    >
                        <Send className="h-4 w-4" />
                        {amending ? `Save amendment v${amending.version + 1}` : 'Save result — preliminary'}
                    </Button>
                </div>
            </div>
            )}
        </AppLayout>
    );
}
