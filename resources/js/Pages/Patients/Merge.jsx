import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeftRight, GitMerge, Search } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import { Input } from '@/src/components/ui/inputs';
import { formatDate, formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const FIELDS = [
    ['mrn', 'MRN'],
    ['name', 'Name'],
    ['dob', 'Date of birth'],
    ['age', 'Age'],
    ['gender', 'Sex'],
    ['phone', 'Phone'],
    ['email', 'Email'],
    ['identity', 'ID'],
    ['category', 'Category'],
    ['location', 'Location'],
    ['nok', 'Next of kin'],
    ['branch', 'Registered at'],
    ['registered_at', 'Registered on'],
];

function Row({ label, keep, drop }) {
    const same = (keep ?? null) === (drop ?? null);
    return (
        <tr className="border-b last:border-0">
            <td className="py-2 pr-3 text-xs font-medium text-muted-foreground">{label}</td>
            <td className={cn('py-2 pr-3 text-sm', !same && 'font-medium')}>{keep ?? <span className="text-muted-foreground">—</span>}</td>
            <td className={cn('py-2 text-sm', !same && 'font-medium')}>{drop ?? <span className="text-muted-foreground">—</span>}</td>
        </tr>
    );
}

/** Patient picker: debounced search against the merge-search feed. */
function Picker({ label, selected, onSelect, exclude }) {
    const [q, setQ] = useState('');
    const [rows, setRows] = useState([]);
    const [open, setOpen] = useState(false);
    const timer = useRef(null);

    useEffect(() => {
        clearTimeout(timer.current);
        if (q.trim().length < 2) { setRows([]); return; }
        timer.current = setTimeout(async () => {
            const res = await fetch(url(`patients/merge/search?q=${encodeURIComponent(q)}`));
            const data = await res.json();
            setRows((data.rows ?? []).filter((r) => r.id !== exclude));
            setOpen(true);
        }, 250);
        return () => clearTimeout(timer.current);
    }, [q, exclude]);

    if (selected) {
        return (
            <div className="rounded-md border bg-gray-50/60 px-4 py-3">
                <div className="flex items-start justify-between gap-2">
                    <div>
                        <p className="font-medium">{selected.name}</p>
                        <p className="text-sm text-muted-foreground">{selected.mrn}</p>
                    </div>
                    <Button variant="outline" size="sm" onClick={() => onSelect(null)}>Change</Button>
                </div>
            </div>
        );
    }

    return (
        <div className="relative">
            <div className="relative">
                <Search className="absolute left-3 top-2.5 h-4 w-4 text-muted-foreground" />
                <Input
                    className="pl-9"
                    placeholder={`${label} — search MRN, name or phone…`}
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    onFocus={() => rows.length && setOpen(true)}
                />
            </div>
            {open && rows.length > 0 && (
                <ul className="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-md border bg-white shadow-lg">
                    {rows.map((r) => (
                        <li key={r.id}>
                            <button
                                type="button"
                                className="w-full px-3 py-2 text-left text-sm hover:bg-gray-50"
                                onClick={() => { setOpen(false); setQ(''); onSelect(r); }}
                            >
                                <span className="font-medium">{r.name}</span>
                                <span className="ml-2 text-muted-foreground">
                                    {r.mrn}{r.dob ? ` · ${formatDate(r.dob)}` : ''}{r.phone ? ` · ${r.phone}` : ''}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** B1.4 — merge workspace: pick two records, choose the survivor,
 *  confirm. The loser is flagged merged_into and retired. keep/drop
 *  are server-rendered full cards; picks reload the page with both
 *  ids so the comparison always shows complete data. */
export default function Merge({ keep = null, drop = null }) {
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const select = (side, r) => {
        router.get(url('patients/merge'), {
            keep: side === 'keep' ? (r?.id ?? '') : (keep?.id ?? ''),
            drop: side === 'drop' ? (r?.id ?? '') : (drop?.id ?? ''),
        }, { preserveState: true, preserveScroll: true });
    };

    const submit = () => {
        setBusy(true);
        router.post(url('patients/merge'),
            { keep_id: keep.id, drop_id: drop.id, reason },
            { onError: setErrors, onFinish: () => setBusy(false) });
    };

    const display = (p, key) => {
        if (!p) return null;
        if (key === 'registered_at') return p[key] ? formatDateTime(p[key]) : null;
        if (key === 'dob') return p[key] ? formatDate(p[key]) + (p.dob_estimated ? ' (est.)' : '') : null;
        return p[key];
    };

    return (
        <AppLayout
            title="Merge patient records"
            description="The surviving record keeps its MRN and absorbs the other — missing details are filled in, never overwritten. The loser is retired, not deleted."
            breadcrumbs={[
                { label: 'Patients', href: url('patients') },
                { label: 'Duplicates & merge', href: url('patients/duplicates') },
                { label: 'Merge' },
            ]}
        >
            <div className="max-w-4xl space-y-6">
                <section className="rounded-lg border bg-white p-6 shadow-sm">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <p className="mb-2 text-sm font-semibold text-emerald-700">Surviving record</p>
                            <Picker label="Keep" selected={keep} exclude={drop?.id}
                                onSelect={(r) => select('keep', r)} />
                        </div>
                        <div>
                            <p className="mb-2 text-sm font-semibold text-red-700">Record to retire</p>
                            <Picker label="Retire" selected={drop} exclude={keep?.id}
                                onSelect={(r) => select('drop', r)} />
                        </div>
                    </div>
                </section>

                {keep && drop && (
                    <section className="rounded-lg border bg-white p-6 shadow-sm">
                        <div className="mb-4 flex items-center justify-between">
                            <h2 className="text-sm font-semibold">Side-by-side</h2>
                            <Button variant="outline" size="sm" onClick={() => {
                                router.get(url('patients/merge'), { keep: drop.id, drop: keep.id }, { preserveScroll: true });
                            }}>
                                <ArrowLeftRight className="h-4 w-4" /> Swap survivor
                            </Button>
                        </div>
                        <table className="w-full">
                            <thead>
                                <tr className="border-b text-left text-xs">
                                    <th className="w-40 py-2 pr-3" />
                                    <th className="py-2 pr-3 text-emerald-700">Keeps: {keep.mrn}</th>
                                    <th className="py-2 text-red-700">Retires: {drop.mrn}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {FIELDS.map(([key, label]) => (
                                    <Row key={key} label={label}
                                        keep={display(keep, key)} drop={display(drop, key)} />
                                ))}
                            </tbody>
                        </table>
                        {(keep.merged || drop.merged) && (
                            <p className="mt-3 text-sm text-red-700">
                                A record that is already merged cannot take part in a new merge.
                            </p>
                        )}
                        <div className="mt-4 border-t pt-4">
                            <label className="mb-1 block text-xs font-medium text-muted-foreground">
                                Merge reason (optional — written to the audit trail)
                            </label>
                            <Input value={reason} onChange={(e) => setReason(e.target.value)}
                                placeholder="e.g. registered twice at reception" />
                        </div>
                        {Object.values(errors).map((e, i) => (
                            <p key={i} className="mt-2 text-sm text-red-700">{e}</p>
                        ))}
                        <div className="mt-4 flex items-center gap-3">
                            <Button onClick={submit} disabled={busy || keep.merged || drop.merged}>
                                <GitMerge className="h-4 w-4" />
                                {busy ? 'Merging…' : `Merge ${drop.mrn} into ${keep.mrn}`}
                            </Button>
                            <Badge variant="outline">Audited on both records</Badge>
                        </div>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
