import { useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, CalendarPlus, Clock } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { formatDate } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

/** B2.1 — appointment booking: patient (scoped search) → doctor →
 *  date → free slot from the live grid. The server re-validates the
 *  slot inside the write transaction, so a stale grid can't double-book. */
export default function Book({ doctorOptions, sourceOptions }) {
    const form = useForm({
        patient_id: '',
        doctor_profile_id: '',
        date: new Date().toISOString().slice(0, 10),
        start_time: '',
        source: 'reception',
        reason: '',
    });
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);
    const [slots, setSlots] = useState(null);
    const [holiday, setHoliday] = useState(false);
    const [slotsLoading, setSlotsLoading] = useState(false);

    const searchPatients = async (q) => {
        const res = await fetch(url(`appointments/book/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setPatientResults(json.rows ?? []);
    };

    const loadSlots = async (doctorId, date) => {
        setSlots(null);
        setHoliday(false);
        form.setData('start_time', '');
        if (!doctorId || !date) return;
        setSlotsLoading(true);
        try {
            const res = await fetch(url(`appointments/slots?doctor_profile_id=${doctorId}&date=${date}`));
            const json = await res.json();
            setSlots(json.slots ?? []);
            setHoliday(Boolean(json.holiday));
        } finally {
            setSlotsLoading(false);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(url('appointments/book'));
    };

    const availableCount = (slots ?? []).filter((s) => s.available).length;

    return (
        <AppLayout
            title="Book appointment"
            description="Pick a patient, a doctor and a free slot — the slot is re-checked on save so it can never double-book."
            breadcrumbs={[{ label: 'Appointments', href: url('appointments') }, { label: 'Book' }]}
            actions={
                <Button asChild size="sm" variant="outline">
                    <Link href={url('appointments')}><ArrowLeft className="h-4 w-4" /> Back to list</Link>
                </Button>
            }
        >
            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <FormField label="Patient" required error={form.errors.patient_id}
                    hint="Search by name, MRN or phone — patients of this facility only.">
                    <div className="space-y-2">
                        <PatientSearch
                            results={patientResults}
                            onSearch={searchPatients}
                            onSelect={(p) => {
                                setPatient(p);
                                form.setData('patient_id', p.id);
                            }}
                        />
                        {patient && (
                            <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2 text-sm">
                                <span className="font-medium">{patient.name}</span>
                                <Badge variant="outline">{patient.mrn}</Badge>
                                <span className="text-muted-foreground">{patient.phone}</span>
                                <button
                                    type="button"
                                    className="ml-auto text-xs text-muted-foreground underline"
                                    onClick={() => { setPatient(null); form.setData('patient_id', ''); }}
                                >
                                    change
                                </button>
                            </div>
                        )}
                    </div>
                </FormField>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField label="Doctor" required error={form.errors.doctor_profile_id}>
                        <select
                            className={selectClass}
                            value={form.data.doctor_profile_id}
                            onChange={(e) => {
                                form.setData('doctor_profile_id', e.target.value);
                                loadSlots(e.target.value, form.data.date);
                            }}
                        >
                            <option value="">—</option>
                            {doctorOptions.map((d) => (
                                <option key={d.id} value={d.id}>{d.name}</option>
                            ))}
                        </select>
                    </FormField>
                    <FormField label="Date" required error={form.errors.date}>
                        <Input
                            type="date"
                            min={new Date().toISOString().slice(0, 10)}
                            value={form.data.date}
                            onChange={(e) => {
                                form.setData('date', e.target.value);
                                loadSlots(form.data.doctor_profile_id, e.target.value);
                            }}
                        />
                    </FormField>
                </div>

                <FormField label="Slot" required error={form.errors.start_time}
                    hint={holiday ? 'This date is a holiday — only non-holiday-respecting sessions appear.' : undefined}>
                    {!form.data.doctor_profile_id ? (
                        <p className="text-sm text-muted-foreground">Choose a doctor and date to see the slot grid.</p>
                    ) : slotsLoading ? (
                        <div className="flex items-center gap-2 text-sm text-muted-foreground"><Clock className="h-4 w-4 animate-spin" /> Loading slots…</div>
                    ) : slots && slots.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No sessions on {formatDate(form.data.date)} for this doctor{holiday ? ' — it is a holiday' : ''}.
                        </p>
                    ) : slots ? (
                        <div className="space-y-2">
                            <div className="grid grid-cols-3 gap-2 sm:grid-cols-5">
                                {slots.map((s) => (
                                    <button
                                        key={`${s.schedule_id}-${s.start}`}
                                        type="button"
                                        disabled={!s.available}
                                        onClick={() => form.setData('start_time', s.start)}
                                        className={cn(
                                            'rounded-md border px-2 py-1.5 text-sm',
                                            form.data.start_time === s.start
                                                ? 'border-teal-600 bg-teal-600 text-white'
                                                : s.available
                                                    ? 'border-input bg-white hover:bg-accent'
                                                    : 'cursor-not-allowed border-input bg-muted text-muted-foreground line-through'
                                        )}
                                    >
                                        {s.start}
                                    </button>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {availableCount} of {slots.length} slots free.
                            </p>
                        </div>
                    ) : null}
                </FormField>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <FormField label="Booked via" required error={form.errors.source}>
                        <select
                            className={selectClass}
                            value={form.data.source}
                            onChange={(e) => form.setData('source', e.target.value)}
                        >
                            {sourceOptions.map((s) => (
                                <option key={s} value={s}>{s}</option>
                            ))}
                        </select>
                    </FormField>
                    <FormField label="Reason / notes" error={form.errors.reason}>
                        <Textarea
                            value={form.data.reason}
                            onChange={(e) => form.setData('reason', e.target.value)}
                            placeholder="Optional — e.g. follow-up, fever review"
                            rows={2}
                        />
                    </FormField>
                </div>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing || !form.data.patient_id || !form.data.doctor_profile_id || !form.data.start_time}>
                        <CalendarPlus className="h-4 w-4" /> Book appointment
                    </Button>
                    <Button type="button" variant="outline" asChild>
                        <Link href={url('appointments')}>Cancel</Link>
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
