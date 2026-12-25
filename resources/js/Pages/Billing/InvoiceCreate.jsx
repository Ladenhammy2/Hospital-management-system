import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, FilePlus2, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { FormField } from '@/src/components/ui/forms';
import { Alert } from '@/src/components/ui/feedback';
import { MoneyDisplay } from '@/src/components/finance/money-display';
import { PatientSearch } from '@/src/components/medical/patient';
import { formatAge } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';


const EMPTY_LINE = { service_item_id: '', package_id: '', description: '', unit_price: '', quantity: '1' };

/** B9.1 — manual bill creation. A bill posts against a registered
 *  patient (tenant-scoped picker, S-13) with at least one line; each
 *  line is a catalogue pick (price resolves server-side via the
 *  patient's category tariff, A9.4), a package (A9.21 — expands to a
 *  priced header + zero-price components), or free text + price.
 *  The F-4 reason is mandatory — the audit trail carries it. */
export default function InvoiceCreate({ serviceOptions, packageOptions = [] }) {
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [lines, setLines] = useState([{ ...EMPTY_LINE }]);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const searchPatients = async (q) => {
        const res = await fetch(`${url('billing/invoices/patient-search')}?q=${encodeURIComponent(q)}`);
        setPatientResults((await res.json()).rows ?? []);
    };

    const setLine = (idx, patch) =>
        setLines((ls) => ls.map((l, i) => (i === idx ? { ...l, ...patch } : l)));

    const lineTotal = (l) => (parseFloat(l.unit_price) || 0) * (parseFloat(l.quantity) || 0);
    const total = useMemo(() => lines.reduce((s, l) => s + lineTotal(l), 0), [lines]);

    const valid = patient && lines.length > 0 && reason.trim().length >= 3
        && lines.every((l) => (l.service_item_id || l.package_id || l.description.trim()) && parseFloat(l.quantity) > 0
            && (l.service_item_id || l.package_id || parseFloat(l.unit_price) >= 0));

    const submit = () => {
        setBusy(true);
        router.post(url('billing/invoices'), {
            patient_id: patient.id,
            reason: reason.trim(),
            lines: lines.map((l) => ({
                service_item_id: l.service_item_id || null,
                package_id: l.package_id || null,
                description: l.description.trim() || null,
                unit_price: l.unit_price === '' ? null : parseFloat(l.unit_price),
                quantity: parseFloat(l.quantity),
            })),
        }, {
            onError: (e) => { setErrors(e); setBusy(false); },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <AppLayout
            title="New manual bill"
            description="B9.1 — bill a registered patient for services. Catalogue lines price via their tariff; free-text lines need an explicit price."
            breadcrumbs={[{ label: 'Billing' }, { label: 'Invoices', href: url('billing/invoices') }, { label: 'New' }]}
        >
            <div className="mb-4">
                <Button variant="ghost" size="sm" asChild>
                    <Link href={url('billing/invoices')}><ArrowLeft className="h-4 w-4" /> Back to invoices</Link>
                </Button>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div className="lg:col-span-2 space-y-4">
                    <Section title="Patient" description="C-1 — the bill must name WHO owes before any line posts.">
                        {patient ? (
                            <div className="flex items-center justify-between rounded-md border bg-muted/30 px-3 py-2">
                                <div className="text-sm">
                                    <span className="font-medium">{patient.name}</span>
                                    <span className="ml-3 font-mono text-xs">{patient.mrn}</span>
                                    <span className="ml-3 text-xs text-muted-foreground">{formatAge(patient.date_of_birth)}</span>
                                </div>
                                <Button size="sm" variant="ghost" onClick={() => setPatient(null)}>Change</Button>
                            </div>
                        ) : (
                            <PatientSearch results={patientResults} onSearch={searchPatients}
                                onSelect={setPatient} placeholder="Search by name, MRN or phone…" />
                        )}
                        {errors.patient_id && <p className="mt-1 text-xs text-red-600">{errors.patient_id}</p>}
                    </Section>

                    <Section title="Charge lines" description="Catalogue pick or free text — the server re-prices catalogue lines under the tariff scope.">
                        <div className="space-y-3">
                            {lines.map((l, idx) => (
                                <div key={idx} className="grid items-end gap-3 rounded-md border p-3 sm:grid-cols-12">
                                    {packageOptions.length > 0 && (
                                        <FormField label="Package" className="sm:col-span-4">
                                            <SearchableSelect value={l.package_id} placeholder="— bundle —"
                                                onChange={(v) => setLine(idx, { package_id: v, service_item_id: '', description: '', unit_price: '' })}
                                                options={packageOptions} />
                                        </FormField>
                                    )}
                                    {!l.package_id && (
                                        <>
                                            <FormField label="Service" className="sm:col-span-4">
                                                <SearchableSelect value={l.service_item_id} placeholder="— service —"
                                                    onChange={(v) => setLine(idx, { service_item_id: v, package_id: '', description: '', unit_price: '' })}
                                                    options={serviceOptions} />
                                            </FormField>
                                            <FormField label={l.service_item_id ? 'Description override' : 'Free-text description'}
                                                required={!l.service_item_id} className="sm:col-span-4">
                                                <Input value={l.description} maxLength={200} disabled={false}
                                                    placeholder={l.service_item_id ? 'Optional' : 'e.g. Wound dressing'}
                                                    onChange={(e) => setLine(idx, { description: e.target.value })} />
                                            </FormField>
                                            <FormField label={l.service_item_id ? 'Unit price (tariff)' : 'Unit price'} required={!l.service_item_id}
                                                className="sm:col-span-2">
                                                <Input type="number" step="any" min="0" value={l.unit_price}
                                                    disabled={!!l.service_item_id}
                                                    placeholder={l.service_item_id ? 'Auto' : '0.00'}
                                                    className={cn(l.service_item_id && 'bg-muted/50')}
                                                    onChange={(e) => setLine(idx, { unit_price: e.target.value })} />
                                            </FormField>
                                        </>
                                    )}
                                    <FormField label="Qty" required className="sm:col-span-1">
                                        <Input type="number" step="any" min="0" value={l.quantity}
                                            onChange={(e) => setLine(idx, { quantity: e.target.value })} />
                                    </FormField>
                                    <div className="flex items-center justify-end gap-2 sm:col-span-1">
                                        {lines.length > 1 && (
                                            <Button size="sm" variant="ghost" title="Remove line"
                                                onClick={() => setLines((ls) => ls.filter((_, i) => i !== idx))}>
                                                <Trash2 className="h-4 w-4 text-red-600" />
                                            </Button>
                                        )}
                                    </div>
                                    {!l.service_item_id && l.unit_price !== '' && (
                                        <div className="sm:col-span-12 text-right text-xs text-muted-foreground">
                                            Line total: <MoneyDisplay amount={lineTotal(l)} />
                                        </div>
                                    )}
                                </div>
                            ))}
                            <Button size="sm" variant="outline"
                                onClick={() => setLines((ls) => [...ls, { ...EMPTY_LINE }])}
                                disabled={lines.length >= 50}>
                                <Plus className="h-4 w-4" /> Add line
                            </Button>
                        </div>
                        {errors.lines && <p className="mt-2 text-xs text-red-600">{errors.lines}</p>}
                    </Section>
                </div>

                <div className="space-y-4">
                    <Section title="Summary">
                        <div className="space-y-2 text-sm">
                            <div className="flex justify-between">
                                <span className="text-muted-foreground">Lines</span>
                                <span>{lines.length}</span>
                            </div>
                            <div className="flex justify-between border-t pt-2 text-base font-semibold">
                                <span>Bill total</span>
                                <MoneyDisplay amount={total} />
                            </div>
                            {lines.some((l) => l.service_item_id) && (
                                <p className="text-xs text-muted-foreground">
                                    Catalogue lines price via the patient's category tariff —
                                    the shown total covers free-text lines only.
                                </p>
                            )}
                        </div>
                    </Section>

                    <Section title="Reason" description="F-4 — why this bill is being raised; written to the audit trail.">
                        <Textarea rows={3} value={reason} maxLength={300} required
                            placeholder="e.g. Nurse dressing clinic — consumables"
                            onChange={(e) => setReason(e.target.value)} />
                        {errors.reason && <p className="mt-1 text-xs text-red-600">{errors.reason}</p>}
                    </Section>

                    {!patient && (
                        <Alert variant="info" title="Pick a patient"
                            description="The bill posts against a registered patient — walk-in buyers bill through the counter sale instead." />
                    )}

                    <Button className="w-full" disabled={!valid || busy} onClick={submit}>
                        <FilePlus2 className="h-4 w-4" /> Raise invoice
                    </Button>
                    {Object.keys(errors).length > 0 && (
                        <p className="text-xs text-red-600">Fix the highlighted fields and resubmit.</p>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
