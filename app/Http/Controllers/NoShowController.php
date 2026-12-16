<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B2.6 — no-show tracking: recent no-show list plus rate stats so
 *  the front desk sees who drops out and how often. */
class NoShowController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'appointments', pageKey: 'B2.6',
            reason: 'No-show tracking viewed');

        $rows = Appointment::query()->where('status', 'no_show')
            ->with([
                'patient:id,mrn,first_name,middle_name,last_name,phone',
                'doctorProfile:id,name', 'clinic:id,name',
            ])
            ->orderByDesc('appointment_date')
            ->orderByDesc('start_time')
            ->limit(300)
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => $a->id,
                'appointment_number' => $a->appointment_number,
                'patient' => $a->patient?->fullName(),
                'mrn' => $a->patient?->mrn,
                'phone' => $a->patient?->phone,
                'doctor' => $a->doctorProfile?->name,
                'clinic' => $a->clinic?->name,
                'date' => $a->appointment_date->toDateString(),
                'start' => substr((string) $a->start_time, 0, 5),
                'no_show_at' => $a->no_show_at?->toIso8601String(),
                'reschedule_count' => $a->reschedule_count,
            ]);

        $thisMonth = Appointment::query()
            ->whereMonth('appointment_date', now()->month)
            ->whereYear('appointment_date', now()->year)
            ->whereNotIn('status', ['cancelled']);

        $total = (clone $thisMonth)->count();
        $noShows = (clone $thisMonth)->where('status', 'no_show')->count();

        return Inertia::render('Appointments/NoShows', [
            'rows' => $rows,
            'stats' => [
                'total_no_shows' => $rows->count(),
                'this_month' => $noShows,
                'booked_this_month' => $total,
                'rate' => $total ? round($noShows / $total * 100, 1) : 0,
            ],
        ]);
    }
}
