import { useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Building2, Save, Trash2, Upload } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Button } from '@/src/components/ui/buttons';
import { FormField } from '@/src/components/ui/forms';
import { Input, Textarea } from '@/src/components/ui/inputs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { url } from '@/src/lib/url';

/** A1.11 — Hospital profile: the own-company letterhead identity used
 *  on every printed document. The logo is stored on the private disk
 *  and streamed through an authorised route (S-17). */
export default function HospitalProfile({ profile }) {
    const { can } = usePermissions();
    const canEdit = can('A1.11.edit');

    const [preview, setPreview] = useState(profile.logo_url);
    const fileRef = useRef(null);

    const form = useForm({
        name: profile.name ?? '',
        email: profile.email ?? '',
        phone: profile.phone ?? '',
        address: profile.address ?? '',
        registration_no: profile.registration_no ?? '',
        tagline: profile.tagline ?? '',
        website: profile.website ?? '',
        letterhead_footer: profile.letterhead_footer ?? '',
        logo: null,
        remove_logo: false,
    });

    const pickLogo = (e) => {
        const file = e.target.files?.[0] ?? null;
        form.setData('logo', file);
        form.setData('remove_logo', false);
        setPreview(file ? URL.createObjectURL(file) : profile.logo_url);
    };

    const removeLogo = () => {
        form.setData('logo', null);
        form.setData('remove_logo', true);
        if (fileRef.current) fileRef.current.value = '';
        setPreview(null);
    };

    const submit = () => {
        // PUT + multipart arrives empty server-side (PHP never parses it).
        // Spoof PUT via _method instead — same fix as Patients/New.jsx.
        form.transform((data) => ({ ...data, _method: 'put' }));
        form.post(url('settings/hospital-profile'), { forceFormData: true });
    };

    const field = (key) => ({
        value: form.data[key],
        onChange: (e) => form.setData(key, e.target.value),
        disabled: !canEdit,
    });

    return (
        <AppLayout
            title="Hospital Profile"
            description="The letterhead identity printed on receipts, invoices and reports."
            breadcrumbs={[{ label: 'Administration' }, { label: 'Hospital profile' }]}
            actions={canEdit && (
                <Button onClick={submit} disabled={form.processing}>
                    <Save className="h-4 w-4" /> Save profile
                </Button>
            )}
        >
            <div className="grid gap-4 lg:grid-cols-3">
                <Section title="Identity" description="Shown as the organisation name on every document." className="lg:col-span-2">
                    <div className="grid grid-cols-2 gap-3">
                        <FormField label="Facility name" required error={form.errors.name}>
                            <Input {...field('name')} />
                        </FormField>
                        <FormField label="Code" hint="Tenant key — not editable here.">
                            <Input value={profile.code} disabled />
                        </FormField>
                        <FormField label="Registration / licence no." error={form.errors.registration_no}>
                            <Input {...field('registration_no')} />
                        </FormField>
                        <FormField label="Tagline" error={form.errors.tagline}>
                            <Input {...field('tagline')} />
                        </FormField>
                        <FormField label="Email" error={form.errors.email}>
                            <Input type="email" {...field('email')} />
                        </FormField>
                        <FormField label="Phone" error={form.errors.phone}>
                            <Input {...field('phone')} />
                        </FormField>
                        <FormField label="Website" error={form.errors.website}>
                            <Input type="url" placeholder="https://…" {...field('website')} />
                        </FormField>
                        <FormField label="Address" error={form.errors.address} className="col-span-2">
                            <Textarea {...field('address')} />
                        </FormField>
                    </div>
                </Section>

                <Section title="Letterhead" description="Logo and footer printed at the head of documents.">
                    <FormField label="Logo" error={form.errors.logo} hint="PNG or JPG, max 2 MB.">
                        <div className="flex items-center gap-3">
                            <div className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-md border bg-muted">
                                {preview
                                    ? <img src={preview} alt="Logo" className="h-full w-full object-contain" />
                                    : <Building2 className="h-6 w-6 text-muted-foreground" />}
                            </div>
                            {canEdit && (
                                <div className="flex flex-col gap-1">
                                    <Button variant="outline" size="sm" type="button" onClick={() => fileRef.current?.click()}>
                                        <Upload className="h-4 w-4" /> {preview ? 'Replace' : 'Upload'}
                                    </Button>
                                    {preview && (
                                        <Button variant="ghost" size="sm" type="button" onClick={removeLogo}>
                                            <Trash2 className="h-4 w-4" /> Remove
                                        </Button>
                                    )}
                                </div>
                            )}
                        </div>
                        <input ref={fileRef} type="file" accept="image/png,image/jpeg" className="hidden" onChange={pickLogo} />
                    </FormField>
                    <FormField label="Letterhead footer" error={form.errors.letterhead_footer}
                        hint="Small print at the bottom of documents — e.g. contacts, licence line.">
                        <Textarea rows={4} {...field('letterhead_footer')} />
                    </FormField>
                </Section>
            </div>
        </AppLayout>
    );
}
