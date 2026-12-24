import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Ban,
    Clock,
    CreditCard,
    FolderOpen,
    History,
    Pencil,
    RotateCcw,
    Syringe,
    TrendingUp,
    ShieldAlert,
    ShieldCheck,
    Stethoscope,
    Trash2,
    UserRound,
    Users,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { TAG_COLOURS } from '@/src/lib/constants';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

function Row({ label, value }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm">{value ?? <span className="text-muted-foreground">—</span>}</dd>
        </div>
    );
}


/** B1.3 — Patient Profile: banner + full demographics + change
 *  history. Actions are capability-gated (edit / deactivate / void). */
export default function Show({ patient, locationPath, history }) {
        const { can } = usePermissions();
    const [confirmDelete, setConfirmDelete] = useState(false);

    const p = patient;
    const deleted = Boolean(p.deleted_at);
    const canEdit = can('B1.3.edit') && !deleted;
    const canVoid = can('B1.3.void');

    return (
        <AppLayout
            title={p.full_name}
            description={`MRN ${p.mrn} · registered ${formatDate(p.registered_at)} at ${p.branch_name ?? 'this facility'}`}
            breadcrumbs={[{ label: 'Patients', href: url('patients') }, { label: p.mrn }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B1.5.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/contacts`)}>
                                <Users className="h-4 w-4" /> Contacts
                            </Link>
                        </Button>
                    )}
                    {can('B1.7.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/documents`)}>
                                <FolderOpen className="h-4 w-4" /> Documents
                            </Link>
                        </Button>
                    )}
                    {can('B1.8.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/sponsors`)}>
                                <ShieldCheck className="h-4 w-4" /> Sponsors
                            </Link>
                        </Button>
                    )}
                    {can('B1.9.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/category`)}>
                                <History className="h-4 w-4" /> Category history
                            </Link>
                        </Button>
                    )}
                    {can('B1.6.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/card`)}>
                                <CreditCard className="h-4 w-4" /> ID card
                            </Link>
                        </Button>
                    )}
                    {can('B3.5.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`visits/history?patient=${p.id}`)}>
                                <Stethoscope className="h-4 w-4" /> Visits
                            </Link>
                        </Button>
                    )}
                    {can('B5.5.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/allergies`)}>
                                <ShieldAlert className="h-4 w-4" /> Allergies
                            </Link>
                        </Button>
                    )}
                    {can('B5.15.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/vaccinations`)}>
                                <Syringe className="h-4 w-4" /> Vaccinations
                            </Link>
                        </Button>
                    )}
                    {can('B5.14.view') && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={url(`patients/${p.id}/flowsheets`)}>
                                <TrendingUp className="h-4 w-4" /> Flowsheets
                            </Link>
                        </Button>
                    )}
                    {canEdit && (
                        <Button asChild size="sm">
                            <Link href={url(`patients/${p.id}/edit`)}>
                                <Pencil className="h-4 w-4" /> Edit
                            </Link>
                        </Button>
                    )}
                    {canEdit && (
                        <Button variant="outline" size="sm"
                            onClick={() => router.patch(url(`patients/${p.id}/status`), {}, { preserveScroll: true })}>
                            <Ban className="h-4 w-4" /> {p.status === 'active' ? 'Deactivate' : 'Reactivate'}
                        </Button>
                    )}
                    {canVoid && !deleted && (
                        <Button variant="destructive" size="sm" onClick={() => setConfirmDelete(true)}>
                            <Trash2 className="h-4 w-4" /> Delete
                        </Button>
                    )}
                    {canVoid && deleted && (
                        <Button variant="outline" size="sm"
                            onClick={() => router.patch(url(`patients/${p.id}/restore`), {}, { preserveScroll: true })}>
                            <RotateCcw className="h-4 w-4" /> Restore
                        </Button>
                    )}
                </div>
            }
        >



            {/* Banner — name, age, sex, MRN, category, alert icons (spec). */}
            <Section className="mb-6">
                <div className="flex items-center gap-4">
                    <span className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-full bg-[#0d4f43]/10 text-[#0d4f43]">
                        {p.has_photo ? (
                            <img
                                src={url(`patients/${p.id}/photo`)}
                                alt={p.full_name}
                                className="h-full w-full object-cover"
                                onError={(e) => { e.currentTarget.style.display = 'none'; }}
                            />
                        ) : (
                            <UserRound className="h-8 w-8" />
                        )}
                    </span>
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-lg font-semibold">{p.full_name}</h2>
                            <Badge variant="outline">{p.mrn}</Badge>
                            <Badge variant={p.status === 'active' ? 'success' : 'secondary'}>{p.status}</Badge>
                            {deleted && <Badge variant="destructive">deleted</Badge>}
                            {p.is_unidentified && <Badge variant="warning">Unidentified</Badge>}
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {p.age_label} · {p.gender} · {p.phone}
                        </p>
                        <p className="mt-1 flex items-center gap-1.5 text-sm">
                            {p.category_colour && (
                                <span className={cn('h-2.5 w-2.5 rounded-full', TAG_COLOURS[p.category_colour] ?? 'bg-gray-300')} />
                            )}
                            <span className="font-medium">{p.category}</span>
                            <span className="text-muted-foreground"> · registered {formatDateTime(p.registered_at)}</span>
                        </p>
                    </div>
                </div>
            </Section>

            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <Section title="Contact & identification">
                    <dl className="grid grid-cols-2 gap-4">
                        <Row label="Phone" value={p.phone} />
                        <Row label="Alternative phone" value={p.alt_phone} />
                        <Row label="Email" value={p.email} />
                        <Row label="ID" value={p.id_type && p.id_number ? `${p.id_type} — ${p.id_number}` : p.id_number} />
                    </dl>
                </Section>

                <Section title="Demographics">
                    <dl className="grid grid-cols-2 gap-4">
                        <Row label="Title" value={p.title} />
                        <Row label="Date of birth" value={
                            p.dob ? `${formatDate(p.dob)}${p.dob_estimated ? ' (estimated)' : ''}` : null
                        } />
                        <Row label="Nationality" value={p.nationality} />
                        <Row label="Ethnic group / tribe" value={p.ethnic_group} />
                        <Row label="Religion" value={p.religion} />
                        <Row label="Marital status" value={p.marital_status} />
                        <Row label="Occupation" value={p.occupation} />
                        <Row label="Education level" value={p.education_level} />
                        <Row label="Preferred language" value={p.language} />
                        <Row label="Blood group" value={p.blood_group} />
                    </dl>
                </Section>

                <Section title="Address">
                    <dl className="space-y-4">
                        <Row label="Location" value={locationPath.map((l) => l.name).join(' › ')} />
                        <Row label="Landmark" value={p.landmark} />
                    </dl>
                </Section>

                <Section title="Next of kin">
                    <dl className="grid grid-cols-2 gap-4">
                        <Row label="Name" value={p.nok_name} />
                        <Row label="Relationship" value={p.nok_relationship} />
                        <Row label="Phone" value={p.nok_phone} />
                    </dl>
                    {can('B1.5.view') && (
                        <div className="mt-4 border-t pt-3">
                            <Link href={url(`patients/${p.id}/contacts`)}
                                className="text-xs text-[#0d4f43] hover:underline">
                                Manage contacts, guardians & guarantors →
                            </Link>
                        </div>
                    )}
                </Section>

                <Section title="Classification & history">
                    <dl className="grid grid-cols-2 gap-4">
                        <Row label="Patient category" value={
                            can('B1.9.view') ? (
                                <Link href={url(`patients/${p.id}/category`)} className="text-[#0d4f43] hover:underline">
                                    {p.category ?? '—'}
                                </Link>
                            ) : p.category
                        } />
                        <Row label="Referral source" value={p.referral_source} />
                        <Row label="Registered" value={formatDateTime(p.registered_at)} />
                        <Row label="Merged into" value={p.merged_into ? `${p.merged_into.mrn} — ${p.merged_into.name}` : null} />
                    </dl>
                    {p.merged_from?.length > 0 && (
                        <div className="mt-4 border-t pt-3">
                            <p className="mb-1 text-xs font-medium text-muted-foreground">Merged-from records</p>
                            {p.merged_from.map((m) => (
                                <p key={m.id} className="text-sm">{m.mrn} — {m.name}</p>
                            ))}
                        </div>
                    )}
                </Section>

                <Section title="Change history">
                    {history.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No changes recorded yet.</p>
                    ) : (
                        <ul className="space-y-3">
                            {history.map((h, i) => (
                                <li key={i} className="border-b pb-3 text-sm last:border-0">
                                    <div className="flex items-center gap-2">
                                        <Clock className="h-3.5 w-3.5 text-muted-foreground" />
                                        <Badge variant="outline">{h.action}</Badge>
                                        <span className="text-muted-foreground">{h.user ?? 'system'}</span>
                                        <span className="ml-auto text-xs text-muted-foreground">{formatDateTime(h.at)}</span>
                                    </div>
                                    {h.reason && <p className="mt-1 text-xs text-muted-foreground">{h.reason}</p>}
                                    {h.changes?.length > 0 && (
                                        <dl className="mt-1.5 space-y-0.5 pl-5 text-xs">
                                            {h.changes.map((c) => (
                                                <div key={c.field}>
                                                    <span className="font-medium">{c.field}:</span>{' '}
                                                    <span className="text-muted-foreground">{c.old ?? '—'}</span>
                                                    {' → '}
                                                    <span>{c.new ?? '—'}</span>
                                                </div>
                                            ))}
                                        </dl>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            </div>

            <Dialog open={confirmDelete} onOpenChange={setConfirmDelete}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Delete patient {p.mrn}?</DialogTitle>
                        <DialogDescription>
                            “{p.full_name}” will be soft-deleted. Referenced records keep their
                            links; the patient can be restored by a user with the void permission.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmDelete(false)}>Cancel</Button>
                        <Button
                            variant="destructive"
                            onClick={() => router.delete(url(`patients/${p.id}`), { onFinish: () => setConfirmDelete(false) })}
                        >
                            Delete patient
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
