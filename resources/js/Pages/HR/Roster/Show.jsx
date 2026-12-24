import { Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Archive, ArrowLeft, Download, Eraser, RotateCcw, Save, Send, Trash2, Undo2 } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { Alert, EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_VARIANT = { draft: 'secondary', published: 'success', archived: 'warning' };
const COLOUR = {
    gray: 'bg-gray-100 text-gray-800 border-gray-300',
    blue: 'bg-blue-100 text-blue-800 border-blue-300',
    green: 'bg-emerald-100 text-emerald-800 border-emerald-300',
    amber: 'bg-amber-100 text-amber-800 border-amber-300',
    red: 'bg-red-100 text-red-800 border-red-300',
    purple: 'bg-purple-100 text-purple-800 border-purple-300',
};
const colourOf = (c) => COLOUR[c] ?? COLOUR.blue;
const key = (staffId, date) => `${staffId}|${date}`;

/** B13.3 — scheduling grid. Pick a shift (or the eraser) from the
 *  palette, click cells to stage changes, then save the batch. Cells
 *  on approved leave are locked; pending leave is outlined. Only a
 *  draft is editable — publish, reopen and archive drive the lifecycle. */
export default function RosterShow({ roster, matrix, shiftDefinitions }) {
    const { can } = usePermissions();
    const editable = roster.status === 'draft' && can('B13.3.create');
    const [brush, setBrush] = useState(shiftDefinitions[0]?.id ?? 'clear');
    const [staged, setStaged] = useState({}); // key -> shift_definition_id | null
    const [saving, setSaving] = useState(false);
    const [dialog, setDialog] = useState(null); // 'reopen' | 'discard'
    const [reason, setReason] = useState('');

    const defsById = useMemo(() => Object.fromEntries(shiftDefinitions.map((d) => [d.id, d])), [shiftDefinitions]);
    const stagedCount = Object.keys(staged).length;

    const clickCell = (staffId, date) => {
        if (!editable) return;
        if (matrix.leave?.[staffId]?.[date]?.status === 'approved') return;
        const k = key(staffId, date);
        const current = matrix.cells?.[staffId]?.[date]?.shift_definition_id ?? null;
        const next = brush === 'clear' ? null : brush;
        setStaged((s) => {
            const copy = { ...s };
            if (next === current) delete copy[k]; else copy[k] = next;
            return copy;
        });
    };

    const save = () => {
        const entries = Object.entries(staged).map(([k, v]) => {
            const [staff_id, date] = k.split('|');
            return { staff_id: Number(staff_id), date, shift_definition_id: v };
        });
        setSaving(true);
        router.post(url(`hr/roster/${roster.id}/shifts`), { entries }, {
            preserveScroll: true,
            onSuccess: () => setStaged({}),
            onFinish: () => setSaving(false),
        });
    };

    const post = (path, data = {}, opts = {}) => router.post(url(`hr/roster/${roster.id}/${path}`), data, { preserveScroll: true, ...opts });

    const confirmDialog = () => {
        if (dialog === 'reopen') {
            post('reopen', { reason }, { onSuccess: () => setDialog(null) });
        } else if (dialog === 'discard') {
            router.delete(url(`hr/roster/${roster.id}`), { data: { reason } });
        }
    };

    const renderCell = (staffId, date) => {
        const k = key(staffId, date);
        const leave = matrix.leave?.[staffId]?.[date];
        const hasStaged = Object.prototype.hasOwnProperty.call(staged, k);
        const saved = matrix.cells?.[staffId]?.[date];
        const defId = hasStaged ? staged[k] : saved?.shift_definition_id ?? null;
        const def = defId ? defsById[defId] ?? saved : null;

        if (leave?.status === 'approved') {
            return <span className="block rounded bg-slate-200 px-1 text-[10px] font-semibold text-slate-600" title={`${leave.type} (approved)`}>LV</span>;
        }
        return (
            <span
                className={`block rounded border px-1 text-[10px] font-semibold ${def ? colourOf(def.colour) : 'border-transparent text-muted-foreground'} ${hasStaged ? 'ring-2 ring-primary ring-offset-1' : ''} ${leave?.status === 'pending' ? 'outline outline-1 outline-dashed outline-amber-500' : ''}`}
                title={leave ? `${leave.type} (pending)` : def?.name ?? ''}
            >
                {def?.code ?? '·'}
            </span>
        );
    };

    return (
        <AppLayout
            title={roster.title}
            description={`B13.3 — ${roster.department} · ${roster.period_month}`}
            breadcrumbs={[{ label: 'HR' }, { label: 'Duty Roster', href: url('hr/roster') }, { label: roster.period_month }]}
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link href={url('hr/roster')}><ArrowLeft className="mr-1 h-4 w-4" /> Rosters</Link>
                    </Button>
                    {can('B13.3.export') && (
                        <Button variant="outline" size="sm" onClick={() => { window.location.href = url(`hr/roster/${roster.id}/export`); }}>
                            <Download className="mr-1 h-4 w-4" /> Export
                        </Button>
                    )}
                    {roster.status === 'draft' && can('B13.3.edit') && (
                        <Button size="sm" onClick={() => post('publish')} disabled={stagedCount > 0 || matrix.shift_count === 0}
                            title={stagedCount > 0 ? 'Save staged changes first' : ''}>
                            <Send className="mr-1 h-4 w-4" /> Publish
                        </Button>
                    )}
                    {roster.status === 'published' && can('B13.3.edit') && (
                        <>
                            <Button size="sm" variant="outline" onClick={() => { setDialog('reopen'); setReason(''); }}>
                                <RotateCcw className="mr-1 h-4 w-4" /> Reopen
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => post('archive')}>
                                <Archive className="mr-1 h-4 w-4" /> Archive
                            </Button>
                        </>
                    )}
                    {roster.status === 'draft' && can('B13.3.void') && (
                        <Button size="sm" variant="destructive" onClick={() => { setDialog('discard'); setReason(''); }}>
                            <Trash2 className="mr-1 h-4 w-4" /> Discard
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-4 flex flex-wrap items-center gap-3 text-sm">
                <Badge variant={STATUS_VARIANT[roster.status] ?? 'secondary'}>{roster.status}</Badge>
                {roster.published_at && (
                    <span className="text-muted-foreground">Published {formatDateTime(roster.published_at)} by {roster.published_by}</span>
                )}
                {roster.created_by && <span className="text-muted-foreground">· Created by {roster.created_by}</span>}
            </div>

            <div className="mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard title="Staff on grid" value={matrix.staff.length} />
                <StatCard title="Rostered shifts" value={matrix.shift_count} />
                <StatCard title="Unsaved changes" value={stagedCount} />
            </div>

            {roster.status !== 'draft' && (
                <Alert variant="secondary" className="mb-4">
                    This roster is {roster.status} — cells are read-only.{roster.status === 'published' ? ' Reopen it to make corrections.' : ''}
                </Alert>
            )}

            {editable && (
                <Section title="Shift palette" description="Pick a shift, then click cells. Click a staged cell again with the same brush to undo it." className="mb-4">
                    <div className="flex flex-wrap items-center gap-2">
                        {shiftDefinitions.map((d) => (
                            <button key={d.id} type="button" onClick={() => setBrush(d.id)}
                                className={`rounded border px-2.5 py-1 text-xs font-semibold ${colourOf(d.colour)} ${brush === d.id ? 'ring-2 ring-primary ring-offset-1' : ''}`}>
                                {d.code} <span className="font-normal">· {d.name} {d.start_time?.slice(0, 5)}–{d.end_time?.slice(0, 5)}</span>
                            </button>
                        ))}
                        <button type="button" onClick={() => setBrush('clear')}
                            className={`flex items-center gap-1 rounded border border-dashed px-2.5 py-1 text-xs ${brush === 'clear' ? 'ring-2 ring-primary ring-offset-1' : ''}`}>
                            <Eraser className="h-3.5 w-3.5" /> Clear
                        </button>
                        <div className="ml-auto flex items-center gap-2">
                            <Button size="sm" variant="outline" disabled={!stagedCount} onClick={() => setStaged({})}>
                                <Undo2 className="mr-1 h-4 w-4" /> Discard changes
                            </Button>
                            <Button size="sm" disabled={!stagedCount || saving} onClick={save}>
                                <Save className="mr-1 h-4 w-4" /> Save {stagedCount ? `(${stagedCount})` : ''}
                            </Button>
                        </div>
                    </div>
                    {shiftDefinitions.length === 0 && (
                        <p className="mt-2 text-xs text-muted-foreground">No active shift definitions for this facility — add them under HR › Shift Definitions.</p>
                    )}
                </Section>
            )}

            <Section title="Schedule" description="LV = approved leave (locked) · dashed outline = pending leave · shaded columns = weekend / holiday.">
                {matrix.staff.length === 0 ? (
                    <EmptyState title="No staff" description="No active staff are assigned to this department at this facility." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full border-collapse text-center text-xs">
                            <thead>
                                <tr className="border-b">
                                    <th className="sticky left-0 z-10 min-w-[180px] bg-white py-2 pr-3 text-left font-medium text-muted-foreground">Staff</th>
                                    {matrix.days.map((d) => (
                                        <th key={d.date} title={d.holiday ?? ''}
                                            className={`min-w-[34px] px-0.5 py-1 font-normal ${d.holiday ? 'bg-red-50 text-red-700' : d.weekend ? 'bg-muted/60' : ''}`}>
                                            <div className="text-[10px] text-muted-foreground">{d.weekday.slice(0, 2)}</div>
                                            <div className="font-semibold">{d.day}</div>
                                        </th>
                                    ))}
                                    <th className="px-2 font-medium text-muted-foreground">Σ</th>
                                </tr>
                            </thead>
                            <tbody>
                                {matrix.staff.map((s) => (
                                    <tr key={s.id} className="border-b last:border-0 hover:bg-muted/30">
                                        <td className="sticky left-0 z-10 bg-white py-1.5 pr-3 text-left">
                                            <div className="font-medium">{s.name}</div>
                                            <div className="text-[10px] text-muted-foreground">{s.code}{s.designation ? ` · ${s.designation}` : ''}</div>
                                        </td>
                                        {matrix.days.map((d) => (
                                            <td key={d.date}
                                                onClick={() => clickCell(s.id, d.date)}
                                                className={`px-0.5 py-1 ${editable ? 'cursor-pointer' : ''} ${d.holiday ? 'bg-red-50/60' : d.weekend ? 'bg-muted/40' : ''}`}>
                                                {renderCell(s.id, d.date)}
                                            </td>
                                        ))}
                                        <td className="px-2 font-mono text-muted-foreground">{s.shift_count}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t">
                                    <td className="sticky left-0 bg-white py-1.5 pr-3 text-left text-[11px] font-medium text-muted-foreground">Coverage</td>
                                    {matrix.days.map((d) => {
                                        const cov = matrix.coverage?.[d.date] ?? {};
                                        return (
                                            <td key={d.date} className="px-0.5 py-1 align-top text-[9px] leading-tight text-muted-foreground">
                                                {Object.entries(cov).map(([code, n]) => <div key={code}>{code}:{n}</div>)}
                                            </td>
                                        );
                                    })}
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                )}
            </Section>

            <Dialog open={Boolean(dialog)} onOpenChange={(o) => !o && setDialog(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{dialog === 'reopen' ? 'Reopen roster' : 'Discard draft roster'}</DialogTitle>
                        <DialogDescription>
                            {dialog === 'reopen'
                                ? 'Returns the roster to draft for corrections. Refused once attendance has been recorded against it.'
                                : 'The draft and its cells are removed from use (soft-deleted, audited).'}
                        </DialogDescription>
                    </DialogHeader>
                    <FormField label="Reason" required>
                        <textarea rows={3} className="w-full rounded-md border border-input bg-white px-3 py-2 text-sm shadow-sm"
                            value={reason} onChange={(e) => setReason(e.target.value)} />
                    </FormField>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDialog(null)}>Cancel</Button>
                        <Button variant={dialog === 'discard' ? 'destructive' : 'default'} disabled={!reason.trim()} onClick={confirmDialog}>
                            {dialog === 'reopen' ? 'Reopen' : 'Discard'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
