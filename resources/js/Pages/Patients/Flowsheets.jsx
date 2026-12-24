import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Activity, Baby, ClipboardList, LineChart, Plus } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { DataTable } from '@/src/components/data-display/data-table';
import { EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const inputClass = 'h-9 w-full rounded-md border border-input bg-white px-3 text-sm shadow-sm';

const KIND_ICON = { growth: Baby, anc: Activity, chronic: LineChart };

/** B5.14 — the patient's flowsheets: growth / ANC / chronic frames
 *  over vital readings. One active frame per kind (D-9); closing is
 *  terminal with a reason. Readings ride the B4.1 vitals contract —
 *  a live visit is required to capture. */
export default function Flowsheets({ patient, flowsheets, kinds }) {
    const { can } = usePermissions();
    const [opening, setOpening] = useState(null); // kind config | null
    const [form, setForm] = useState({});
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const openDialog = (k) => {
        setOpening(k);
        setForm({ kind: k.kind, title: '', lmp: '', edd: '', gravida: '', para: '', diagnosis_id: '' });
        setErrors({});
    };

    const submit = () => {
        setSaving(true);
        router.post(url(`patients/${patient.id}/flowsheets`), form, {
            preserveScroll: true,
            onError: (e) => setErrors(e),
            onSuccess: () => setOpening(null),
            onFinish: () => setSaving(false),
        });
    };

    const columns = [
        { accessorKey: 'kind_label', header: 'Kind', cell: ({ row }) => {
            const Icon = KIND_ICON[row.original.kind] ?? ClipboardList;
            return <span className="flex items-center gap-2"><Icon className="h-4 w-4 text-muted-foreground" />{row.original.kind_label}</span>;
        } },
        { accessorKey: 'title', header: 'Title' },
        { accessorKey: 'status', header: 'Status', cell: ({ getValue }) => (
            <Badge variant={getValue() === 'active' ? 'success' : 'secondary'}>{getValue()}</Badge>
        ) },
        { accessorKey: 'opened_at', header: 'Opened', cell: ({ row }) => (
            <span>{formatDate(row.original.opened_at)} <span className="text-xs text-muted-foreground">by {row.original.opened_by ?? '—'}</span></span>
        ) },
        { accessorKey: 'readings_count', header: 'Sessions' },
        { accessorKey: 'closed_at', header: 'Closed', cell: ({ row }) => row.original.closed_at ? (
            <span>{formatDate(row.original.closed_at)} <span className="text-xs text-muted-foreground">— {row.original.close_reason}</span></span>
        ) : '—' },
        { id: 'actions', header: '', cell: ({ row }) => (
            <Button size="sm" variant="outline" asChild>
                <Link href={url(`patients/${patient.id}/flowsheets/${row.original.id}`)}>Open</Link>
            </Button>
        ) },
    ];

    return (
        <AppLayout
            title="Flowsheets"
            description={`B5.14 — ${patient.name} · ${patient.mrn} · ${patient.age_label} · ${patient.sex ?? ''}`}
            breadcrumbs={[{ label: 'Patients', href: url('patients') }, { label: patient.mrn, href: url(`patients/${patient.id}`) }, { label: 'Flowsheets' }]}
        >
            {/* Kind cards — open a new frame */}
            {can('B5.14.create') && (
                <div className="mb-5 grid gap-3 sm:grid-cols-3">
                    {kinds.map((k) => {
                        const Icon = KIND_ICON[k.kind] ?? ClipboardList;
                        return (
                            <div key={k.kind} className="rounded-lg border bg-white p-4 shadow-sm">
                                <div className="mb-1 flex items-center gap-2 font-medium">
                                    <Icon className="h-4 w-4 text-muted-foreground" />{k.label}
                                    {k.has_active && <Badge variant="success">active</Badge>}
                                </div>
                                <p className="mb-3 text-xs text-muted-foreground">{k.hint}</p>
                                <Button size="sm" variant={k.has_active ? 'secondary' : 'outline'} disabled={k.has_active}
                                    onClick={() => openDialog(k)}>
                                    <Plus className="h-4 w-4" /> {k.has_active ? 'Already open' : `Open ${k.label}`}
                                </Button>
                            </div>
                        );
                    })}
                </div>
            )}

            <Section title="Flowsheets" description="Recorded frames for this patient — open first, then closed.">
                {flowsheets.length === 0 ? (
                    <EmptyState icon={ClipboardList} title="No flowsheets"
                        description="Open a growth, ANC or chronic frame to start tracking readings longitudinally." />
                ) : (
                    <DataTable columns={columns} data={flowsheets} globalFilterPlaceholder="Search flowsheets…" />
                )}
            </Section>

            {/* Open flowsheet */}
            <Dialog open={Boolean(opening)} onOpenChange={(o) => !o && setOpening(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Open {opening?.label} flowsheet</DialogTitle>
                        <DialogDescription>{opening?.hint}</DialogDescription>
                    </DialogHeader>
                    <FormField label="Title (optional)" error={errors.title}>
                        <input className={inputClass} placeholder={opening?.label}
                            value={form.title ?? ''} onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))} />
                    </FormField>

                    {opening?.kind === 'anc' && (
                        <div className="grid grid-cols-2 gap-3">
                            <FormField label="Last menstrual period" required error={errors.lmp}>
                                <input type="date" className={inputClass}
                                    value={form.lmp ?? ''} onChange={(e) => setForm((f) => ({ ...f, lmp: e.target.value }))} />
                            </FormField>
                            <FormField label="EDD (derived if blank)" error={errors.edd}>
                                <input type="date" className={inputClass}
                                    value={form.edd ?? ''} onChange={(e) => setForm((f) => ({ ...f, edd: e.target.value }))} />
                            </FormField>
                            <FormField label="Gravida" error={errors.gravida}>
                                <input type="number" min="0" max="30" className={inputClass}
                                    value={form.gravida ?? ''} onChange={(e) => setForm((f) => ({ ...f, gravida: e.target.value }))} />
                            </FormField>
                            <FormField label="Para" error={errors.para}>
                                <input type="number" min="0" max="30" className={inputClass}
                                    value={form.para ?? ''} onChange={(e) => setForm((f) => ({ ...f, para: e.target.value }))} />
                            </FormField>
                        </div>
                    )}

                    {opening?.kind === 'chronic' && (
                        <FormField label="Linked diagnosis ID (optional)" error={errors.diagnosis_id}>
                            <input type="number" min="1" className={inputClass} placeholder="diagnosis id from a past visit"
                                value={form.diagnosis_id ?? ''} onChange={(e) => setForm((f) => ({ ...f, diagnosis_id: e.target.value }))} />
                        </FormField>
                    )}

                    <p className="text-xs text-muted-foreground">
                        One active {opening?.label} frame per patient — an existing one must close first.
                    </p>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setOpening(null)}>Cancel</Button>
                        <Button onClick={submit} disabled={saving || (opening?.kind === 'anc' && !form.lmp)}>Open flowsheet</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
