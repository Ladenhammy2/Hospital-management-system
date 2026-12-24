import { router } from '@inertiajs/react';
import { useState } from 'react';
import { CalendarCheck, CheckCircle2, Clock, Download, LogIn, LogOut, Moon, Pencil } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { Section } from '@/src/components/ui/cards';
import { StatCard } from '@/src/components/data-display/stat-card';
import { DataTable } from '@/src/components/data-display/data-table';
import { Badge } from '@/src/components/ui/badges';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog, DialogContent, DialogDescription, DialogFooter,
    DialogHeader, DialogTitle,
} from '@/src/components/ui/dialogs';
import { EmptyState } from '@/src/components/ui/feedback';
import { FormField } from '@/src/components/ui/forms';
import { DatePicker, Input, MonthPicker, Textarea } from '@/src/components/ui/inputs';
import { SearchableSelect } from '@/src/components/ui/dropdowns';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/src/components/ui/tabs';
import { usePermissions } from '@/src/hooks/use-permissions';
import { formatTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const STATUS_VARIANT = { present: 'success', late: 'warning', absent: 'destructive', half_day: 'warning', on_leave: 'secondary', rest_day: 'outline' };
const STATUS_LABEL = { present: 'Present', late: 'Late', absent: 'Absent', half_day: 'Half day', on_leave: 'On leave', rest_day: 'Rest' };
const CELL = { present: 'P', late: 'L', absent: 'A', half_day: 'H', on_leave: 'LV', rest_day: 'R' };
const CELL_CLASS = {
    present: 'bg-emerald-100 text-emerald-800', late: 'bg-amber-100 text-amber-800',
    absent: 'bg-red-100 text-red-800', half_day: 'bg-orange-100 text-orange-800',
    on_leave: 'bg-slate-200 text-slate-700', rest_day: 'bg-gray-100 text-gray-500',
};

/** B13.1 — attendance: punches measured against the published roster.
 *  Daily tab = supervisor sheet; register tab = staff × day matrix. */
export default function AttendanceIndex({ date, month, departmentId, departments, sheet, register }) {
    const { can } = usePermissions();
    const [editing, setEditing] = useState(null); // record row
    const [form, setForm] = useState({ status: '', clock_in_at: '', clock_out_at: '', notes: '', reason: '' });
    const [errors, setErrors] = useState({});

    const reload = (params = {}) => router.get(url('hr/attendance'),
        { date, month, department_id: departmentId ?? '', ...params }, { preserveState: true });

    const punch = (staffId, direction) => {
        router.post(url('hr/attendance/clock'), { staff_id: staffId, direction }, { preserveScroll: true });
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            status: row.record?.status ?? 'present',
            clock_in_at: row.record?.clock_in ? row.record.clock_in.slice(0, 16) : '',
            clock_out_at: row.record?.clock_out ? row.record.clock_out.slice(0, 16) : '',
            notes: row.record?.notes ?? '',
            reason: '',
        });
        setErrors({});
    };

    const saveEdit = () => {
        if (editing.record) {
            router.put(url(`hr/attendance/${editing.record.id}`), form, {
                preserveScroll: true,
                onError: setErrors,
                onSuccess: () => setEditing(null),
            });
        } else {
            router.post(url('hr/attendance/sheet'), {
                date,
                entries: [{
                    staff_id: editing.staff_id, status: form.status,
                    clock_in_at: form.clock_in_at || null, clock_out_at: form.clock_out_at || null,
                    notes: form.notes || null,
                }],
            }, { preserveScroll: true, onError: setErrors, onSuccess: () => setEditing(null) });
        }
    };

    const verify = (period) => router.post(url('hr/attendance/verify'), { period }, { preserveScroll: true });
    const closeDay = () => router.post(url('hr/attendance/close-day'), { date }, { preserveScroll: true });

    const sheetColumns = [
        {
            accessorKey: 'name', header: 'Staff',
            cell: ({ row }) => (
                <div>
                    <div className="font-medium">{row.original.name}</div>
                    <div className="text-xs text-muted-foreground">{row.original.code}{row.original.department ? ` · ${row.original.department}` : ''}</div>
                </div>
            ),
        },
        {
            accessorKey: 'rostered', header: 'Rostered',
            cell: ({ row }) => row.original.rostered
                ? <Badge variant="secondary">{row.original.rostered.code}</Badge>
                : <span className="text-xs text-muted-foreground">—</span>,
        },
        {
            accessorKey: 'leave', header: 'Leave',
            cell: ({ row }) => row.original.leave ? <Badge variant="secondary">{row.original.leave}</Badge> : '—',
        },
        {
            accessorKey: 'record.clock_in', header: 'In',
            cell: ({ row }) => row.original.record?.clock_in ? formatTime(row.original.record.clock_in) : '—',
        },
        {
            accessorKey: 'record.clock_out', header: 'Out',
            cell: ({ row }) => row.original.record?.clock_out ? formatTime(row.original.record.clock_out) : '—',
        },
        {
            accessorKey: 'record.status', header: 'Status',
            cell: ({ row }) => {
                const r = row.original;
                if (!r.record) return <Badge variant="outline">expected</Badge>;
                return (
                    <div className="flex items-center gap-1.5">
                        <Badge variant={STATUS_VARIANT[r.record.status] ?? 'secondary'}>{STATUS_LABEL[r.record.status] ?? r.record.status}</Badge>
                        {r.record.verified && <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />}
                    </div>
                );
            },
        },
        {
            id: 'mins', header: 'Late / OT',
            cell: ({ row }) => {
                const r = row.original.record;
                if (!r) return '—';
                return <span className="text-xs font-mono">{r.late_minutes || 0} / {r.overtime_minutes || 0} min</span>;
            },
        },
        {
            id: 'actions', header: '',
            cell: ({ row }) => {
                const r = row.original;
                if (r.record?.verified) return <span className="text-[10px] text-muted-foreground">locked</span>;
                return (
                    <div className="flex items-center gap-1">
                        {can('B13.1.create') && !r.record?.clock_in && (
                            <Button size="sm" variant="ghost" onClick={() => punch(r.staff_id, 'in')} title="Clock in">
                                <LogIn className="h-3.5 w-3.5" />
                            </Button>
                        )}
                        {can('B13.1.create') && r.record?.clock_in && !r.record?.clock_out && (
                            <Button size="sm" variant="ghost" onClick={() => punch(r.staff_id, 'out')} title="Clock out">
                                <LogOut className="h-3.5 w-3.5" />
                            </Button>
                        )}
                        {((r.record && can('B13.1.edit')) || (!r.record && can('B13.1.create'))) && (
                            <Button size="sm" variant="ghost" onClick={() => openEdit(r)} title="Correct / enter">
                                <Pencil className="h-3.5 w-3.5" />
                            </Button>
                        )}
                    </div>
                );
            },
        },
    ];

    return (
        <AppLayout
            title="Attendance Register"
            description="B13.1 — Daily punches vs the published roster. Verified months feed payroll."
            breadcrumbs={[{ label: 'HR' }, { label: 'Attendance' }]}
            actions={
                <div className="flex items-center gap-2">
                    {can('B13.1.export') && (
                        <Button variant="outline" size="sm" onClick={() => { window.location.href = url(`hr/attendance-export?month=${month}`); }}>
                            <Download className="mr-1 h-4 w-4" /> Export
                        </Button>
                    )}
                    {can('B13.1.create') && (
                        <Button variant="outline" size="sm" onClick={closeDay} title="Stamp absent / on-leave for rostered staff with no punches">
                            <Moon className="mr-1 h-4 w-4" /> Close day
                        </Button>
                    )}
                    {can('B13.1.approve') && (
                        <Button size="sm" onClick={() => verify(month)} title={`Verify all pending records in ${month}`}>
                            <CheckCircle2 className="mr-1 h-4 w-4" /> Verify month
                        </Button>
                    )}
                </div>
            }
        >
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <div className="w-56">
                    <SearchableSelect value={departmentId ?? ''} placeholder="All departments"
                        options={departments.map((d) => ({ value: d.id, label: d.name }))}
                        onChange={(v) => reload({ department_id: v })} />
                </div>
            </div>

            <div className="mb-6 grid gap-4 sm:grid-cols-4">
                <StatCard title="Records" value={register.stats.records} />
                <StatCard title="Absent" value={register.stats.absent} />
                <StatCard title="On leave" value={register.stats.on_leave} />
                <StatCard title="Unverified" value={register.stats.unverified} />
            </div>

            <Tabs defaultValue="daily">
                <TabsList className="mb-4">
                    <TabsTrigger value="daily">Daily Sheet</TabsTrigger>
                    <TabsTrigger value="register">Monthly Register</TabsTrigger>
                </TabsList>

                <TabsContent value="daily">
                    <Section title={`Attendance — ${date}`} description="Rostered staff appear as 'expected' until they punch or the day is closed.">
                        <div className="mb-4">
                            <DatePicker className="w-44" value={date}
                                onChange={(d) => reload({ date: d })} />
                        </div>
                        {sheet.length === 0 ? (
                            <EmptyState icon={Clock} title="Nobody rostered" description="No published roster or punches for this date at this facility." />
                        ) : (
                            <DataTable columns={sheetColumns} data={sheet} globalFilterPlaceholder="Search staff…" />
                        )}
                    </Section>
                </TabsContent>

                <TabsContent value="register">
                    <Section title={`Register — ${month}`} description="P present · L late · A absent · H half-day · LV leave · R rest.">
                        <div className="mb-4">
                            <MonthPicker className="w-44" value={month}
                                onChange={(m) => reload({ month: m })} />
                        </div>
                        {register.staff.length === 0 ? (
                            <EmptyState icon={CalendarCheck} title="No records" description="Close days or accept punches to build the month." />
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full border-collapse text-center text-xs">
                                    <thead>
                                        <tr className="border-b">
                                            <th className="sticky left-0 z-10 min-w-[170px] bg-white py-2 pr-3 text-left font-medium text-muted-foreground">Staff</th>
                                            {register.days.map((d) => (
                                                <th key={d.date} className={`min-w-[26px] px-0.5 py-1 font-normal ${d.weekend ? 'bg-muted/60' : ''}`}>{d.day}</th>
                                            ))}
                                            <th className="px-2 font-medium text-muted-foreground">W/A/LV</th>
                                            <th className="px-2 font-medium text-muted-foreground">Late/OT</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {register.staff.map((s) => (
                                            <tr key={s.staff_id} className="border-b last:border-0">
                                                <td className="sticky left-0 z-10 bg-white py-1.5 pr-3 text-left">
                                                    <div className="font-medium">{s.name}</div>
                                                    <div className="text-[10px] text-muted-foreground">{s.code}</div>
                                                </td>
                                                {register.days.map((d) => {
                                                    const c = s.cells[d.date];
                                                    return (
                                                        <td key={d.date} className={`px-0.5 py-1 ${d.weekend ? 'bg-muted/40' : ''}`}>
                                                            {c ? (
                                                                <span className={`inline-block rounded px-1 text-[9px] font-bold ${CELL_CLASS[c.status] ?? 'bg-gray-100'}`}
                                                                    title={`${STATUS_LABEL[c.status] ?? c.status}${c.late ? ` · ${c.late}m late` : ''}${c.ot ? ` · ${c.ot}m OT` : ''}`}>
                                                                    {CELL[c.status] ?? c.status}
                                                                </span>
                                                            ) : <span className="text-muted-foreground/40">·</span>}
                                                        </td>
                                                    );
                                                })}
                                                <td className="px-2 font-mono text-[11px]">{s.totals.worked}/{s.totals.absent}/{s.totals.leave}</td>
                                                <td className="px-2 font-mono text-[11px] text-muted-foreground">{s.totals.late_min}/{s.totals.ot_min}m{s.totals.unverified ? ' •' : ''}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Section>
                </TabsContent>
            </Tabs>

            <Dialog open={Boolean(editing)} onOpenChange={(o) => !o && setEditing(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editing?.record ? 'Correct attendance' : 'Enter attendance'}</DialogTitle>
                        <DialogDescription>
                            {editing?.name} · {date}{editing?.record ? ' — a reason is recorded in the audit trail.' : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <FormField label="Status" required error={errors.status}>
                            <SearchableSelect value={form.status} placeholder="Select status…"
                                options={Object.entries(STATUS_LABEL).map(([v, l]) => ({ value: v, label: l }))}
                                onChange={(v) => setForm((f) => ({ ...f, status: v }))} />
                        </FormField>
                        <div className="grid grid-cols-2 gap-3">
                            <FormField label="Clock in" error={errors.clock_in_at}>
                                <div className="flex gap-1.5">
                                    <DatePicker className="flex-1" clearable value={form.clock_in_at.slice(0, 10)}
                                        onChange={(d) => setForm((f) => ({ ...f, clock_in_at: d ? `${d}T${f.clock_in_at.slice(11, 16) || '00:00'}` : '' }))} />
                                    <Input type="time" className="w-24" value={form.clock_in_at.slice(11, 16)}
                                        onChange={(e) => setForm((f) => ({ ...f, clock_in_at: `${f.clock_in_at.slice(0, 10) || date}T${e.target.value}` }))} />
                                </div>
                            </FormField>
                            <FormField label="Clock out" error={errors.clock_out_at}>
                                <div className="flex gap-1.5">
                                    <DatePicker className="flex-1" clearable value={form.clock_out_at.slice(0, 10)}
                                        onChange={(d) => setForm((f) => ({ ...f, clock_out_at: d ? `${d}T${f.clock_out_at.slice(11, 16) || '00:00'}` : '' }))} />
                                    <Input type="time" className="w-24" value={form.clock_out_at.slice(11, 16)}
                                        onChange={(e) => setForm((f) => ({ ...f, clock_out_at: `${f.clock_out_at.slice(0, 10) || date}T${e.target.value}` }))} />
                                </div>
                            </FormField>
                        </div>
                        <FormField label="Notes" error={errors.notes}>
                            <Input value={form.notes}
                                onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} />
                        </FormField>
                        {editing?.record && (
                            <FormField label="Reason for correction" required error={errors.reason}>
                                <Textarea rows={2} value={form.reason}
                                    onChange={(e) => setForm((f) => ({ ...f, reason: e.target.value }))} />
                            </FormField>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button onClick={saveEdit} disabled={editing?.record && !form.reason.trim()}>Save</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
