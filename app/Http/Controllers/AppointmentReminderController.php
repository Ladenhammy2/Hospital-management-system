<?php

namespace App\Http\Controllers;

use App\Models\AppointmentReminder;
use App\Services\AppointmentService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B2.5 — appointment reminders (SMS): the queue of generated
 *  reminders. `generate` queues tomorrow's pending reminders
 *  (idempotent); rows stay `pending` until an SMS provider gateway
 *  is integrated — nothing is faked as sent. */
class AppointmentReminderController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'appointments', pageKey: 'B2.5',
            reason: 'Reminder queue viewed');

        $rows = AppointmentReminder::query()
            ->with([
                'appointment:id,appointment_number,appointment_date,start_time,patient_id,doctor_profile_id',
                'appointment.patient:id,mrn,first_name,middle_name,last_name',
                'appointment.doctorProfile:id,name',
            ])
            ->orderByDesc('scheduled_for')
            ->limit(300)
            ->get()
            ->map(fn (AppointmentReminder $r) => [
                'id' => $r->id,
                'appointment_number' => $r->appointment?->appointment_number,
                'patient' => $r->appointment?->patient?->fullName(),
                'doctor' => $r->appointment?->doctorProfile?->name,
                'date' => $r->appointment?->appointment_date?->toDateString(),
                'start' => $r->appointment ? substr((string) $r->appointment->start_time, 0, 5) : null,
                'phone' => $r->phone,
                'channel' => $r->channel,
                'status' => $r->status,
                'scheduled_for' => $r->scheduled_for?->toIso8601String(),
                'sent_at' => $r->sent_at?->toIso8601String(),
                'attempts' => $r->attempts,
            ]);

        return Inertia::render('Appointments/Reminders', [
            'rows' => $rows,
            'counts' => [
                'pending' => $rows->where('status', 'pending')->count(),
                'sent' => $rows->where('status', 'sent')->count(),
                'failed' => $rows->where('status', 'failed')->count(),
            ],
        ]);
    }

    /** Queue pending reminders for tomorrow's appointments. */
    public function generate(Request $request, AppointmentService $service): RedirectResponse
    {
        $count = $service->queueRemindersFor(Carbon::tomorrow(), $request->user()->branch_id);

        AuditLogger::record('create', null, new: ['queued' => $count],
            module: 'appointments', pageKey: 'B2.5',
            reason: "Generated reminders for ".Carbon::tomorrow()->toDateString());

        return back()->with('success', "{$count} reminder".($count === 1 ? '' : 's')." queued for tomorrow.");
    }
}
