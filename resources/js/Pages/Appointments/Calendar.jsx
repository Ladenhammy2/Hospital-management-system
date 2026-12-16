import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import AppLayout from '@/src/components/layout/app-layout/app-layout';
import { AppointmentCalendar, AppointmentStatusBadge } from '@/src/components/scheduling';
import { Button } from '@/src/components/ui/buttons';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/src/components/ui/dialogs';
import { FormField } from '@/src/components/ui/forms';
import { formatDate, formatTime } from '@/src/lib/formatters';
import { url } from '@/src/lib/url';

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';

/** B2.2 — doctor calendar: booked appointments as coloured events
 *  over the doctor's recurring schedule windows (background blocks).
 *  Range changes refetch the events feed for the visible window. */
export default function Calendar({ doctorOptions }) {
    const [doctorId, setDoctorId] = useState(doctorOptions[0]?.id ?? '');
    const [events, setEvents] = useState([]);
    const [detail, setDetail] = useState(null);

    const load = async (id, start, end) => {
        if (!id) {
            setEvents([]);
            return;
        }
        const res = await fetch(url(`appointments/calendar/events?doctor_profile_id=${id}&start=${start}&end=${end}`));
        const json = await res.json();
        setEvents(json.events ?? []);
    };

    const onDatesSet = ({ startStr, endStr }) => load(doctorId, startStr.slice(0, 10), endStr.slice(0, 10));

    return (
        <AppLayout
            title="Doctor calendar"
            description="One doctor's diary — booked appointments over their schedule windows."
            breadcrumbs={[{ label: 'Appointments', href: url('appointments') }, { label: 'Calendar' }]}
            actions={
                <Button asChild size="sm" variant="outline">
                    <Link href={url('appointments')}><ArrowLeft className="h-4 w-4" /> Back to list</Link>
                </Button>
            }
        >
            <div className="mb-3 flex items-end gap-3">
                <FormField label="Doctor" className="w-80">
                    <select
                        className={selectClass}
                        value={doctorId}
                        onChange={(e) => {
                            setDoctorId(e.target.value);
                            setEvents([]);
                        }}
                    >
                        {doctorOptions.map((d) => (
                            <option key={d.id} value={d.id}>{d.name}</option>
                        ))}
                    </select>
                </FormField>
                <p className="pb-2 text-xs text-muted-foreground">
                    Green wash = the doctor's schedule windows; solid blocks = booked appointments.
                </p>
            </div>

            {doctorId ? (
                <AppointmentCalendar
                    events={events}
                    onDatesSet={onDatesSet}
                    onEventClick={({ event }) => {
                        if (String(event.id).startsWith('sched-')) return;
                        setDetail({
                            title: event.title,
                            start: event.start,
                            end: event.end,
                            status: event.extendedProps?.status,
                            number: event.extendedProps?.number,
                        });
                    }}
                />
            ) : (
                <p className="text-sm text-muted-foreground">No active doctors at this facility.</p>
            )}

            <Dialog open={Boolean(detail)} onOpenChange={(open) => !open && setDetail(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{detail?.number}</DialogTitle>
                        <DialogDescription>{detail?.title}</DialogDescription>
                    </DialogHeader>
                    <div className="flex items-center gap-3 text-sm">
                        <AppointmentStatusBadge status={detail?.status} />
                        <span className="text-muted-foreground">
                            {detail ? `${formatDate(detail.start)} · ${formatTime(detail.start)} – ${formatTime(detail.end)}` : ''}
                        </span>
                    </div>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
