<?php

namespace App\Http\Controllers;

use App\Models\QueueToken;
use App\Models\ServicePoint;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B3.2 — the queue desk: call / start / no-answer / recall / done
 *  over today's tokens at a service point. The desk is generic —
 *  triage now, consultation the moment B3.4's send-to-doctor feeds
 *  it; the SERVICE_FLOW map owns what each action does to the visit.
 *  Tokens are facility-scoped (S-1) and fetched explicitly
 *  post-middleware (S-5); every mutation is audited (U-2). */
class QueueController extends Controller
{
    /** Desk surface — one day's queue at one service point. */
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.2',
            reason: 'Queue desk viewed');

        $enabled = QueueToken::enabledPoints($request->user()->company_id);
        $point = $request->query('point', $enabled[0] ?? 'reception');
        // A10.2 — a disabled lane is hidden from the desk entirely.
        if (! in_array($point, $enabled, true)) {
            $point = $enabled[0] ?? 'reception';
        }

        // The desk defaults to today; a picked range widens the window.
        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $tokens = QueueToken::query()
            ->whereDate('queue_date', '>=', $from)
            ->whereDate('queue_date', '<=', $to)
            ->where('service_point', $point)
            ->with([
                'visit:id,visit_number,patient_id,doctor_profile_id,visit_type,status,arrived_at,priority',
                'visit.patient:id,mrn,first_name,middle_name,last_name',
                'visit.doctorProfile:id,name',
                'counter:id,name',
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
            'counter' => $t->counter?->name,
            'waited_min' => max(0, (int) $t->created_at->diffInMinutes(now())),
            'visit_number' => $t->visit?->visit_number,
            'visit_type' => $t->visit?->visit_type,
            'visit_status' => $t->visit?->status,
            'priority' => $t->visit?->priority,
            'patient' => $t->visit?->patient ? [
                'id' => $t->visit->patient->id,
                'name' => $t->visit->patient->fullName(),
                'mrn' => $t->visit->patient->mrn,
            ] : null,
            'doctor' => $t->visit?->doctorProfile?->name,
        ];

        $byStatus = $tokens->groupBy('status');

        return Inertia::render('Visits/QueueDesk', [
            'servicePoint' => $point,
            'servicePoints' => QueueToken::pointOptions($request->user()->company_id),
            // A10.3 — desks the caller may announce from at this lane.
            'counterOptions' => ServicePoint::query()->where('active', true)
                ->where('point', $point)->orderBy('name')->get(['id', 'name']),
            'waiting' => $byStatus->get('waiting', collect())->map($row)->values()->all(),
            'called' => $byStatus->get('called', collect())->map($row)->values()->all(),
            'inService' => $byStatus->get('in_service', collect())->map($row)->values()->all(),
            'noAnswer' => $byStatus->get('no_answer', collect())->map($row)->values()->all(),
            'stats' => [
                'waiting' => $byStatus->get('waiting', collect())->count(),
                'called' => $byStatus->get('called', collect())->count(),
                'in_service' => $byStatus->get('in_service', collect())->count(),
                'no_answer' => $byStatus->get('no_answer', collect())->count(),
                'done' => $byStatus->get('done', collect())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Call the next waiting token at the desk's service point. */
    public function callNext(Request $request, VisitService $service): RedirectResponse
    {
        $data = $request->validate([
            'service_point' => ['required',
                Rule::in(QueueToken::enabledPoints($request->user()->company_id))],
            'counter_id' => ['nullable', 'integer',
                Rule::exists('service_points', 'id')
                    ->where('company_id', $request->user()->company_id)],
        ]);

        try {
            $token = $service->callNext($data['service_point'], $request->user(),
                'B3.2', $data['counter_id'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Called {$token->label()} — {$token->visit?->patient?->fullName()}.");
    }

    /** Call a specific waiting token. */
    public function call(Request $request, int $token, VisitService $service): RedirectResponse
    {
        $request->validate([
            'counter_id' => ['nullable', 'integer',
                Rule::exists('service_points', 'id')
                    ->where('company_id', $request->user()->company_id)],
        ]);

        return $this->act($request, $service, QueueToken::query()->findOrFail($token),
            'call', fn ($t) => "Called {$t->label()}.",
            $request->integer('counter_id') ?: null);
    }

    /** The desk only announces — service happens on the point's own
     *  lane (triage lane, doctor worklist). Start stays refused here
     *  even for a token that would otherwise accept it. */
    public function start(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return back()->withErrors([
            'token' => 'The queue desk only calls — service happens on the point\'s lane.',
        ]);
    }

    /** Called but nobody answered. */
    public function noAnswer(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return $this->act($request, $service, QueueToken::query()->findOrFail($token),
            'noAnswer', fn ($t) => "{$t->label()} marked no-answer.");
    }

    /** Re-announce a parked no-answer token. */
    public function recall(Request $request, int $token, VisitService $service): RedirectResponse
    {
        $request->validate([
            'counter_id' => ['nullable', 'integer',
                Rule::exists('service_points', 'id')
                    ->where('company_id', $request->user()->company_id)],
        ]);

        return $this->act($request, $service, QueueToken::query()->findOrFail($token),
            'recall', fn ($t) => "Recalled {$t->label()}.",
            $request->integer('counter_id') ?: null);
    }

    /** The desk only announces — completion belongs to the lane. */
    public function done(Request $request, int $token, VisitService $service): RedirectResponse
    {
        return back()->withErrors([
            'token' => 'The queue desk only calls — completion happens on the point\'s lane.',
        ]);
    }

    /** Shared op wrapper: scoped fetch happened at the call site
     *  (S-5); service exceptions surface as form errors, successes as
     *  flash — identical handling for all five actions. */
    protected function act(Request $request, VisitService $service, QueueToken $token, string $method, \Closure $message, ?int $counterId = null): RedirectResponse
    {
        try {
            $service->{$method}($token, $request->user(), 'B3.2', $counterId);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $message($token));
    }
}
