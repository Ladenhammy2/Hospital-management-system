import { useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Footprints } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Textarea } from '@/src/components/ui/inputs';
import { url } from '@/src/lib/url';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

/** B2.4 — walk-in registration: no slot picking — the patient is
 *  checked in immediately against the doctor's session in progress
 *  (or an unscheduled walk-in when no block covers right now). */
export default function WalkIn({ doctorOptions }) {
    const form = useForm({ patient_id: '', doctor_profile_id: '', reason: '' });
    const [patient, setPatient] = useState(null);
    const [patientResults, setPatientResults] = useState([]);

    const searchPatients = async (q) => {
        const res = await fetch(url(`appointments/walk-in/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setPatientResults(json.rows ?? []);
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(url('appointments/walk-in'));
    };

    return (
        <AppLayout
            title="Walk-in registration"
            description="Patient at the desk now — they are checked in immediately and join the doctor's queue."
            breadcrumbs={[{ label: 'Appointments', href: url('appointments') }, { label: 'Walk-in' }]}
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

                <FormField label="Doctor" required error={form.errors.doctor_profile_id}>
                    <select
                        className={selectClass}
                        value={form.data.doctor_profile_id}
                        onChange={(e) => form.setData('doctor_profile_id', e.target.value)}
                    >
                        <option value="">—</option>
                        {doctorOptions.map((d) => (
                            <option key={d.id} value={d.id}>{d.name}</option>
                        ))}
                    </select>
                </FormField>

                <FormField label="Reason / notes" error={form.errors.reason}>
                    <Textarea
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                        placeholder="Optional — e.g. presenting complaint"
                        rows={2}
                    />
                </FormField>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing || !form.data.patient_id || !form.data.doctor_profile_id}>
                        <Footprints className="h-4 w-4" /> Check in walk-in
                    </Button>
                    <Button type="button" variant="outline" asChild>
                        <Link href={url('appointments')}>Cancel</Link>
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
