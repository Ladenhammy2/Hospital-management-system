<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B2.2 — doctor calendar / slots: FullCalendar fed by this
 *  controller's events feed — booked appointments as events plus
 *  the doctor's schedule windows as background blocks. All reads are
 *  facility scoped via the model scopes (S-1). */
class DoctorCalendarController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Appointments/Calendar', [
            'doctorOptions' => DoctorProfile::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->with('specialty:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (DoctorProfile $d) => [
                    'id' => $d->id,
                    'name' => $d->name.($d->specialty ? " — {$d->specialty->name}" : ''),
                ])->all(),
        ]);
    }

    /** FullCalendar event feed for the visible range. Appointments
     *  become events (coloured by status); schedule windows render as
     *  subdued background blocks. */
    public function events(Request $request): JsonResponse
    {
        $data = $request->validate([
            'doctor_profile_id' => ['required', 'integer'],
            'start' => ['required', 'date'],
            'end' => ['required', 'date'],
        ]);

        $doctor = DoctorProfile::findOrFail($data['doctor_profile_id']);
        $start = Carbon::parse($data['start']);
        $end = Carbon::parse($data['end']);

        $statusColours = [
            'scheduled' => '#64748b', 'checked_in' => '#0284c7',
            'in_consultation' => '#d97706', 'completed' => '#16a34a',
            'cancelled' => '#dc2626', 'no_show' => '#94a3b8',
        ];

        $appointments = Appointment::query()
            ->where('doctor_profile_id', $doctor->id)
            ->whereBetween('appointment_date', [$start->toDateString(), $end->toDateString()])
            ->with('patient:id,first_name,middle_name,last_name')
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => (string) $a->id,
                'title' => substr((string) $a->start_time, 0, 5).' '.($a->patient?->first_name ?? '').' '.($a->patient?->last_name ?? ''),
                'start' => $a->appointment_date->toDateString().'T'.substr((string) $a->start_time, 0, 5).':00',
                'end' => $a->appointment_date->toDateString().'T'.substr((string) $a->end_time, 0, 5).':00',
                'color' => $statusColours[$a->status] ?? '#64748b',
                'extendedProps' => [
                    'status' => $a->status,
                    'number' => $a->appointment_number,
                ],
            ]);

        // Recurring weekly windows → background events per matching day.
        $schedules = DoctorSchedule::query()
            ->where('doctor_profile_id', $doctor->id)
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->with('shift')
            ->get();

        $windows = collect();
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            foreach ($schedules as $s) {
                if ($s->day_of_week !== $d->dayOfWeek) {
                    continue;
                }
                if ($s->valid_from && $s->valid_from->gt($d)) {
                    continue;
                }
                if ($s->valid_to && $s->valid_to->lt($d)) {
                    continue;
                }
                $sm = $s->startMinutes();
                $em = $s->endMinutes();
                if ($sm === null || $em === null) {
                    continue;
                }
                $windows->push([
                    'id' => 'sched-'.$s->id.'-'.$d->toDateString(),
                    'title' => $s->windowLabel(),
                    'start' => $d->toDateString().'T'.sprintf('%02d:%02d:00', intdiv($sm, 60), $sm % 60),
                    'end' => $d->toDateString().'T'.sprintf('%02d:%02d:00', intdiv(min($em, 1439), 60), min($em, 1439) % 60),
                    'display' => 'background',
                    'color' => '#14b8a622',
                ]);
            }
        }

        return response()->json(['events' => $appointments->concat($windows)->values()]);
    }
}
