<?php

namespace App\Http\Controllers;

use App\Models\DoctorProfile;
use App\Models\FollowUp;
use App\Models\Visit;
use App\Services\AppointmentService;
use App\Services\AuditLogger;
use App\Services\FollowUpService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B5.12 — review/follow-up scheduling from the consultation. The
 *  recommendation anchors on the encounter (D-2); booking slots it
 *  through the real B2.x engine so schedule/room/slot rules apply;
 *  cancel reverses both layers. */
class FollowUpController extends Controller
{
    /** The "review in N days / on a date" recommendation. */
    public function store(Visit $visit, Request $request, FollowUpService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $data = $request->validate([
            'review_date' => ['required', 'date', 'after_or_equal:today'],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'reason' => ['required', 'string', 'max:300'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'doctor_profile_id' => ['nullable', 'integer',
                Rule::exists('doctor_profiles', 'id')->where('company_id', $company)->where('active', true)],
        ]);

        $encounter = $visit->currentEncounter();
        if (! $encounter) {
            return back()->withErrors(['follow_up' => 'No open encounter — start the consultation first.']);
        }

        try {
            $followUp = $service->recommend($encounter, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Follow-up {$followUp->fol_number} planned for ".$followUp->review_date->format('j M Y').'.');
    }

    /** Slot feed for the inline booker — the same engine output the
     *  B2.3 booking page consumes, under this slice's own key. */
    public function slots(Request $request, AppointmentService $service): JsonResponse
    {
        $data = $request->validate([
            'doctor_profile_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
        ]);

        $doctor = DoctorProfile::findOrFail($data['doctor_profile_id']);
        $date = Carbon::parse($data['date']);

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.12',
            reason: "Follow-up slot lookup: {$doctor->name} on {$date->toDateString()}");

        return response()->json([
            'holiday' => $service->isHoliday($date, $request->user()->branch_id),
            'slots' => $service->slotsFor($doctor, $date, $request->user()->branch_id)->values(),
        ]);
    }

    /** Book the recommendation into a real slot. */
    public function book(Visit $visit, FollowUp $followUp, Request $request,
        FollowUpService $service, AppointmentService $appointments): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $followUp);
        $company = $request->user()->company_id;
        $data = $request->validate([
            'doctor_profile_id' => ['required', 'integer',
                Rule::exists('doctor_profiles', 'id')->where('company_id', $company)->where('active', true)],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        $doctor = DoctorProfile::findOrFail($data['doctor_profile_id']);

        try {
            $service->book($followUp, $doctor, Carbon::parse($data['date']),
                $data['start_time'], $request->user(), $appointments);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Follow-up {$followUp->fol_number} booked — {$followUp->fresh()->appointment?->appointment_number}.");
    }

    public function cancel(Visit $visit, FollowUp $followUp, Request $request,
        FollowUpService $service, AppointmentService $appointments): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $followUp);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $service->cancel($followUp, $request->user(), $data['reason'], $appointments);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Follow-up {$followUp->fol_number} cancelled.");
    }

    protected function abortIfOffVisit(Visit $visit, FollowUp $followUp): void
    {
        // Bindings resolve pre-tenant-context — confirm both rows under
        // the resolved scope before trusting the URL pair (S-7/Z-1).
        abort_unless(
            $followUp->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && FollowUp::whereKey($followUp->id)->exists(),
            404
        );
    }
}
