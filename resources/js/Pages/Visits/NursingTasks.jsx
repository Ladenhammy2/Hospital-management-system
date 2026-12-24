import { useEffect, useState } from 'react';
import { useForm, Link } from '@inertiajs/react';
import {
    AlarmClock, CheckCircle2, CirclePlus, SkipForward,
} from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { DataTable } from '@/src/components/data-display/data-table';
import { PriorityBadge, VisitStatusBadge } from '@/src/components/scheduling';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { DatePicker, Input, Textarea } from '@/src/components/ui/inputs';
import { useDebounce } from '@/src/hooks/use-debounce';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatDateTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';
import { cn } from '@/src/lib/utils';

const STATUS_VARIANTS = { done: 'success', skipped: 'outline' };

function Stat({ label, value, tone }) {
    return (
        <div className={cn('rounded-lg border bg-white px-5 py-4 shadow-sm', tone)}>
            <div className="text-2xl font-bold">{value}</div>
            <div className="text-xs uppercase tracking-wide text-muted-foreground">{label}</div>
        </div>
    );
}

/** B4.5 — the nursing task board: the day's to-do list across all
 *  live visits. Pending work sorts by due time (overdue shows red);
 *  completing or skipping a task takes an optional note and the row
 *  stays on the board for the rest of the day (D-7). */
export default function NursingTasks({ pending, resolved, stats }) {
        const { can } = usePermissions();

    const [creating, setCreating] = useState(false);
    const [acting, setActing] = useState(null); // {task, to: 'complete'|'skip'}
    const [query, setQuery] = useState('');
    const [visits, setVisits] = useState([]);
    const [picked, setPicked] = useState(null);
    const debounced = useDebounce(query, 300);

    const create = useForm({ visit_id: '', task: '', due_at: '' });
    const noteForm = useForm({ note: '' });

    useEffect(() => {
        if (!creating) return;
        fetch(url(`visits/nursing-tasks/open-visits?q=${encodeURIComponent(debounced)}`))
            .then((r) => r.json())
            .then((rows) => setVisits(rows))
            .catch(() => setVisits([]));
    }, [debounced, creating]);

    const openCreate = () => {
        setCreating(true);
        setPicked(null);
        setQuery('');
        create.reset();
    };

    const pickVisit = (v) => {
        setPicked(v);
        create.setData('visit_id', v.id);
        setVisits([]);
    };

    const submitCreate = (e) => {
        e.preventDefault();
        create.post(url('visits/nursing-tasks'), {
            preserveScroll: true,
            onSuccess: () => { setCreating(false); setPicked(null); create.reset(); },
        });
    };

    const submitAct = () =>
        noteForm.post(url(`visits/nursing-tasks/${acting.task.id}/${acting.to}`), {
            preserveScroll: true,
            onSuccess: () => { setActing(null); noteForm.reset(); },
        });

    const visitCell = (t) => (
        <div>
            <div className="font-medium">
                {t.patient ? (
                    <Link href={url(`patients/${t.patient.id}`)} className="hover:underline">
                        {t.patient.name}
                    </Link>
                ) : '—'}
            </div>
            <div className="text-xs text-muted-foreground">{t.patient?.mrn}</div>
        </div>
    );

    const pendingColumns = [
        {
            accessorKey: 'task', header: 'Task',
            cell: ({ row }) => (
                <div className="max-w-72">
                    <div className="text-sm font-medium">{row.original.task}</div>
                    {row.original.is_overdue && (
                        <Badge variant="destructive" className="mt-1 font-normal">
                            <AlarmClock className="mr-1 h-3 w-3" /> overdue
                        </Badge>
                    )}
                </div>
            ),
        },
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => visitCell(row.original) },
        {
            accessorKey: 'visit', header: 'Visit',
            cell: ({ row }) => {
                const t = row.original;
                return (
                    <div className="flex flex-col gap-1">
                        <Link href={url(`visits/${t.visit_id}/notes`)}
                            className="font-mono text-xs font-semibold hover:underline">
                            {t.visit_number}
                        </Link>
                        <span className="flex gap-1">
                            <PriorityBadge priority={t.visit_priority} />
                            <VisitStatusBadge status={t.visit_status} />
                        </span>
                    </div>
                );
            },
        },
        {
            accessorKey: 'due_at', header: 'Due',
            cell: ({ row }) => row.original.due_at ? (
                <span className={cn('whitespace-nowrap text-xs',
                    row.original.is_overdue && 'font-semibold text-destructive')}>
                    {formatDateTime(row.original.due_at)}
                </span>
            ) : <span className="text-xs text-muted-foreground">anytime</span>,
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const t = row.original;
                if (!can('B4.5.edit')) return null;
                return (
                    <div className="flex items-center gap-1">
                        <Button variant="ghost" size="sm"
                            onClick={() => setActing({ task: t, to: 'complete' })}>
                            <CheckCircle2 className="h-3.5 w-3.5" /> Done
                        </Button>
                        <Button variant="ghost" size="sm" className="text-muted-foreground"
                            onClick={() => setActing({ task: t, to: 'skip' })}>
                            <SkipForward className="h-3.5 w-3.5" /> Skip
                        </Button>
                    </div>
                );
            },
        },
    ];

    const resolvedColumns = [
        {
            accessorKey: 'task', header: 'Task',
            cell: ({ row }) => (
                <span className="text-sm text-muted-foreground">{row.original.task}</span>
            ),
        },
        { accessorKey: 'patient', header: 'Patient', cell: ({ row }) => visitCell(row.original) },
        {
            accessorKey: 'visit_number', header: 'Visit',
            cell: ({ row }) => (
                <span className="font-mono text-xs">{row.original.visit_number}</span>
            ),
        },
        {
            accessorKey: 'status', header: 'Outcome',
            cell: ({ row }) => {
                const t = row.original;
                return (
                    <div>
                        <Badge variant={STATUS_VARIANTS[t.status] ?? 'secondary'}>{t.status}</Badge>
                        {t.completion_note && (
                            <div className="mt-0.5 max-w-44 truncate text-[11px] text-muted-foreground"
                                title={t.completion_note}>
                                {t.completion_note}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            accessorKey: 'done_at', header: 'Resolved',
            cell: ({ row }) => (
                <div className="whitespace-nowrap text-xs">
                    {formatDateTime(row.original.done_at)}
                    <div className="text-muted-foreground">{row.original.done_by}</div>
                </div>
            ),
        },
    ];

    return (
        <AppLayout
            title="Nursing tasks"
            description="The day's nursing to-do list across all live visits at this facility."
            breadcrumbs={[{ label: 'Visits' }, { label: 'Nursing tasks' }]}
            actions={can('B4.5.create') && (
                <Button onClick={openCreate}>
                    <CirclePlus className="h-4 w-4" /> New task
                </Button>
            )}
        >

            <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label="Pending" value={stats.pending} />
                <Stat label="Overdue" value={stats.overdue}
                    tone={stats.overdue > 0 && 'border-destructive/40 text-destructive'} />
                <Stat label="Done today" value={stats.done_today} />
                <Stat label="Skipped today" value={stats.skipped_today} />
            </div>

            <Section title="Pending" count={pending.length} className="mb-6">
                <DataTable
                    columns={pendingColumns}
                    data={pending}
                    searchPlaceholder="Search task or patient…"
                />
            </Section>

            <Section title="Resolved today" count={resolved.length}>
                <DataTable
                    columns={resolvedColumns}
                    data={resolved}
                    searchPlaceholder="Search resolved…"
                />
            </Section>

            {/* New task */}
            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>New nursing task</DialogTitle>
                        <DialogDescription>
                            Tasks hang off an open visit — pick the encounter, say what needs doing.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitCreate} className="space-y-4">
                        <FormField label="Visit" required error={create.errors.visit_id ?? create.errors.visit}
                            hint="Search by patient name, MRN or visit number — open visits only.">
                            <div className="space-y-2">
                                <Input value={picked ? picked.label : query}
                                    onChange={(e) => { setPicked(null); create.setData('visit_id', ''); setQuery(e.target.value); }}
                                    placeholder="e.g. Martin, MRN-567748, VIS-000005" />
                                {!picked && visits.length > 0 && (
                                    <div className="max-h-44 overflow-y-auto rounded-md border">
                                        {visits.map((v) => (
                                            <button key={v.id} type="button"
                                                onClick={() => pickVisit(v)}
                                                className="block w-full px-3 py-2 text-left text-sm hover:bg-muted">
                                                {v.label}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </FormField>

                        <FormField label="Task" required error={create.errors.task}>
                            <Textarea rows={2} value={create.data.task}
                                onChange={(e) => create.setData('task', e.target.value)}
                                placeholder="e.g. Repeat BP in 30 minutes, observe for dizziness" />
                        </FormField>

                        <FormField label="Due" error={create.errors.due_at}
                            hint="Optional — leave blank for anytime.">
                            <div className="flex gap-1.5">
                                <DatePicker className="flex-1" clearable value={create.data.due_at.slice(0, 10)}
                                    onChange={(d) => create.setData('due_at', d ? `${d}T${create.data.due_at.slice(11, 16) || '00:00'}` : '')} />
                                <Input type="time" className="w-24" value={create.data.due_at.slice(11, 16)}
                                    onChange={(e) => create.setData('due_at', `${create.data.due_at.slice(0, 10)}T${e.target.value}`)} />
                            </div>
                        </FormField>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setCreating(false)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={create.processing || !create.data.visit_id}>
                                Add task
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Complete / skip */}
            <Dialog open={!!acting} onOpenChange={() => setActing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {acting?.to === 'complete' ? 'Complete task' : 'Skip task'}
                        </DialogTitle>
                        <DialogDescription>{acting?.task.task}</DialogDescription>
                    </DialogHeader>
                    <FormField
                        label={acting?.to === 'complete' ? 'Outcome note' : 'Why is it skipped?'}
                        hint={acting?.to === 'complete' ? 'Optional — e.g. "BP 118/76, stable".' : 'Optional — e.g. "Patient in consultation".'}
                        error={noteForm.errors.note ?? noteForm.errors.task}
                    >
                        <Textarea rows={2} value={noteForm.data.note}
                            onChange={(e) => noteForm.setData('note', e.target.value)} />
                    </FormField>
                    {noteForm.errors.task && (
                        <p className="mt-2 text-sm text-destructive">{noteForm.errors.task}</p>
                    )}
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setActing(null)}>Cancel</Button>
                        <Button onClick={submitAct} disabled={noteForm.processing}>
                            {acting?.to === 'complete' ? 'Mark done' : 'Mark skipped'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
