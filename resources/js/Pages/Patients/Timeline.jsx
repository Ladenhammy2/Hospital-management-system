import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import {
    Activity, CalendarClock, ClipboardList, FileText, FlaskConical,
    HeartPulse, History as HistoryIcon, Pill, ScanLine, Scissors,
    Send, Stamp, Stethoscope, Syringe, Ticket, TriangleAlert,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { PatientSearch } from '@/src/components/medical/patient';
import { Badge } from '@/src/components/ui/badges';
import { EmptyState } from '@/src/components/ui/feedback';
import { formatDate, formatTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const KINDS = {
    visit: { icon: Ticket, label: 'Visit', tone: 'bg-slate-100 text-slate-600 border-slate-200' },
    encounter: { icon: Stethoscope, label: 'Consult', tone: 'bg-teal-50 text-teal-700 border-teal-200' },
    note: { icon: FileText, label: 'Note', tone: 'bg-slate-50 text-slate-600 border-slate-200' },
    diagnosis: { icon: ClipboardList, label: 'Diagnosis', tone: 'bg-indigo-50 text-indigo-700 border-indigo-200' },
    prescription: { icon: Pill, label: 'Rx', tone: 'bg-violet-50 text-violet-700 border-violet-200' },
    lab: { icon: FlaskConical, label: 'Lab', tone: 'bg-amber-50 text-amber-700 border-amber-200' },
    imaging: { icon: ScanLine, label: 'Imaging', tone: 'bg-sky-50 text-sky-700 border-sky-200' },
    procedure: { icon: Scissors, label: 'Procedure', tone: 'bg-rose-50 text-rose-700 border-rose-200' },
    referral: { icon: Send, label: 'Referral', tone: 'bg-blue-50 text-blue-700 border-blue-200' },
    certificate: { icon: Stamp, label: 'Certificate', tone: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    followup: { icon: CalendarClock, label: 'Follow-up', tone: 'bg-orange-50 text-orange-700 border-orange-200' },
    vitals: { icon: HeartPulse, label: 'Vitals', tone: 'bg-red-50 text-red-600 border-red-200' },
    allergy: { icon: TriangleAlert, label: 'Allergy', tone: 'bg-red-50 text-red-700 border-red-200' },
    condition: { icon: Activity, label: 'Condition', tone: 'bg-amber-50 text-amber-700 border-amber-200' },
    nursing: { icon: FileText, label: 'Nursing', tone: 'bg-cyan-50 text-cyan-700 border-cyan-200' },
    vaccination: { icon: Syringe, label: 'Vaccination', tone: 'bg-teal-50 text-teal-700 border-teal-200' },
};

const STATUS_TONES = {
    active: 'bg-emerald-50 text-emerald-700', open: 'bg-emerald-50 text-emerald-700',
    booked: 'bg-sky-50 text-sky-700', sent: 'bg-sky-50 text-sky-700',
    issued: 'bg-emerald-50 text-emerald-700', signed: 'bg-emerald-50 text-emerald-700',
    final: 'bg-emerald-50 text-emerald-700', done: 'bg-emerald-50 text-emerald-700',
    completed: 'bg-emerald-50 text-emerald-700', closed: 'bg-slate-100 text-slate-600',
    planned: 'bg-amber-50 text-amber-700', draft: 'bg-amber-50 text-amber-700',
    ordered: 'bg-amber-50 text-amber-700', scheduled: 'bg-amber-50 text-amber-700',
    cancelled: 'bg-rose-50 text-rose-600', withdrawn: 'bg-rose-50 text-rose-600',
    resolved: 'bg-slate-100 text-slate-500', controlled: 'bg-sky-50 text-sky-700',
    in_consultation: 'bg-teal-50 text-teal-700', waiting: 'bg-amber-50 text-amber-700',
};

function Stat({ label, value }) {
    return (
        <div className="rounded-md border bg-muted/30 px-4 py-2 text-center">
            <div className="text-lg font-semibold">{value}</div>
            <div className="text-[11px] uppercase tracking-wide text-muted-foreground">{label}</div>
        </div>
    );
}

/** B5.13 — the longitudinal clinical record: every artifact from every
 *  encounter on one chronological spine. Read-only — each row points
 *  back at the real document; nothing here mutates state. */
export default function Timeline({ patient, events, stats }) {
    const [results, setResults] = useState([]);
    const [filter, setFilter] = useState('all');

    const search = async (q) => {
        const res = await fetch(url(`patients/timeline/search?q=${encodeURIComponent(q)}`));
        const json = await res.json();
        setResults(json.rows ?? []);
    };

    const openPatient = (p) =>
        router.get(url('patients/timeline'), { patient: p.id }, { preserveState: false });

    const filtered = useMemo(
        () => (filter === 'all' ? events : events.filter((e) => e.kind === filter)),
        [events, filter],
    );

    // Group the stream into days — the spine's first-level divider.
    const days = useMemo(() => {
        const out = [];
        for (const e of filtered) {
            const day = e.at ? e.at.slice(0, 10) : 'undated';
            const last = out[out.length - 1];
            if (last && last.day === day) last.events.push(e);
            else out.push({ day, events: [e] });
        }
        return out;
    }, [filtered]);

    const kindCounts = useMemo(() => {
        const m = {};
        for (const e of events) m[e.kind] = (m[e.kind] ?? 0) + 1;
        return m;
    }, [events]);

    return (
        <AppLayout>
            <div className="mx-auto max-w-4xl space-y-6 p-6">
                <div className="flex items-center justify-between">
                    <h1 className="flex items-center gap-2 text-xl font-semibold">
                        <HistoryIcon className="h-5 w-5 text-primary" /> Patient Timeline
                    </h1>
                    {patient && (
                        <Link href={url(`visits/history?patient=${patient.id}`)}
                            className="text-xs text-primary hover:underline">
                            Visit ledger (B3.5) →
                        </Link>
                    )}
                </div>

                {/* Patient picker — same widget as B3.5's ledger. */}
                <Section className="p-4">
                    <PatientSearch
                        onSearch={search}
                        results={results}
                        onSelect={openPatient}
                        placeholder="Search patient by MRN, name or phone…"
                    />
                </Section>

                {patient && (
                    <>
                        {/* Header — identity + the warnings the record orbits (C-1). */}
                        <Section>
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                <div>
                                    <div className="text-lg font-semibold">{patient.name}</div>
                                    <div className="text-sm text-muted-foreground">
                                        {patient.mrn} · {patient.sex} · {patient.age}
                                        {patient.blood_group ? ` · ${patient.blood_group}` : ''}
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <Stat label="Visits" value={stats.visits} />
                                    <Stat label="Events" value={stats.events} />
                                    <Stat label="Diagnoses" value={stats.diagnoses} />
                                    <Stat label="Documents" value={stats.documents} />
                                </div>
                            </div>
                            {patient.allergies.length > 0 && (
                                <div className="mt-3 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
                                    <span className="font-semibold">ALLERGIES: </span>
                                    {patient.allergies.map((a) => `${a.allergen}${a.severity ? ` (${a.severity})` : ''}`).join(', ')}
                                </div>
                            )}
                            {patient.conditions.length > 0 && (
                                <div className="mt-2 flex flex-wrap gap-1.5">
                                    {patient.conditions.map((c, i) => (
                                        <Badge key={i} variant="secondary" className="bg-amber-50 text-amber-700">
                                            {c.name}{c.status && c.status !== 'active' ? ` · ${c.status}` : ''}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                        </Section>

                        {/* Kind filter — quick narrowing without leaving the spine. */}
                        <div className="flex flex-wrap gap-1.5">
                            <button onClick={() => setFilter('all')}
                                className={cn('rounded-full border px-3 py-1 text-xs',
                                    filter === 'all' ? 'border-primary bg-primary/10 font-medium text-primary' : 'text-muted-foreground hover:bg-muted')}>
                                All ({events.length})
                            </button>
                            {Object.entries(KINDS).filter(([k]) => kindCounts[k]).map(([k, cfg]) => (
                                <button key={k} onClick={() => setFilter(k)}
                                    className={cn('rounded-full border px-3 py-1 text-xs',
                                        filter === k ? 'border-primary bg-primary/10 font-medium text-primary' : 'text-muted-foreground hover:bg-muted')}>
                                    {cfg.label} ({kindCounts[k]})
                                </button>
                            ))}
                        </div>

                        {/* The spine — day groups, newest first, events top-down. */}
                        {days.length === 0 ? (
                            <EmptyState title="Nothing on record yet"
                                description="No clinical events match this filter for the selected patient." />
                        ) : days.map((g) => (
                            <section key={g.day}>
                                <div className="mb-2 flex items-center gap-3">
                                    <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                        {g.day === 'undated' ? 'Undated' : formatDate(g.day)}
                                    </span>
                                    <div className="h-px flex-1 bg-border" />
                                </div>
                                <div className="space-y-2">
                                    {g.events.map((e, i) => {
                                        const cfg = KINDS[e.kind] ?? KINDS.note;
                                        const Icon = cfg.icon;
                                        return (
                                            <div key={i} className={cn('flex gap-3 rounded-lg border bg-white p-3 shadow-sm', cfg.tone.split(' ')[2])}>
                                                <div className={cn('flex h-8 w-8 shrink-0 items-center justify-center rounded-md border', cfg.tone)}>
                                                    <Icon className="h-4 w-4" />
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                        <span className="text-[11px] tabular-nums text-muted-foreground">
                                                            {e.at ? formatTime(e.at) : '—'}
                                                        </span>
                                                        <span className="text-sm font-medium">{e.title}</span>
                                                        {e.status && (
                                                            <span className={cn('rounded-full px-1.5 py-0.5 text-[10px] font-medium', STATUS_TONES[e.status] ?? 'bg-slate-100 text-slate-600')}>
                                                                {e.status.replaceAll('_', ' ')}
                                                            </span>
                                                        )}
                                                    </div>
                                                    {e.detail && (
                                                        <div className="mt-0.5 truncate text-xs text-muted-foreground" title={e.detail}>
                                                            {e.detail}
                                                        </div>
                                                    )}
                                                    <div className="mt-1 flex flex-wrap gap-x-3 text-[11px] text-muted-foreground">
                                                        {e.actor && <span>by {e.actor}</span>}
                                                        {e.visit && (
                                                            <Link href={url(`visits/${e.visit.id}/consult`)}
                                                                className="text-primary hover:underline">
                                                                {e.visit.visit_number}
                                                            </Link>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        ))
                        }
                    </>
                )}

                {!patient && (
                    <EmptyState icon={HistoryIcon} title="Pick a patient"
                        description="The longitudinal record renders every visit, diagnosis, order and document for the patient on one timeline." />
                )}
            </div>
        </AppLayout>
    );
}
