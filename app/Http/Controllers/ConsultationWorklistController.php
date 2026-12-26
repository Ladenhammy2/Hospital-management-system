<?php

namespace App\Http\Controllers;

use App\Models\QueueToken;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\ConsultationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.1 — the doctor's worklist: the consultation-point lane, seen
 *  from the chair not the desk. Same queue engine as triage (tokens
 *  scoped to service_point=consultation, clinical priority order via
 *  B4.2's shared fragment) but the row carries everything the doctor
 *  reads before calling the patient in — complaint, triage note,
 *  priority + reason. One click runs call → in_service →
 *  in_consultation and opens the Encounter (D-2).
 *  "Mine" narrows to visits routed to the acting doctor's profile,
 *  plus the unassigned pool — that's the common OPD case; "All"
 *  shows the whole lane (S-3 care relationship stays at
 *  branch/department level, enforced by the global scopes). */
class ConsultationWorklistController extends Controller
{
    private const POINT = 'consultation';

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.1',
            reason: 'Doctor worklist viewed');

        $myProfileId = Staff::where('user_id', $request->user()->id)->first()?->doctorProfile?->id;

        // §3.2 phase-2 — Role.data_scope is the lane ceiling:
        //   own        → only visits routed to my doctor profile
        //   department → mine + the unassigned pool + visits routed
        //                to doctors in my departmentAccess
        //   facility/all → the whole lane (Mine/All is a view choice)
        $ceiling = $this->scopeCeiling($request->user());
        $scope = $request->input('scope') === 'all' && $ceiling === 'lane' ? 'all' : 'mine';

        // The lane defaults to today; a picked range widens the window
        // (yesterday's no-answers, last week's seen list).
        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $tokens = QueueToken::query()
            ->whereDate('queue_date', '>=', $from)
            ->whereDate('queue_date', '<=', $to)
            ->where('service_point', self::POINT)
            ->when($ceiling === 'own', function ($q) use ($myProfileId) {
                // Strict own — the pool belongs to nobody, so a
                // strictly-own lane only shows pre-routed visits.
                $q->whereHas('visit', fn ($v) => $v
                    ->where('doctor_profile_id', $myProfileId ?? -1));
            })
            ->when($ceiling === 'department', function ($q) use ($myProfileId, $request) {
                $deptIds = $request->user()->departmentAccess()->pluck('departments.id');
                $q->whereHas('visit', fn ($v) => $v
                    ->whereNull('doctor_profile_id')
                    ->orWhere('doctor_profile_id', $myProfileId ?? -1)
                    ->orWhereHas('doctorProfile.staff',
                        fn ($s) => $s->whereIn('department_id', $deptIds)));
            })
            ->when($ceiling === 'lane' && $scope === 'mine', function ($q) use ($myProfileId) {
                $q->whereHas('visit', fn ($v) => $v
                    ->whereNull('doctor_profile_id')
                    ->orWhere('doctor_profile_id', $myProfileId ?? -1));
            })
            ->with([
                'visit:id,visit_number,patient_id,doctor_profile_id,visit_type,status,arrived_at,check_in_notes,triage_notes,priority,priority_note',
                'visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id,blood_group_id',
                'visit.patient.gender:id,name',
                'visit.patient.bloodGroup:id,name',
                // C-1 — the flag the doctor sees before calling them in.
                'visit.patient.activeAllergies:id,patient_id',
                'visit.doctorProfile:id,name',
                'visit.encounters' => fn ($e) => $e->whereNull('ended_at')
                    ->with('startedBy:id,name'),
            ])
            ->orderByVisitPriority()
            ->get();

        $row = fn (QueueToken $t) => [
            'id' => $t->id,
            'label' => $t->label(),
            'status' => $t->status,
            'recall_count' => $t->recall_count,
            'called_at' => $t->called_at?->format('H:i'),
            'started_at' => $t->started_at?->format('H:i'),
            'done_at' => $t->done_at?->format('H:i'),
            'waited_min' => max(0, (int) $t->created_at->diffInMinutes(now())),
            'visit_id' => $t->visit?->id,
            'visit_number' => $t->visit?->visit_number,
            'visit_type' => $t->visit?->visit_type,
            'visit_status' => $t->visit?->status,
            'priority' => $t->visit?->priority,
            'priority_note' => $t->visit?->priority_note,
            'complaint' => $t->visit?->check_in_notes,
            'triage_note' => $t->visit?->triage_notes,
            'arrived_at' => $t->visit?->arrived_at?->format('H:i'),
            'assigned' => $t->visit?->doctor_profile_id !== null,
            'encounter_open' => $t->visit?->encounters->isNotEmpty() ?? false,
            'patient' => $t->visit?->patient ? [
                'id' => $t->visit->patient->id,
                'name' => $t->visit->patient->fullName(),
                'mrn' => $t->visit->patient->mrn,
                'sex' => $t->visit->patient->gender?->name,
                'age' => $t->visit->patient->ageLabel(),
                'blood_group' => $t->visit->patient->bloodGroup?->name,
                'allergy_count' => $t->visit->patient->activeAllergies->count(),
            ] : null,
            'doctor' => $t->visit?->doctorProfile?->name,
        ];

        $byStatus = $tokens->groupBy('status');
        $pick = fn (string $s) => $byStatus->get($s, collect())->map($row)->values()->all();

        return Inertia::render('Visits/Worklist', [
            'waiting' => $pick('waiting'),
            'called' => $pick('called'),
            'inService' => $pick('in_service'),
            'noAnswer' => $pick('no_answer'),
            'seenToday' => $pick('done'),
            'stats' => [
                'waiting' => $byStatus->get('waiting', collect())->count(),
                'called' => $byStatus->get('called', collect())->count(),
                'in_service' => $byStatus->get('in_service', collect())->count(),
                'no_answer' => $byStatus->get('no_answer', collect())->count(),
                'done' => $byStatus->get('done', collect())->count(),
            ],
            'scope' => $scope,
            'scopeCeiling' => $ceiling,
            'filters' => ['from' => $from, 'to' => $to],
            'hasProfile' => $myProfileId !== null,
        ]);
    }

    /** B5.1's one move: pick the patient → called → in service → the
     *  visit enters in_consultation → the Encounter opens. */
    public function start(Request $request, int $token, ConsultationService $service): RedirectResponse
    {
        $t = $this->token($token);
        $this->assertScopeCeiling($request->user(), $t);   // §3.2 — a crafted POST on a hidden row refuses too

        try {
            $service->startConsultation($t, $request->user(), 'B5.1');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        // B5.2 — Start lands the doctor on the chart, not back on
        // the list: the whole point of the pick is to open it.
        return redirect()->route('visits.consult', $t->visit_id)
            ->with('success',
                "{$t->label()} — {$t->visit?->patient?->fullName()} in consultation.");
    }

    /** Consultation-point tokens only — a triage/desk token is not
     *  this lane's work (404, same as out-of-scope). */
    protected function token(int $id): QueueToken
    {
        return QueueToken::query()
            ->where('service_point', self::POINT)
            ->findOrFail($id);
    }

    /** The role's data_scope collapsed to a lane ceiling: own /
     *  department narrow the list and hide the All view; facility
     *  and all behave identically on a per-branch queue (queues
     *  can't span facilities — multi-facility views stay phase-2). */
    protected function scopeCeiling(\App\Models\User $user): string
    {
        return match ($user->dataScope()) {
            \App\Models\Role::SCOPE_OWN => 'own',
            \App\Models\Role::SCOPE_DEPARTMENT => 'department',
            default => 'lane',
        };
    }

    /** Row-level ceiling check for desk verbs — refused + denied-
     *  audited outside any transaction (the RestrictedLab shape). */
    protected function assertScopeCeiling(\App\Models\User $user, QueueToken $t): void
    {
        $ceiling = $this->scopeCeiling($user);
        if ($ceiling === 'lane') {
            return;
        }

        $myProfileId = Staff::where('user_id', $user->id)->first()?->doctorProfile?->id;
        $visit = $t->visit;
        $allowed = $ceiling === 'own'
            ? $myProfileId !== null && $visit?->doctor_profile_id === $myProfileId
            : ($visit?->doctor_profile_id === null
                || ($myProfileId !== null && $visit->doctor_profile_id === $myProfileId)
                || $user->departmentAccess()
                    ->where('departments.id', $visit?->doctorProfile?->staff?->department_id)
                    ->exists());

        if (! $allowed) {
            AuditLogger::record('denied', $t,
                new: ['scope' => $user->dataScope(), 'visit' => $visit?->visit_number],
                module: 'consultations', pageKey: 'B5.1',
                reason: "Data scope '{$user->dataScope()}' — {$user->name} can't call a visit outside their ceiling (§3.2)");

            throw \Illuminate\Validation\ValidationException::withMessages([
                'token' => 'This visit is outside your role\'s data scope — you can only call your own lane.',
            ]);
        }
    }
}
