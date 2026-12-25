<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\NumberSequence;
use App\Models\Patient;
use App\Models\QueueCounter;
use App\Models\QueueToken;
use App\Models\ServicePoint;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B3.x — visit lifecycle business rules (K-4: one place for UI, API,
 *  jobs). checkInFromAppointment is THE funnel: B2.3's check-in, B2.4's
 *  walk-in and B3.1's desk all land here so "arrived ⇒ open visit +
 *  triage token" holds for every caller.
 *
 *  Safety: visits/appointments/queue_tokens are written inside one
 *  transaction; the VIS number is allocated by NumberSequence under
 *  the row lock (D-10); the unique open_key makes concurrent check-ins
 *  of one patient serialise instead of duplicating (V-8); a second
 *  check-in of an already-linked appointment returns the original
 *  visit (idempotent). Status moves go only through the enforced map
 *  and mirror onto the linked booking (D-9). */
class VisitService
{
    public function __construct(protected ChargeService $charges) {}

    /** Visit status → appointment status mirror (only the states a
     *  booking understands; queue stages leave it at checked_in). */
    protected const APPOINTMENT_MIRROR = [
        'in_consultation' => 'in_consultation',
        'completed' => 'completed',
        'cancelled' => 'cancelled',
    ];

    /** B3.2 — service-point → visit-state flow: which visit status a
     *  token waits in, which it serves in (start), which it leaves
     *  behind when service ends (complete), and the next queue the
     *  visit joins on that completion. lab/radiology/pharmacy/billing
     *  wire in when their phases ship. */
    public const SERVICE_FLOW = [
        'reception' => [
            'waiting_state' => 'waiting_triage',
            'serving_state' => 'waiting_triage',
            'done_state' => 'waiting_triage',
            'next_point' => 'triage',
            // The queue desk only announces — calling hands the visit
            // a triage token; the desk itself never serves.
            'calling_only' => true,
        ],
        'triage' => [
            'waiting_state' => 'waiting_triage',
            'serving_state' => 'in_triage',
            'done_state' => 'waiting_doctor',
            'next_point' => 'consultation',
        ],
        'consultation' => [
            'waiting_state' => 'waiting_doctor',
            'serving_state' => 'in_consultation',
            'done_state' => 'completed',
            'next_point' => null,
        ],
    ];

    /** B3.1/B2.3/B2.4 — an appointment's patient arrived. Transitions
     *  a `scheduled` booking to checked_in, then opens the visit +
     *  triage token. Already-checked-in bookings skip straight to
     *  visit creation (B2.4 walk-ins arrive checked in). */
    public function checkInFromAppointment(Appointment $appointment, User $actor, ?string $notes = null): Visit
    {
        if ($appointment->appointment_date->isFuture()) {
            throw ValidationException::withMessages([
                'status' => "Can't check in before the appointment day.",
            ]);
        }

        return DB::transaction(function () use ($appointment, $actor, $notes) {
            if ($appointment->status === 'scheduled') {
                app(AppointmentService::class)->transition($appointment, 'checked_in', $actor);
            } elseif ($appointment->status !== 'checked_in') {
                throw ValidationException::withMessages([
                    'status' => "A {$appointment->status} appointment can't be checked in.",
                ]);
            }

            // Idempotent — a repeated check-in returns the original
            // visit; a closed visit stays dead (D-7 — never reopened).
            if ($existing = $appointment->visit()->first()) {
                if ($existing->isOpen()) {
                    return $existing;
                }
                throw ValidationException::withMessages([
                    'status' => "Visit {$existing->visit_number} for this booking is {$existing->status}.",
                ]);
            }

            return $this->openVisit($actor, [
                'visit_type' => 'appointment',
                'patient_id' => $appointment->patient_id,
                'appointment_id' => $appointment->id,
                'doctor_profile_id' => $appointment->doctor_profile_id,
                'check_in_notes' => $notes,
            ]);
        });
    }

    /** B3.1 — no booking: the desk registers the patient straight into
     *  the queue (triage decides routing; the doctor may stay unset). */
    public function checkInWalkIn(Patient $patient, ?DoctorProfile $doctor, string $visitType, ?string $notes, User $actor): Visit
    {
        return DB::transaction(fn () => $this->openVisit($actor, [
            'visit_type' => $visitType,
            'patient_id' => $patient->id,
            'appointment_id' => null,
            'doctor_profile_id' => $doctor?->id,
            'check_in_notes' => $notes,
        ]));
    }

    /** The shared open-visit write: number, guard, first triage token,
     *  audit — all inside the caller's transaction. */
    protected function openVisit(User $actor, array $attrs): Visit
    {
        // Friendly check first — the open_key unique index is the
        // authoritative race guard below.
        $open = Visit::withoutGlobalScopes()->where('open_key', $attrs['patient_id'])->first();
        if ($open) {
            throw ValidationException::withMessages([
                'patient_id' => "Patient already has an open visit — {$open->visit_number}.",
            ]);
        }

        try {
            $visit = Visit::create([
                'visit_number' => NumberSequence::next($actor->company_id, 'VIS'),
                'status' => 'waiting_triage',
                'open_key' => $attrs['patient_id'],
                'arrived_at' => now(),
                ...$attrs,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Match the violated constraint's name — the exception's
            // embedded SQL lists open_key on EVERY visit insert, so a
            // blind contains() masks unrelated insert failures.
            if (str($e->getMessage())->before('SQL:')->contains('open_key')) {
                throw ValidationException::withMessages([
                    'patient_id' => 'Patient already has an open visit.',
                ]);
            }
            throw $e;
        }

        // B9.2 — an armed registration service item auto-bills the
        // visit inside this same transaction (no-op when unarmed).
        $this->charges->postAutoCharge($visit, 'registration', $actor);

        // 'consult_checkin' — the pay-before-doctor consult fee, priced
        // by the visit's doctor (snapshot → live fee → tariff ladder).
        $this->charges->postAutoCharge($visit, 'consult_checkin', $actor, $visit->doctorProfile);

        // B9.2 gate — the queue-desk token only issues once the armed
        // check-in consult fee stops being collectable: unpaid bills
        // keep the patient out of the queue until the till, a deposit,
        // a waiver, or sponsor papering settles them.
        $token = $this->charges->consultFeeOutstanding($visit)
            ? null
            : $this->issueToken($visit, 'reception');

        // 'queue_number' — keys containing 'token' are redacted by
        // AuditLogger's secret scrub.
        AuditLogger::record('create', $visit,
            new: [...$this->audited($visit),
                'queue_number' => $token?->label() ?? 'held-unpaid-consult-fee'],
            module: 'visits', pageKey: 'B3.1',
            reason: $attrs['visit_type'] === 'appointment' ? 'Checked in from appointment' : 'Walk-in check-in');

        return $visit;
    }

    /** Issue the day's next token for a service point — counter row
     *  lock makes concurrent check-ins serialise (one caller may wait
     *  on the row lock; nobody shares a number). */
    public function issueToken(Visit $visit, string $servicePoint): QueueToken
    {
        // A10.2 — a disabled lane refuses new tokens; the desk/board
        // already hides it, this catches programmatic sends.
        if (! QueueToken::pointEnabled($servicePoint, $visit->company_id)) {
            throw ValidationException::withMessages([
                'service_point' => 'The '.QueueToken::pointLabel($servicePoint, $visit->company_id).' lane is disabled — re-enable it under Settings → Queue points.',
            ]);
        }

        $date = now()->toDateString();

        // whereDate — the cast stores 'Y-m-d H:i:s' on SQLite; comparing
        // raw strings misses the row and falls through to the insert.
        $lookup = fn () => QueueCounter::query()
            ->where('service_point', $servicePoint)
            ->where('branch_id', $visit->branch_id)
            ->whereDate('queue_date', $date)
            ->lockForUpdate()->first();

        $counter = $lookup();
        if (! $counter) {
            try {
                $counter = QueueCounter::create([
                    'service_point' => $servicePoint,
                    'queue_date' => $date,
                    'branch_id' => $visit->branch_id,
                    'counter' => 0,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // Another transaction created it first — take the row lock.
                $counter = $lookup();
            }
        }
        $counter->increment('counter');

        return QueueToken::create([
            'visit_id' => $visit->id,
            'service_point' => $servicePoint,
            'token_number' => $counter->counter,
            'queue_date' => $date,
            'status' => 'waiting',
        ]);
    }

    /** B9.2 gate release — the queue-desk token deferred at check-in
     *  issues once the consult fee settles; idempotent so every
     *  settlement path can call it blindly. */
    public function ensureEntryToken(Visit $visit): QueueToken
    {
        return $visit->queueTokens()->where('service_point', 'reception')->latest('id')->first()
            ?? $this->issueToken($visit, 'reception');
    }

    /** D-9 — the only way a visit status changes. Terminal states
     *  release open_key; open queue tokens close; the linked booking
     *  mirrors the states it understands (checked_in stays while the
     *  visit moves through queue stages). */
    public function transition(Visit $visit, string $to, User $actor, ?string $reason = null, string $pageKey = 'B3.1'): Visit
    {
        if (! $visit->canTransitionTo($to)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move from {$visit->status} to {$to}.",
            ]);
        }

        return DB::transaction(function () use ($visit, $to, $actor, $reason, $pageKey) {
            $old = ['status' => $visit->status];
            $now = now();

            $visit->status = $to;
            match ($to) {
                'completed' => tap($visit, function ($v) use ($now) {
                    $v->completed_at = $now;
                    $v->open_key = null;
                }),
                'cancelled' => tap($visit, function ($v) use ($now, $actor, $reason) {
                    $v->cancelled_at = $now;
                    $v->cancelled_by = $actor->id;
                    $v->cancellation_reason = $reason;
                    $v->open_key = null;
                }),
                default => null,
            };
            $visit->save();

            // A cancelled/completed visit is out of every queue —
            // parked no-answer tokens close too.
            if (! $visit->isOpen()) {
                $visit->queueTokens()->whereIn('status', ['waiting', 'called', 'in_service', 'no_answer'])
                    ->update(['status' => 'skipped', 'done_at' => $now]);

                // …and a terminal visit can't carry open encounters —
                // closing them is what finally freezes every B5.x
                // writer (D-7/D-9): notes, diagnoses, orders, letters.
                foreach ($visit->encounters()->whereNull('ended_at')->get() as $enc) {
                    $enc->forceFill(['ended_at' => $now])->save();
                    AuditLogger::record('update', $enc,
                        old: ['ended_at' => null], new: ['ended_at' => $now->toIso8601String()],
                        module: 'consultations', pageKey: $pageKey,
                        reason: "Encounter closed — {$visit->visit_number} {$to}");
                }
            }

            // Mirror onto the linked booking where the status maps
            // (canTransitionTo keeps this a no-op when the appointment
            // is already past that point — also breaks mirror loops).
            $mirror = self::APPOINTMENT_MIRROR[$to] ?? null;
            if ($mirror && ($apt = $visit->appointment) && $apt->canTransitionTo($mirror)) {
                app(AppointmentService::class)->transition(
                    $apt, $mirror, $actor,
                    $reason ?? "Visit {$visit->visit_number} → ".str_replace('_', ' ', $to)
                );
            }

            AuditLogger::record('update', $visit, old: $old,
                new: ['status' => $to], module: 'visits',
                pageKey: $pageKey,
                reason: $reason ?? ucfirst(str_replace('_', ' ', $to)));

            return $visit;
        });
    }

    /** B4.2 — record the nurse's priority assessment on a visit that
     *  is still in the triage zone (waiting or with the nurse). Once
     *  the visit is sent to the doctor the triage assessment locks —
     *  the consultation queue consumes it read-only. Priority orders
     *  the queue, it never gates a move (D-9 owns status flow). */
    public function assessPriority(Visit $visit, User $actor, string $priority, ?string $note = null, string $pageKey = 'B4.2'): Visit
    {
        if (! in_array($priority, Visit::PRIORITIES, true)) {
            throw ValidationException::withMessages([
                'priority' => 'Unknown priority — pick routine, urgent or emergency.',
            ]);
        }

        if (! in_array($visit->status, ['waiting_triage', 'in_triage'], true)) {
            throw ValidationException::withMessages([
                'visit' => "Priority is assessed in triage — {$visit->visit_number} is "
                    .str_replace('_', ' ', $visit->status).'.',
            ]);
        }

        return DB::transaction(function () use ($visit, $actor, $priority, $note, $pageKey) {
            $old = ['priority' => $visit->priority, 'priority_note' => $visit->priority_note];

            $visit->forceFill([
                'priority' => $priority,
                'priority_note' => $note,
                'priority_set_by' => $actor->id,
                'priority_set_at' => now(),
            ])->save();

            AuditLogger::record('update', $visit, old: $old,
                new: ['priority' => $priority, 'priority_note' => $note],
                module: 'visits', pageKey: $pageKey,
                reason: "Triage priority → {$priority}");

            return $visit;
        });
    }

    /** The other mirror direction — a booking-side move (B2.3's own
     *  action buttons, the walk-in funnel) walks its visit along the
     *  legal path to the matching status so the queue never diverges.
     *  If no legal path exists the visit is left as-is (e.g. a booking
     *  cancelled while its visit is already in consultation). */
    public function syncFromAppointment(Appointment $appointment, string $to, User $actor, ?string $reason = null): void
    {
        $visit = $appointment->visit()->first();
        if (! $visit || ! $visit->isOpen()) {
            return;
        }

        $path = $this->pathTo($visit->status, $to);
        if ($path === null) {
            return;
        }

        foreach ($path as $step) {
            $this->transition($visit, $step, $actor,
                $reason ?? "Appointment {$appointment->appointment_number} → ".str_replace('_', ' ', $to));
        }
    }

    /** Shortest legal route between two statuses on TRANSITIONS —
     *  null when unreachable (BFS over the D-9 map). */
    protected function pathTo(string $from, string $to): ?array
    {
        if ($from === $to) {
            return [];
        }

        $queue = [[$from, []]];
        $seen = [$from => true];
        while ($queue) {
            [$s, $path] = array_shift($queue);
            foreach (Visit::TRANSITIONS[$s] ?? [] as $next) {
                if (isset($seen[$next])) {
                    continue;
                }
                $steps = [...$path, $next];
                if ($next === $to) {
                    return $steps;
                }
                $seen[$next] = true;
                $queue[] = [$next, $steps];
            }
        }

        return null;
    }

    /** B3.2 — the queue desk's token operations. Pure queue moves
     *  (call/no_answer/recall) touch only the token; start/complete
     *  step the visit onto the point's serving/done state through the
     *  enforced transition map — the same legal path every other
     *  surface uses, so the queue can never strand a visit.
     *
     *  Every op guards today's queue_date — yesterday's parked tokens
     *  are debris, not live work. */

    /** Announce the day's first waiting token at a service point. */
    public function callNext(string $servicePoint, User $actor, string $pageKey = 'B3.2', ?int $counterId = null): QueueToken
    {
        // B4.2 — clinical order: emergencies first, then token order.
        $token = QueueToken::query()
            ->where('service_point', $servicePoint)
            ->whereDate('queue_date', now()->toDateString())
            ->where('status', 'waiting')
            ->orderByVisitPriority()
            ->first();

        if (! $token) {
            throw ValidationException::withMessages([
                'token' => 'No one is waiting at '.str_replace('_', ' ', $servicePoint).'.',
            ]);
        }

        return $this->call($token, $actor, $pageKey, $counterId);
    }

    /** Announce a specific waiting token. `counterId` (A10.3) records
     *  which physical desk called — validated against the token's
     *  lane and facility so one branch can't stamp another's desk. */
    public function call(QueueToken $token, User $actor, string $pageKey = 'B3.2', ?int $counterId = null): QueueToken
    {
        $this->assertLive($token);
        $counter = $this->assertCounter($counterId, $token);

        if ($token->status !== 'waiting') {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — only waiting tokens can be called.",
            ]);
        }

        $token->forceFill(['status' => 'called', 'called_at' => now(),
            'counter_id' => $counter?->id])->save();
        $this->auditToken($token, 'waiting', $actor, "Called {$token->label()}", $pageKey);

        // A calling-desk call hands the visit to the next point — the
        // announcement IS the hand-off (reception → triage lane).
        $this->handOff($token);

        return $token;
    }

    /** Calling-desk hand-off — mint the visit's token at the flow's
     *  next point so the patient joins that lane the moment they're
     *  announced. Idempotent: an already-live downstream token is
     *  never duplicated (recalls re-announce, they don't re-queue). */
    protected function handOff(QueueToken $token): void
    {
        $flow = self::SERVICE_FLOW[$token->service_point];
        if (! ($flow['calling_only'] ?? false) || ! $flow['next_point']) {
            return;
        }

        // A10.2 — the next lane is administratively disabled: the
        // announcement still stands, the visit just doesn't join it.
        if (! QueueToken::pointEnabled($flow['next_point'], $token->company_id)) {
            return;
        }

        $live = $token->visit->queueTokens()
            ->where('service_point', $flow['next_point'])
            ->whereDate('queue_date', $token->queue_date->toDateString())
            ->whereIn('status', ['waiting', 'called', 'in_service'])
            ->exists();
        if (! $live) {
            $this->issueToken($token->visit, $flow['next_point']);
        }
    }

    /** The desk call went nowhere — pull the handed-off token back
     *  while it's still only waiting (a patient already called or in
     *  service downstream really did arrive; leave them). */
    protected function pullHandOff(QueueToken $token): void
    {
        $flow = self::SERVICE_FLOW[$token->service_point];
        if (! ($flow['calling_only'] ?? false) || ! $flow['next_point']) {
            return;
        }

        $token->visit->queueTokens()
            ->where('service_point', $flow['next_point'])
            ->whereDate('queue_date', $token->queue_date->toDateString())
            ->where('status', 'waiting')
            ->update(['status' => 'skipped', 'done_at' => now()]);
    }

    /** The called patient reached the point — service begins and the
     *  visit steps into the point's serving state (triage call →
     *  in_triage, doctor call → in_consultation). */
    public function start(QueueToken $token, User $actor, string $pageKey = 'B3.2'): QueueToken
    {
        $this->assertLive($token);

        if (($flow = self::SERVICE_FLOW[$token->service_point]) && ($flow['calling_only'] ?? false)) {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is a calling-desk call — it only announces; service is on the next lane.",
            ]);
        }

        if ($token->status !== 'called') {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — call the patient first.",
            ]);
        }

        return DB::transaction(function () use ($token, $actor, $flow, $pageKey) {
            $token->forceFill(['status' => 'in_service', 'started_at' => now()])->save();
            $this->auditToken($token, 'called', $actor, "Serving {$token->label()}", $pageKey);

            // The patient answered at a real lane — close out any
            // calling desk's still-open announcement for them.
            QueueToken::where('visit_id', $token->visit_id)
                ->whereDate('queue_date', $token->queue_date->toDateString())
                ->whereIn('service_point', self::callingPoints())
                ->where('status', 'called')
                ->update(['status' => 'done', 'done_at' => now()]);

            $this->transition($token->visit, $flow['serving_state'], $actor,
                "Token {$token->label()} in service", $pageKey);

            return $token;
        });
    }

    /** A10.3 — the desk a call was announced from must serve this
     *  token's lane at this token's facility and be active. */
    protected function assertCounter(?int $counterId, QueueToken $token): ?ServicePoint
    {
        if (! $counterId) {
            return null;
        }

        $counter = ServicePoint::query()->find($counterId);
        if (! $counter || ! $counter->active
            || $counter->point !== $token->service_point
            || $counter->branch_id !== $token->branch_id) {
            throw ValidationException::withMessages([
                'counter_id' => 'That desk doesn\'t serve this queue lane at this facility.',
            ]);
        }

        return $counter;
    }

    /** Service points that only announce (reception desk today). */
    protected static function callingPoints(): array
    {
        return array_keys(array_filter(self::SERVICE_FLOW,
            fn (array $f) => $f['calling_only'] ?? false));
    }

    /** Called but nobody came — parked as no-answer for a later
     *  recall; the visit stays queued (it still needs service). */
    public function noAnswer(QueueToken $token, User $actor, string $pageKey = 'B3.2'): QueueToken
    {
        $this->assertLive($token);

        if ($token->status !== 'called') {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — only a called token can go unanswered.",
            ]);
        }

        $token->forceFill(['status' => 'no_answer'])->save();
        $this->auditToken($token, 'called', $actor, "No answer — {$token->label()}", $pageKey);

        // They never walked over — pull the handed-off token so the
        // next lane doesn't call a ghost.
        $this->pullHandOff($token);

        return $token;
    }

    /** Re-announce a parked no-answer token. */
    public function recall(QueueToken $token, User $actor, string $pageKey = 'B3.2', ?int $counterId = null): QueueToken
    {
        $this->assertLive($token);
        $counter = $this->assertCounter($counterId, $token);

        if ($token->status !== 'no_answer') {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — only no-answer tokens are recalled.",
            ]);
        }

        $token->forceFill([
            'status' => 'called',
            'called_at' => now(),
            'counter_id' => $counter?->id ?? $token->counter_id,
            'recall_count' => $token->recall_count + 1,
        ])->save();
        $this->auditToken($token, 'no_answer', $actor, "Recalled {$token->label()}", $pageKey);

        // Re-announced — hand them to the next lane again (no-op if
        // the earlier hand-off is still live).
        $this->handOff($token);

        return $token;
    }

    /** Called too early, or the patient asked to sit back down —
     *  a token-only move (the visit never entered service). */
    public function returnToWaiting(QueueToken $token, User $actor, string $pageKey = 'B3.2'): QueueToken
    {
        $this->assertLive($token);

        if (! in_array($token->status, ['called', 'no_answer'], true)) {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — only called or parked tokens return to waiting.",
            ]);
        }

        $old = $token->status;
        $token->forceFill(['status' => 'waiting'])->save();
        $this->auditToken($token, $old, $actor, "Back to waiting — {$token->label()}", $pageKey);

        // Sat back down — pull the premature hand-off too.
        $this->pullHandOff($token);

        return $token;
    }

    /** Service ends at this point: token done, the visit moves to the
     *  flow's done state through the D-9 map, and the visit joins the
     *  next queue when the flow defines one (triage → consultation).
     *  Completing the last point ends the visit outright. Handoff
     *  fields (doctor + routing note) apply only on a next_point
     *  completion — B3.4's send-to-doctor. */
    public function complete(QueueToken $token, User $actor, ?int $doctorProfileId = null, ?string $triageNotes = null, string $pageKey = 'B3.2'): QueueToken
    {
        $this->assertLive($token);

        if ($token->status !== 'in_service') {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} is {$token->status} — start service first.",
            ]);
        }

        return DB::transaction(function () use ($token, $actor, $doctorProfileId, $triageNotes, $pageKey) {
            $flow = self::SERVICE_FLOW[$token->service_point];
            $visit = $token->visit;

            $token->forceFill(['status' => 'done', 'done_at' => now()])->save();

            // Handoff fields — the visit's save inside transition()
            // persists them alongside the status change.
            $handoffOld = null;
            if ($flow['next_point']) {
                $handoffOld = $visit->only(['doctor_profile_id', 'triage_notes']);
                if ($doctorProfileId !== null) {
                    $visit->doctor_profile_id = $doctorProfileId;
                }
                if ($triageNotes !== null) {
                    $visit->triage_notes = $triageNotes;
                }
            }

            $this->transition($visit, $flow['done_state'], $actor,
                "Token {$token->label()} done", $pageKey);

            $next = $flow['next_point'] ? $this->issueToken($visit, $flow['next_point']) : null;

            // The routing decision is material — audit it separately
            // from the token close (U-2).
            if ($handoffOld !== null
                && ($handoffOld['doctor_profile_id'] !== $visit->doctor_profile_id
                    || $handoffOld['triage_notes'] !== $visit->triage_notes)) {
                AuditLogger::record('update', $visit,
                    old: $handoffOld,
                    new: $visit->only(['doctor_profile_id', 'triage_notes']),
                    module: 'visits', pageKey: $pageKey,
                    reason: "Sent to doctor — {$token->label()}", user: $actor);
            }

            $this->auditToken($token, 'in_service', $actor,
                "Done {$token->label()}".($next ? " — joined {$next->label()}" : ''), $pageKey);

            return $token;
        });
    }

    /** Shared guards for every desk op: the token must belong to
     *  today's queue — a stale date is queue debris, not live work. */
    protected function assertLive(QueueToken $token): void
    {
        if (! $token->queue_date->isToday()) {
            throw ValidationException::withMessages([
                'token' => "{$token->label()} belongs to {$token->queue_date->format('d/m/Y')}'s queue.",
            ]);
        }
    }

    protected function auditToken(QueueToken $token, string $from, User $actor, string $reason, string $pageKey = 'B3.2'): void
    {
        AuditLogger::record('update', $token,
            old: ['status' => $from],
            new: ['status' => $token->status],
            module: 'visits', pageKey: $pageKey,
            reason: $reason, user: $actor);
    }

    protected function audited(Visit $v): array
    {
        return $v->only([
            'visit_number', 'patient_id', 'appointment_id',
            'doctor_profile_id', 'visit_type', 'status', 'arrived_at',
            'check_in_notes',
        ]);
    }
}
