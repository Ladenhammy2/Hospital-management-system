import dayGridPlugin from '@fullcalendar/daygrid';
import interactionPlugin from '@fullcalendar/interaction';
import FullCalendar from '@fullcalendar/react';
import timeGridPlugin from '@fullcalendar/timegrid';

/**
 * Shared appointment calendar (FullCalendar) — day/week/month views
 * with click-to-book and event click handlers.
 * events: [{ id, title, start, end, color? }]
 */
export function AppointmentCalendar({ events = [], onDateSelect, onEventClick, onDatesSet, initialView = 'timeGridWeek' }) {
    return (
        <FullCalendar
            plugins={[dayGridPlugin, timeGridPlugin, interactionPlugin]}
            initialView={initialView}
            headerToolbar={{
                left: 'prev,next today',
                center: 'title',
                right: 'dayGridMonth,timeGridWeek,timeGridDay',
            }}
            events={events}
            selectable
            selectMirror
            dayMaxEvents
            height="auto"
            slotMinTime="07:00:00"
            slotMaxTime="20:00:00"
            select={onDateSelect}
            eventClick={onEventClick}
            datesSet={onDatesSet}
            nowIndicator
        />
    );
}
