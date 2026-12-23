<?php

namespace App\Http\Controllers;

use App\Models\DoctorProfile;
use App\Models\QueueToken;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B3.4 — the triage lane: the nurse's own queue surface. Same
 *  engine as the B3.2 desk but lane-shaped — fixed to the triage
 *  point, patient-clinical detail (age/sex/complaint) up front, and
 *  the send-to-doctor handoff as the primary action. Tokens are
 *  fetched scoped to service_point=triage — consultation tokens are
 *  invisible here (they're another lane's work). Every mutation is
 *  audited under B3.4 so the trail shows who acted on which surface. */
class TriageQueueController extends Controller
{
    private const POINT = 'triage';

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.4',
            reason: 'Triage lane viewed');

        // The lane defaults to today; a picked range widens the window.
        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $tokens = QueueToken::query()
            ->whereDate('queue_date', '>=', $from)
            ->whereDate('queue_date', '<=', $to)
            ->where('service_point', self::POINT)
            ->with([
                'visit:id,visit_number,patient_id,doctor_profile_id,visit_type,status,arrived_at,check_in_notes,priority,priority_note',
                'visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'visit.patient.gender:id,name',
                'visit.doctorProfile:id,name',
            ])
            // B4.2 — clinical order: emergencies surface first.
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
            'doctor_profile_id' => $t->visit?->doctor_profile_id,
            'patient' => $t->visit?->patient ? [
                'id' => $t->visit->patient->id,
                'name' => $t->visit->patient->fullName(),
                'mrn' => $t->visit->patient->mrn,
                'sex' => $t->visit->patient->gender?->name,
                'age' => $t->visit->patient->ageLabel(),
            ] : null,
            'doctor' => $t->visit?->doctorProfile?->name,
            // The consultation token issued on send — shown in the
            // sent-today trail so the nurse sees where the patient went.
            'next_token' => $t->status === 'done'
                ? $t->visit?->currentToken('consultation')?->label()
                : null,
        ];

        $byStatus = $tokens->groupBy('status');
        $pick = fn (string $s) => $byStatus->get($s, collect())->map($row)->values()->all();

        return Inertia::render('Visits/Triage', [
            'waiting' => $pick('waiting'),
            'called' => $pick('called'),
            'inService' => $pick('in_service'),
            'noAnswer' => $pick('no_answer'),
            'sentToday' => $pick('done'),
            'stats' => [
                'waiting' => $byStatus->get('waiting', collect())->count(),
                'called' => $byStatus->get('called', collect())->count(),
                'in_service' => $byStatus->get('in_service', collect())->count(),
                'no_answer' => $byStatus->get('no_answer', collect())->count(),
                'done' => $byStatus->get('done', collect())->count(),
            ],
            'doctorOptions' => DoctorProfile::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->with('specialty:id,name')
                ->orderBy('name')
                ->get()
                ->map(fn (DoctorProfile $d) => [
                    'id' => $d->id,
                    'name' => $d->name.($d->specialty ? " — {$d->specialty->name}" : ''),
                ])->all(),
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    public function callNext(Request $request, VisitService $service): RedirectResponse
    {
        try {
            $token = $service->callNext(self::POINT, $request->user(), 'B3.4');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Called {$token->label()} — {$token->visit?->patient?->fullName()}.");
    }

    public function call(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, $token, 'call',
            fn ($t) => "Called {$t->label()}.");
    }

    public function start(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, $token, 'start',
            fn ($t) => "{$t->label()} with the nurse.");
    }

    public function noAnswer(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, $token, 'noAnswer',
            fn ($t) => "{$t->label()} marked no-answer.");
    }

    public function recall(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, $token, 'recall',
            fn ($t) => "Recalled {$t->label()}.");
    }

    /** Sent back to the waiting list (called too early, or asked to
     *  sit back down). */
    public function backToWaiting(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, $token, 'returnToWaiting',
            fn ($t) => "{$t->label()} back to waiting.");
    }

    /** The lane's primary action: triage done → the visit joins the
     *  doctor's queue, optionally routed to a named doctor with a
     *  handoff note. */
    public function sendToDoctor(Request $request, int $token, VisitService $service): RedirectResponse
    {
        $t = $this->token($token);

        $data = $request->validate([
            'doctor_profile_id' => ['nullable', 'integer',
                Rule::exists('doctor_profiles', 'id')
                    ->where('company_id', $request->user()->company_id)
                    ->whereNull('deleted_at')],
            'triage_notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->complete($t, $request->user(),
                isset($data['doctor_profile_id']) ? (int) $data['doctor_profile_id'] : null,
                $data['triage_notes'] ?? null,
                'B3.4');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $next = $t->visit?->currentToken('consultation');

        return back()->with('success',
            "{$t->label()} sent to the doctor's queue".($next ? " — {$next->label()}" : '').'.');
    }

    /** B4.2 — the nurse's priority call: emergency / urgent /
     *  routine + the clinical reason. Allowed while the visit sits
     *  in the triage zone; it reorders the queue, it never gates a
     *  move (D-9 owns status flow). */
    public function assess(Request $request, int $visit, VisitService $service): RedirectResponse
    {
        $v = Visit::findOrFail($visit);

        $data = $request->validate([
            'priority' => ['required', Rule::in(Visit::PRIORITIES)],
            'priority_note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->assessPriority($v, $request->user(),
                $data['priority'], $data['priority_note'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$v->visit_number} — {$data['priority']} priority.");
    }

    /** Patient left before/while triaged — cancel the visit
     *  (status, never delete — D-7); the token closes with it. */
    public function left(Request $request, int $token, VisitService $service): RedirectResponse
    {
        $t = $this->token($token);
        $visit = $t->visit;

        if (! $visit) {
            abort(404);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $service->transition($visit, 'cancelled', $request->user(), $data['reason'], 'B3.4');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$visit->visit_number} cancelled — patient left.");
    }

    /** Tokens on this lane are triage-point only — another point's
     *  token is simply not here (404, same as out-of-scope). */
    protected function token(int $id): QueueToken
    {
        return QueueToken::query()
            ->where('service_point', self::POINT)
            ->findOrFail($id);
    }

    /** Shared op wrapper — identical error/flash handling per action. */
    protected function act(Request $request, VisitService $service, int $tokenId, string $method, \Closure $message): RedirectResponse
    {
        $token = $this->token($tokenId);

        try {
            $service->{$method}($token, $request->user(), 'B3.4');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $message($token));
    }
}
