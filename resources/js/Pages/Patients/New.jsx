import { useState } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input } from '@/src/components/ui/inputs';
import { url } from '@/src/lib/url';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

const checkboxClass =
    'h-4 w-4 rounded border-input text-[#0d6b58] focus:ring-[#0d6b58]';

const LEVELS = ['country', 'state', 'county', 'payam', 'boma', 'village'];

function TextField({ label, name, form, required, hint, type = 'text', placeholder }) {
    return (
        <FormField label={label} required={required} error={form.errors[name]} hint={hint}>
            <Input
                type={type}
                value={form.data[name]}
                placeholder={placeholder}
                onChange={(e) => form.setData(name, e.target.value)}
            />
        </FormField>
    );
}

function SelectField({ label, name, form, options, required, hint, placeholder = '—' }) {
    return (
        <FormField label={label} required={required} error={form.errors[name]} hint={hint}>
            <select
                className={selectClass}
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
            >
                <option value="">{placeholder}</option>
                {options.map((o) => (
                    <option key={o.id} value={o.id}>{o.name}</option>
                ))}
            </select>
        </FormField>
    );
}

function Section({ title, children }) {
    return (
        <section className="rounded-lg border bg-white p-6 shadow-sm">
            <h2 className="mb-4 text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

/** B1.1 — New Patient Registration / B1.3 — Edit demographics (same
 *  form; `patient` prop switches it to edit mode). The MRN is generated
 *  on save; the server runs the duplicate check and returns matches
 *  under `duplicates` for confirmation. */
export default function New({ patient = null, requiredFields, options, locations }) {
    const { flash } = usePage().props;
    const req = (f) => requiredFields.includes(f);
    const editing = Boolean(patient);

    const [estimateAge, setEstimateAge] = useState(Boolean(patient?.dob_estimated));
    const [chain, setChain] = useState(patient?.location_chain ?? []); // selected location id per level

    const form = useForm({
        is_unidentified: patient?.is_unidentified ?? false,
        title_id: patient?.title_id ?? '',
        first_name: patient?.first_name ?? '',
        middle_name: patient?.middle_name ?? '',
        last_name: patient?.last_name ?? '',
        gender_id: patient?.gender_id ?? '',
        dob: patient?.dob ?? '',
        estimated_age_years: patient?.estimated_age_years ?? '',
        estimated_age_months: patient?.estimated_age_months ?? '',
        phone: patient?.phone ?? '',
        alt_phone: patient?.alt_phone ?? '',
        email: patient?.email ?? '',
        id_type_id: patient?.id_type_id ?? '',
        id_number: patient?.id_number ?? '',
        nationality_id: patient?.nationality_id ?? '',
        ethnic_group_id: patient?.ethnic_group_id ?? '',
        religion_id: patient?.religion_id ?? '',
        marital_status_id: patient?.marital_status_id ?? '',
        occupation_id: patient?.occupation_id ?? '',
        education_level_id: patient?.education_level_id ?? '',
        language_id: patient?.language_id ?? '',
        blood_group_id: patient?.blood_group_id ?? '',
        location_id: patient?.location_id ?? '',
        landmark: patient?.landmark ?? '',
        patient_category_id: patient?.patient_category_id ?? '',
        referral_source_id: patient?.referral_source_id ?? '',
        nok_name: patient?.nok_name ?? '',
        nok_relationship_id: patient?.nok_relationship_id ?? '',
        nok_phone: patient?.nok_phone ?? '',
        photo: null,
        allow_duplicate: false,
    });

    const childrenOf = (parentId) =>
        locations.filter((l) => (l.parent_id ?? null) === parentId);

    // Address cascade: pick a node per level; the deepest selected node
    // becomes location_id. The chain stops where a level is left empty
    // or a node has no children.
    const pickLocation = (level, value) => {
        const next = [...chain.slice(0, level), ...(value ? [Number(value)] : [])];
        setChain(next);
        form.setData('location_id', next.length ? String(next[next.length - 1]) : '');
    };

    const cascadeSelects = [];
    for (let i = 0; i < LEVELS.length; i++) {
        const opts = i === 0 ? childrenOf(null) : (chain[i - 1] ? childrenOf(chain[i - 1]) : []);
        if (i > 0 && !opts.length) break;
        cascadeSelects.push(
            <select
                key={i}
                className={selectClass}
                value={chain[i] ?? ''}
                onChange={(e) => pickLocation(i, e.target.value)}
            >
                <option value="">— {LEVELS[i][0].toUpperCase() + LEVELS[i].slice(1)} —</option>
                {opts.map((o) => (
                    <option key={o.id} value={o.id}>{o.name}</option>
                ))}
            </select>
        );
    }

    const toggleEstimate = (on) => {
        setEstimateAge(on);
        if (on) form.setData('dob', '');
        else {
            form.setData('estimated_age_years', '');
            form.setData('estimated_age_months', '');
        }
    };

    const duplicates = (form.errors.duplicates ?? '').split('\n').filter(Boolean);

    const submit = (e) => {
        e.preventDefault();
        if (editing) {
            // PHP only parses multipart bodies for POST — a real PUT with
            // FormData arrives empty. Spoof PUT via _method instead.
            form.transform((data) => ({ ...data, _method: 'put' }));
            form.post(route('patients.update', patient.id), { forceFormData: true, preserveScroll: true });
        } else {
            form.post(route('patients.store'), { forceFormData: true, preserveScroll: true });
        }
    };

    return (
        <AppLayout
            title={editing ? `Edit ${patient.first_name} ${patient.last_name}` : 'New patient'}
            description={
                editing
                    ? `${patient.mrn} — demographics editable; MRN and registration date are system fields.`
                    : 'Register a permanent patient record — the MRN is generated on save. Required fields are marked.'
            }
            breadcrumbs={
                editing
                    ? [{ label: 'Patients', href: url('patients') }, { label: patient.mrn, href: url(`patients/${patient.id}`) }, { label: 'Edit' }]
                    : [{ label: 'Patients' }, { label: 'New patient' }]
            }
        >
            <form onSubmit={submit} className="max-w-3xl space-y-6">
                {flash?.success && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {flash.success}
                    </div>
                )}

                {duplicates.length > 0 && (
                    <div className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <div className="mb-2 flex items-center gap-2 font-semibold">
                            <AlertTriangle className="h-4 w-4" />
                            Possible duplicate records — review before saving
                        </div>
                        <ul className="mb-3 list-inside list-disc space-y-0.5">
                            {duplicates.map((d, i) => <li key={i}>{d}</li>)}
                        </ul>
                        <label className="flex items-center gap-2 font-medium">
                            <input
                                type="checkbox"
                                className={checkboxClass}
                                checked={form.data.allow_duplicate}
                                onChange={(e) => form.setData('allow_duplicate', e.target.checked)}
                            />
                            None of these is the same patient — {editing ? 'save anyway' : 'register anyway'}
                        </label>
                    </div>
                )}

                <Section title="Identity">
                    {editing && (
                        <p className="mb-4 rounded-md border bg-gray-50 px-3 py-2 text-sm">
                            <span className="font-medium">MRN {patient.mrn}</span>
                            <span className="text-muted-foreground"> — system-assigned, cannot be changed.</span>
                        </p>
                    )}
                    <label className="mb-4 flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm">
                        <input
                            type="checkbox"
                            className={checkboxClass + ' mt-0.5'}
                            checked={form.data.is_unidentified}
                            onChange={(e) => form.setData('is_unidentified', e.target.checked)}
                        />
                        <span>
                            <span className="font-medium">Unidentified emergency patient</span>
                            <span className="block text-xs text-muted-foreground">
                                Register with a temporary identity (e.g. “Unknown Male”); the record is flagged for merge later.
                            </span>
                        </span>
                    </label>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <SelectField label="Title" name="title_id" form={form} options={options.titles} />
                        <div className="hidden sm:block" />
                        <TextField label="First name" name="first_name" form={form} required={req('first_name')} />
                        <TextField label="Middle name" name="middle_name" form={form} />
                        <TextField label="Last name" name="last_name" form={form} required={req('last_name')} />
                        <SelectField label="Gender" name="gender_id" form={form} options={options.genders} required={req('gender_id')} />
                    </div>
                    <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        {!estimateAge ? (
                            <TextField label="Date of birth" name="dob" form={form} type="date" required />
                        ) : (
                            <div className="grid grid-cols-2 gap-4">
                                <FormField label="Est. age (years)" required error={form.errors.estimated_age_years}>
                                    <Input
                                        type="number" min="0" max="130"
                                        value={form.data.estimated_age_years}
                                        onChange={(e) => form.setData('estimated_age_years', e.target.value)}
                                    />
                                </FormField>
                                <FormField label="Months" error={form.errors.estimated_age_months}>
                                    <Input
                                        type="number" min="0" max="11"
                                        value={form.data.estimated_age_months}
                                        onChange={(e) => form.setData('estimated_age_months', e.target.value)}
                                    />
                                </FormField>
                            </div>
                        )}
                        <FormField label=" " error={form.errors.dob}>
                            <label className="flex h-9 items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className={checkboxClass}
                                    checked={estimateAge}
                                    onChange={(e) => toggleEstimate(e.target.checked)}
                                />
                                Date of birth is estimated
                            </label>
                        </FormField>
                    </div>
                    <div className="mt-4">
                        <FormField label="Photo" error={form.errors.photo}
                            hint={patient?.has_photo ? 'A photo is on file — upload to replace it' : 'JPG or PNG — camera or upload (optional)'}>
                            <Input
                                type="file"
                                accept="image/jpeg,image/png"
                                onChange={(e) => form.setData('photo', e.target.files?.[0] ?? null)}
                            />
                        </FormField>
                    </div>
                </Section>

                <Section title="Contact & identification">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <TextField label="Phone" name="phone" form={form} required={req('phone')} placeholder="+211 9xx xxx xxx" />
                        <TextField label="Alternative phone" name="alt_phone" form={form} />
                        <TextField label="Email" name="email" form={form} type="email" />
                        <div className="hidden sm:block" />
                        <SelectField label="ID type" name="id_type_id" form={form} options={options.idTypes} />
                        <TextField label="ID number" name="id_number" form={form} />
                    </div>
                </Section>

                <Section title="Demographics">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <SelectField label="Nationality" name="nationality_id" form={form} options={options.nationalities} />
                        <SelectField label="Ethnic group / tribe" name="ethnic_group_id" form={form} options={options.ethnicGroups} />
                        <SelectField label="Religion" name="religion_id" form={form} options={options.religions} />
                        <SelectField label="Marital status" name="marital_status_id" form={form} options={options.maritalStatuses} />
                        <SelectField label="Occupation" name="occupation_id" form={form} options={options.occupations} />
                        <SelectField label="Education level" name="education_level_id" form={form} options={options.educationLevels} />
                        <SelectField label="Preferred language" name="language_id" form={form} options={options.languages} hint="Used for SMS and prints" />
                        <SelectField label="Blood group" name="blood_group_id" form={form} options={options.bloodGroups} />
                    </div>
                </Section>

                <Section title="Address">
                    <FormField label="Location" required={req('location_id')} error={form.errors.location_id}
                        hint="Pick the deepest level known — country down to village">
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            {cascadeSelects}
                        </div>
                    </FormField>
                    <div className="mt-4">
                        <TextField label="Landmark" name="landmark" form={form} placeholder="e.g. near the market, behind the church" />
                    </div>
                </Section>

                <Section title="Classification">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        {patient ? (
                            <FormField label="Patient category"
                                error={form.errors.patient_category_id}
                                hint="Category changes go through the audited Category history flow">
                                <div className="flex h-9 items-center justify-between gap-2 rounded-md border border-input bg-muted/40 px-3 text-sm">
                                    <span>{options.patientCategories.find((c) => String(c.id) === String(patient.patient_category_id))?.name ?? '—'}</span>
                                    <a href={url(`patients/${patient.id}/category`)} className="text-xs text-[#0d4f43] hover:underline">
                                        Change via history →
                                    </a>
                                </div>
                            </FormField>
                        ) : (
                            <SelectField label="Patient category" name="patient_category_id" form={form}
                                options={options.patientCategories} required={req('patient_category_id')}
                                hint="Decides pricing — General, Staff, VIP, Charity, Insured…" />
                        )}
                        <SelectField label="Referral source" name="referral_source_id" form={form} options={options.referralSources} />
                    </div>
                </Section>

                <Section title="Next of kin">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <TextField label="Name" name="nok_name" form={form} required={req('nok_name')} />
                        <SelectField label="Relationship" name="nok_relationship_id" form={form}
                            options={options.relationshipTypes} required={req('nok_relationship_id')} />
                        <TextField label="Phone" name="nok_phone" form={form} required={req('nok_phone')} />
                    </div>
                </Section>

                {form.errors.facility && (
                    <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                        {form.errors.facility}
                    </div>
                )}

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? (editing ? 'Saving…' : 'Registering…') : (editing ? 'Save changes' : 'Register patient')}
                    </Button>
                    {!editing && (
                        <Button type="button" variant="outline" onClick={() => form.reset()}>
                            Clear form
                        </Button>
                    )}
                </div>
            </form>
        </AppLayout>
    );
}
