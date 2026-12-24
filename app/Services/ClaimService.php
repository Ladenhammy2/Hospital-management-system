<?php

namespace App\Services;

use App\Models\InsuranceClaim;
use App\Models\InsuranceClaimEvent;
use App\Models\InsurancePreauth;
use App\Models\InsuranceRemittance;
use App\Models\InsuranceRemittanceAllocation;
use App\Models\Invoice;
use App\Models\NumberSequence;
use App\Models\PatientSponsor;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B11 — insurance claim lifecycle. ChargeService owns B9 preparation
 *  (`CLM-*` shell); this service owns everything after `submitted`:
 *  pre-authorization (B11.1), tracking verbs (B11.3), remittances
 *  (B11.4), rejection/resubmission (B11.5). Every lifecycle transition
 *  funnels through postClaimEvent — the B11.3 feed is the single
 *  append-only trail. */
class ClaimService
{
    // ---------- B11.3 — the event feed (single writer) ----------

    /** One row on the tracking ledger + the claim's last_event_at.
     *  Always called inside the caller's transaction. */
    public function postClaimEvent(InsuranceClaim $claim, string $event,
        ?string $note, User $actor): InsuranceClaimEvent
    {
        $row = InsuranceClaimEvent::create([
            'insurance_claim_id' => $claim->id,
            'event' => $event,
            'note' => $note ? mb_substr(trim($note), 0, 500) : null,
            'created_by' => $actor->id,
        ]);
        $claim->forceFill(['last_event_at' => $row->created_at])->save();

        return $row;
    }

    // ---------- B11.1 — pre-authorization ----------

    /** Raise a pre-auth request against a coverage link. The window is
     *  the REQUESTED period — the insurer's granted window lands at
     *  verdict. Coverage must be in force (B9.5's same rule). */
    public function requestPreauth(PatientSponsor $coverage, float $amount,
        ?array $window, ?string $note, User $actor): InsurancePreauth
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be positive.']);
        }
        if (! $coverage->isCurrent()) {
            throw ValidationException::withMessages([
                'coverage' => 'This coverage is out of force — pre-auth only rides live links.',
            ]);
        }

        return DB::transaction(function () use ($coverage, $amount, $window, $note, $actor) {
            $preauth = InsurancePreauth::create([
                'preauth_number' => NumberSequence::next($coverage->company_id, 'PAU'),
                'patient_id' => $coverage->patient_id,
                'patient_sponsor_id' => $coverage->id,
                'sponsor_id' => $coverage->sponsor_id,
                'amount_requested' => $amount,
                'valid_from' => $window['from'] ?? null,
                'valid_to' => $window['to'] ?? null,
                'status' => 'draft',
                'note' => $note ? mb_substr(trim($note), 0, 500) : null,
                'requested_by' => $actor->id,
            ]);

            AuditLogger::record('create', $preauth, new: [
                'preauth' => $preauth->preauth_number,
                'sponsor' => $coverage->sponsor?->name,
                'amount' => $amount,
            ], module: 'billing', pageKey: 'B11.1',
                reason: 'Pre-authorization requested', user: $actor);

            return $preauth;
        });
    }

    /** draft → submitted — the request left for the insurer. */
    public function submitPreauth(InsurancePreauth $preauth, User $actor): InsurancePreauth
    {
        return DB::transaction(function () use ($preauth, $actor) {
            $preauth = InsurancePreauth::whereKey($preauth->id)->lockForUpdate()->firstOrFail();
            if (! $preauth->isDraft()) {
                throw ValidationException::withMessages([
                    'preauth' => "This pre-auth is already {$preauth->status}.",
                ]);
            }
            $preauth->forceFill([
                'status' => 'submitted',
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ])->save();

            AuditLogger::record('update', $preauth,
                old: ['status' => 'draft'], new: ['status' => 'submitted'],
                module: 'billing', pageKey: 'B11.1',
                reason: "Pre-auth {$preauth->preauth_number} sent to {$preauth->sponsor?->name}",
                user: $actor);

            return $preauth;
        });
    }

    /** Record the insurer's verdict — approve-cap act. Approved needs
     *  a positive amount (the insurer may grant less than asked —
     *  partial headroom is honoured by the gate); rejected needs a
     *  reason. The verdict window overrides the requested one. */
    public function recordVerdict(InsurancePreauth $preauth, string $verdict,
        ?float $approvedAmount, ?string $insurerRef, ?array $validity,
        ?string $reason, User $actor): InsurancePreauth
    {
        return DB::transaction(function () use ($preauth, $verdict, $approvedAmount, $insurerRef, $validity, $reason, $actor) {
            $preauth = InsurancePreauth::whereKey($preauth->id)->lockForUpdate()->firstOrFail();
            if ($preauth->status !== 'submitted') {
                throw ValidationException::withMessages([
                    'preauth' => $preauth->isDraft()
                        ? 'Submit the request to the insurer first.'
                        : "A verdict is already on file — {$preauth->status}.",
                ]);
            }

            if ($verdict === 'approved') {
                if (! $approvedAmount || $approvedAmount <= 0) {
                    throw ValidationException::withMessages([
                        'amount_approved' => 'An approval must carry the granted amount.',
                    ]);
                }
                $preauth->forceFill([
                    'status' => 'approved',
                    'amount_approved' => $approvedAmount,
                    'insurer_ref' => $insurerRef ? mb_substr(trim($insurerRef), 0, 60) : null,
                    'valid_from' => $validity['from'] ?? $preauth->valid_from,
                    'valid_to' => $validity['to'] ?? $preauth->valid_to,
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                ])->save();
            } else {
                if (! trim((string) $reason)) {
                    throw ValidationException::withMessages([
                        'reason' => 'A rejection needs the insurer\'s reason (F-4).',
                    ]);
                }
                $preauth->forceFill([
                    'status' => 'rejected',
                    'insurer_ref' => $insurerRef ? mb_substr(trim($insurerRef), 0, 60) : null,
                    'rejection_reason' => mb_substr(trim($reason), 0, 500),
                    'decided_by' => $actor->id,
                    'decided_at' => now(),
                ])->save();
            }

            AuditLogger::record('update', $preauth,
                old: ['status' => 'submitted'],
                new: ['status' => $preauth->status,
                    'amount_approved' => $preauth->amount_approved !== null ? (float) $preauth->amount_approved : null,
                    'insurer_ref' => $preauth->insurer_ref],
                module: 'billing', pageKey: 'B11.1',
                reason: "Insurer verdict recorded — {$verdict}", user: $actor);

            return $preauth;
        });
    }

    // ---------- B11.2/B11.3 — lifecycle & tracking ----------

    /** Insurer asked a question — open paper pauses at `queried`
     *  (submitted|resubmitted). Mandatory note: the question IS the
     *  record (F-4). */
    public function queryClaim(InsuranceClaim $claim, string $note, User $actor): InsuranceClaim
    {
        if (! trim($note)) {
            throw ValidationException::withMessages(['note' => 'Record what the insurer asked (F-4).']);
        }

        return DB::transaction(function () use ($claim, $note, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (! in_array($claim->status, ['submitted', 'resubmitted'], true)) {
                throw ValidationException::withMessages([
                    'claim' => "A {$claim->status} claim can't be queried — only live paper at the insurer.",
                ]);
            }

            $old = $claim->status;
            $claim->forceFill([
                'status' => 'queried',
                'queried_by' => $actor->id, 'queried_at' => now(),
                'query_note' => mb_substr(trim($note), 0, 500),
            ])->save();

            $this->postClaimEvent($claim, 'queried', $note, $actor);
            AuditLogger::record('update', $claim, old: ['status' => $old],
                new: ['status' => 'queried', 'query_note' => $claim->query_note],
                module: 'billing', pageKey: 'B11.3',
                reason: "Insurer queried claim {$claim->claim_number}", user: $actor);

            return $claim;
        });
    }

    /** Answer the insurer's query — paper goes back out as
     *  `resubmitted` (attempt++). The response note is mandatory
     *  (F-4); amount re-derives from the live bill set (F-10) and the
     *  B11.1 gate re-runs — the pre-auth window may have lapsed while
     *  the claim sat in the insurer's query pile. */
    public function answerQuery(InsuranceClaim $claim, string $note, User $actor): InsuranceClaim
    {
        if (! trim($note)) {
            throw ValidationException::withMessages(['note' => 'The response to the insurer is required (F-4).']);
        }

        // Gate pre-check outside the tx — denied audit survives.
        if ($claim->patientSponsor?->sponsor?->requires_preauth) {
            $estimate = (float) $claim->invoices()->where('status', '!=', 'cancelled')->sum('total');
            $this->assertPreauthFor($claim, $estimate, $actor);
        }

        return DB::transaction(function () use ($claim, $note, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status !== 'queried') {
                throw ValidationException::withMessages([
                    'claim' => "Only a queried claim takes an answer — this one is {$claim->status}.",
                ]);
            }

            $amount = (float) $claim->invoices()->where('status', '!=', 'cancelled')
                ->lockForUpdate()->sum('total');
            if ($amount <= 0) {
                throw ValidationException::withMessages(['claim' => 'No live bills ride on this claim.']);
            }

            if ($claim->patientSponsor?->sponsor?->requires_preauth
                && ! $this->coveringPreauth($claim->patientSponsor, $amount, $claim->id)) {
                throw ValidationException::withMessages([
                    'preauth' => 'The covering pre-auth no longer covers this amount.',
                ]);
            }

            $claim->forceFill([
                'status' => 'resubmitted',
                'amount' => $amount,
                'attempt' => $claim->attempt + 1,
                'resubmitted_by' => $actor->id, 'resubmitted_at' => now(),
            ])->save();

            $this->postClaimEvent($claim, 'answered', $note, $actor);
            AuditLogger::record('update', $claim,
                old: ['status' => 'queried'],
                new: ['status' => 'resubmitted', 'attempt' => $claim->attempt, 'amount' => $amount],
                module: 'billing', pageKey: 'B11.3',
                reason: "Query answered — claim {$claim->claim_number} resubmitted (attempt {$claim->attempt})",
                user: $actor);

            return $claim;
        });
    }

    /** Withdraw the paper. Open claims without money on them may die
     *  (draft/queried/resubmitted carry no insurer obligation yet,
     *  submitted family does — Z-4: the canceller can't be the one who
     *  sent the paper). F-1: remitted money freezes the claim —
     *  reverse remittances first. Cancellation frees the bill set for
     *  a fresh claim. */
    public function cancelClaim(InsuranceClaim $claim, string $reason, User $actor): InsuranceClaim
    {
        if (! trim($reason)) {
            throw ValidationException::withMessages(['reason' => 'A claim never dies silently — reason required (F-4).']);
        }

        // Z-4 outside the tx — denied audit survives.
        if ($claim->status !== 'draft'
            && $actor->id === ($claim->resubmitted_by ?? $claim->submitted_by)) {
            AuditLogger::record('denied', $claim, new: [
                'claim' => $claim->claim_number, 'actor' => $actor->name,
            ], module: 'billing', pageKey: 'B11.2',
                reason: 'Self-cancellation refused — the sender can\'t also kill the sent paper (Z-4)',
                user: $actor);
            throw ValidationException::withMessages([
                'claim' => 'You sent this paper — a second user must cancel it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($claim, $reason, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (! in_array($claim->status, ['draft', 'submitted', 'queried', 'resubmitted'], true)) {
                throw ValidationException::withMessages([
                    'claim' => "A {$claim->status} claim can't be cancelled.",
                ]);
            }
            // F-1 mirror — posted remittance legs are real money;
            // reverse them first, then the paper may die.
            if ($claim->amountPaid() > 0.004) {
                throw ValidationException::withMessages([
                    'claim' => 'Insurer money already landed on this claim — reverse the remittance first.',
                ]);
            }

            $old = $claim->status;
            $claim->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id, 'cancelled_at' => now(),
                'cancel_reason' => mb_substr(trim($reason), 0, 500),
            ])->save();
            // Free the bill set — invoices go back to the unclaimed pool.
            $claim->invoices()->update(['insurance_claim_id' => null]);

            $this->postClaimEvent($claim, 'cancelled', $reason, $actor);
            AuditLogger::record('update', $claim, old: ['status' => $old],
                new: ['status' => 'cancelled', 'reason' => $claim->cancel_reason],
                module: 'billing', pageKey: 'B11.2',
                reason: "Claim {$claim->claim_number} cancelled", user: $actor);

            return $claim;
        });
    }

    /** Derive part_paid/paid from posted remittance legs vs the live
     *  bill total (F-10). Called by remittance verbs; a reversal that
     *  drains the legs rolls the paper back to submitted. */
    public function syncClaimStatus(InsuranceClaim $claim, User $actor): InsuranceClaim
    {
        // Derivable statuses — `paid` included: a reversal draining its
        // legs must re-open the paper. draft/rejected/cancelled never
        // re-derive.
        if (! in_array($claim->status, [...InsuranceClaim::REMITTABLE, 'paid'], true)) {
            return $claim;
        }

        $paid = $claim->amountPaid();
        $live = $claim->liveTotal();
        $new = $paid <= 0.004 ? 'submitted'
            : ($paid >= $live - 0.004 ? 'paid' : 'part_paid');

        // Reverting to submitted only makes sense once money had landed
        // (part_paid|paid); queried/resubmitted with zero money keep
        // their finer state.
        if ($new === 'submitted' && ! in_array($claim->status, ['part_paid', 'paid'], true)) {
            return $claim;
        }
        if ($new === $claim->status) {
            return $claim;
        }

        $old = $claim->status;
        $claim->forceFill(['status' => $new])->save();
        $this->postClaimEvent($claim, $new, "Settled {$paid} of {$live}", $actor);
        AuditLogger::record('update', $claim, old: ['status' => $old],
            new: ['status' => $new, 'paid' => $paid],
            module: 'billing', pageKey: 'B11.4',
            reason: "Claim {$claim->claim_number} rolled to {$new}", user: $actor);

        return $claim;
    }

    // ---------- B11.4 — remittance posting ----------

    /** Post sponsor settlement against a claim (`RMT-*`). Finance-desk
     *  money — no cashier shift binds (D1). The allocation legs ARE the
     *  settlement: each stamps `paid_total` and rolls invoice status
     *  (F-10); the claim's status derives via syncClaimStatus.
     *
     *  $allocations may pin explicit legs ({invoice_id: amount}); null
     *  fills oldest-bill-first to the remitted amount. Every leg must
     *  ride THIS claim, be positive and within that bill's due, and the
     *  legs must sum exactly to the amount — sponsor paper never leaves
     *  an unapplied remainder (short remittance → part_paid; over → refuse). */
    public function postRemittance(InsuranceClaim $claim, float $amount, string $method,
        ?string $reference = null, ?array $allocations = null,
        ?string $clientRef = null, ?User $actor = null): InsuranceRemittance
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Remittance must be positive.']);
        }
        if (! in_array($method, InsuranceRemittance::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Unknown settlement method.']);
        }
        if (in_array($method, InsuranceRemittance::REFERENCE_REQUIRED, true) && ! trim((string) $reference)) {
            throw ValidationException::withMessages([
                'reference' => 'A bank/cheque/mobile settlement needs its instrument reference.',
            ]);
        }

        // V-8/F-5 — replay a repeated submission against the same claim.
        if ($clientRef) {
            $existing = InsuranceRemittance::where('insurance_claim_id', $claim->id)
                ->where('client_ref', $clientRef)->first();
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($claim, $amount, $method, $reference, $allocations, $clientRef, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail(); // V-9
            if (! $claim->isOpen()) {
                throw ValidationException::withMessages([
                    'claim' => "A {$claim->status} claim takes no remittance.",
                ]);
            }

            // The live bill set, locked oldest-first (V-9 order: claim → invoices).
            $invoices = $claim->invoices()->where('status', '!=', 'cancelled')
                ->lockForUpdate()->orderBy('id')->get();
            $liveDue = (float) $invoices->sum(fn (Invoice $i) => max(0.0, $i->balanceDue()));
            if ($liveDue <= 0.004) {
                throw ValidationException::withMessages(['claim' => 'Nothing outstanding on this claim.']);
            }
            if ($amount > $liveDue + 0.004) {
                throw ValidationException::withMessages([
                    'amount' => "Only {$liveDue} outstanding across the bill set — over-remittance refused.",
                ]);
            }

            // Build legs — explicit map or oldest-first fill.
            $legs = []; // invoice_id => amount
            if ($allocations) {
                foreach ($allocations as $invoiceId => $leg) {
                    $leg = (float) $leg;
                    $invoice = $invoices->firstWhere('id', (int) $invoiceId);
                    if (! $invoice) {
                        throw ValidationException::withMessages([
                            'allocations' => "Bill #{$invoiceId} doesn't ride this claim.",
                        ]);
                    }
                    if ($leg <= 0) {
                        throw ValidationException::withMessages([
                            'allocations' => 'Legs must be positive.',
                        ]);
                    }
                    if ($leg > $invoice->balanceDue() + 0.004) {
                        throw ValidationException::withMessages([
                            'allocations' => "Leg exceeds {$invoice->invoice_number}'s due.",
                        ]);
                    }
                    $legs[$invoice->id] = ($legs[$invoice->id] ?? 0) + $leg;
                }
                $sum = (float) array_sum($legs);
                if (abs($sum - $amount) > 0.004) {
                    throw ValidationException::withMessages([
                        'allocations' => "Legs sum {$sum} ≠ remittance {$amount} — sponsor paper leaves no unapplied remainder.",
                    ]);
                }
            } else {
                $remaining = $amount;
                foreach ($invoices as $invoice) {
                    if ($remaining <= 0.004) {
                        break;
                    }
                    $leg = min($invoice->balanceDue(), $remaining);
                    if ($leg > 0.004) {
                        $legs[$invoice->id] = $leg;
                        $remaining -= $leg;
                    }
                }
            }

            $remittance = InsuranceRemittance::create([
                'remittance_number' => NumberSequence::next($claim->company_id, 'RMT'),
                'sponsor_id' => $claim->sponsor_id,
                'insurance_claim_id' => $claim->id,
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'client_ref' => $clientRef,
                'status' => 'posted',
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            foreach ($legs as $invoiceId => $leg) {
                /** @var Invoice $invoice */
                $invoice = $invoices->firstWhere('id', $invoiceId);
                InsuranceRemittanceAllocation::create([
                    'insurance_remittance_id' => $remittance->id,
                    'invoice_id' => $invoice->id,
                    'amount' => $leg,
                    'applied_by' => $actor->id,
                    'applied_at' => now(),
                ]);
                $paid = (float) $invoice->paid_total + $leg;
                $invoice->forceFill([
                    'paid_total' => $paid,
                    'status' => $paid + 0.004 >= (float) $invoice->total ? 'paid' : 'part_paid',
                ])->save();
            }

            $this->postClaimEvent($claim, 'remitted',
                "{$remittance->remittance_number}: {$amount} via {$method}"
                .($reference ? " ({$reference})" : '')
                .' across '.count($legs).' bill(s)', $actor);
            $this->syncClaimStatus($claim, $actor);

            AuditLogger::record('create', $remittance, new: [
                'claim' => $claim->claim_number, 'amount' => $amount,
                'method' => $method, 'legs' => count($legs), 'by' => $actor->name,
            ], module: 'billing', pageKey: 'B11.4',
                reason: "Remittance {$remittance->remittance_number} posted", user: $actor);

            // B12 GL posting hook
            app(\App\Services\GlService::class)->postFor('claim.remitted', $claim, [
                'received_amount' => $amount,
            ], $actor);

            return $remittance;
        });
    }

    /** Reverse a posted remittance — Z-4 second-user, NO override
     *  (unwinding corporate money is the leak case; same class as
     *  B9.6). Legs unwind: paid_total decrements, invoice statuses
     *  re-roll; the claim re-opens via syncClaimStatus. F-1 — reversal
     *  never deletes the paper. */
    public function reverseRemittance(InsuranceRemittance $remittance, string $reason, User $actor): InsuranceRemittance
    {
        if (! trim($reason)) {
            throw ValidationException::withMessages(['reason' => 'A reversal needs its reason (F-4).']);
        }
        // Z-4 outside the tx — denied audit survives the rollback.
        if ((int) $remittance->received_by === (int) $actor->id) {
            AuditLogger::record('denied', $remittance, new: [
                'capability' => 'void',
                'reason' => 'Self-reversal of own remittance (Z-4)',
            ], module: 'billing', pageKey: 'B11.4', user: $actor);
            throw ValidationException::withMessages([
                'remittance' => 'You cannot reverse a remittance you posted — a second user must do it (Z-4).',
            ]);
        }

        return DB::transaction(function () use ($remittance, $reason, $actor) {
            $remittance = InsuranceRemittance::whereKey($remittance->id)->lockForUpdate()->firstOrFail();
            if ($remittance->status !== 'posted') {
                throw ValidationException::withMessages(['remittance' => 'Already reversed.']);
            }
            if ((int) $remittance->received_by === (int) $actor->id) {
                throw ValidationException::withMessages([
                    'remittance' => 'You cannot reverse a remittance you posted — a second user must do it (Z-4).',
                ]);
            }

            $claim = InsuranceClaim::whereKey($remittance->insurance_claim_id)->lockForUpdate()->firstOrFail();

            $old = ['status' => $remittance->status];
            $remittance->forceFill([
                'status' => 'reversed',
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
                'reversed_reason' => mb_substr(trim($reason), 0, 500),
            ])->save();

            // Unwind each leg — decrement paid_total, re-roll status.
            foreach ($remittance->allocations as $leg) {
                $invoice = Invoice::whereKey($leg->invoice_id)->lockForUpdate()->first();
                if (! $invoice) {
                    continue;
                }
                $paid = max(0.0, (float) $invoice->paid_total - (float) $leg->amount);
                $invoice->forceFill(['paid_total' => $paid]);
                if ($invoice->status !== 'cancelled') {
                    $invoice->forceFill([
                        'status' => $paid + 0.004 >= (float) $invoice->total
                            ? 'paid' : ($paid > 0.004 ? 'part_paid' : 'unpaid'),
                    ]);
                }
                $invoice->save();
            }

            $this->postClaimEvent($claim, 'reversed',
                "{$remittance->remittance_number}: {$reason}", $actor);
            $this->syncClaimStatus($claim, $actor);

            AuditLogger::record('reverse', $remittance, old: $old, new: [
                'status' => 'reversed', 'reason' => $reason,
                'claim_status' => $claim->fresh()->status,
            ], module: 'billing', pageKey: 'B11.4', user: $actor);

            return $remittance;
        });
    }

    // ---------- B11.5 — rejection & resubmission ----------

    /** Record the insurer's rejection — `submitted|queried|resubmitted|
     *  part_paid → rejected`. NOT a Z-4 act: the insurer decided, we
     *  record the fact — but the reason is mandatory and the insurer's
     *  own reference is captured when given (F-4). Money already
     *  landed stays landed: posted remittance legs are real money, the
     *  dead paper doesn't resurrect them. */
    public function rejectClaim(InsuranceClaim $claim, string $reason,
        ?string $insurerRef, User $actor): InsuranceClaim
    {
        if (! trim($reason)) {
            throw ValidationException::withMessages([
                'reason' => 'Record the insurer\'s rejection reason (F-4).',
            ]);
        }

        return DB::transaction(function () use ($claim, $reason, $insurerRef, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail(); // V-9
            if (! $claim->isOpen()) {
                throw ValidationException::withMessages([
                    'claim' => "A {$claim->status} claim can't be rejected — the paper isn't live at the insurer.",
                ]);
            }

            $old = $claim->status;
            $claim->forceFill([
                'status' => 'rejected',
                'rejected_by' => $actor->id, 'rejected_at' => now(),
                'rejection_reason' => mb_substr(trim($reason), 0, 500),
                'rejection_ref' => $insurerRef ? mb_substr(trim($insurerRef), 0, 80) : null,
            ])->save();

            $this->postClaimEvent($claim, 'rejected',
                trim($reason).($insurerRef ? " · ref {$insurerRef}" : ''), $actor);
            AuditLogger::record('update', $claim, old: ['status' => $old],
                new: ['status' => 'rejected', 'reason' => $claim->rejection_reason,
                    'ref' => $claim->rejection_ref],
                module: 'billing', pageKey: 'B11.5',
                reason: "Claim {$claim->claim_number} rejected", user: $actor);

            return $claim;
        });
    }

    /** Put dead paper back in play — `rejected|queried → resubmitted`.
     *  Same paper, attempt++ (V-8 keeps claim_number stable). Amount
     *  re-derives from the live bill set (F-10); the armed-sponsor
     *  pre-auth gate re-runs — the window may have lapsed while the
     *  claim sat rejected. */
    public function resubmitClaim(InsuranceClaim $claim, ?string $note, User $actor): InsuranceClaim
    {
        // Gate pre-check outside the tx — denied audit survives.
        if ($claim->patientSponsor?->sponsor?->requires_preauth) {
            $estimate = (float) $claim->invoices()->where('status', '!=', 'cancelled')->sum('total');
            $this->assertPreauthFor($claim, $estimate, $actor);
        }

        return DB::transaction(function () use ($claim, $note, $actor) {
            $claim = InsuranceClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail(); // V-9
            if (! in_array($claim->status, ['rejected', 'queried'], true)) {
                throw ValidationException::withMessages([
                    'claim' => "Only rejected or queried paper resubmits — this claim is {$claim->status}.",
                ]);
            }

            $amount = (float) $claim->invoices()->where('status', '!=', 'cancelled')
                ->lockForUpdate()->sum('total');
            if ($amount <= 0) {
                throw ValidationException::withMessages(['claim' => 'No live bills ride on this claim.']);
            }

            if ($claim->patientSponsor?->sponsor?->requires_preauth
                && ! $this->coveringPreauth($claim->patientSponsor, $amount, $claim->id)) {
                throw ValidationException::withMessages([
                    'preauth' => 'The covering pre-auth no longer covers this amount.',
                ]);
            }

            $old = $claim->status;
            $claim->forceFill([
                'status' => 'resubmitted',
                'amount' => $amount,
                'attempt' => $claim->attempt + 1,
                'resubmitted_by' => $actor->id, 'resubmitted_at' => now(),
            ])->save();

            $this->postClaimEvent($claim, 'resubmitted',
                $note ?: "Back to the insurer — attempt {$claim->attempt}", $actor);
            AuditLogger::record('update', $claim, old: ['status' => $old],
                new: ['status' => 'resubmitted', 'attempt' => $claim->attempt, 'amount' => $amount],
                module: 'billing', pageKey: 'B11.5',
                reason: "Claim {$claim->claim_number} resubmitted (attempt {$claim->attempt})",
                user: $actor);

            return $claim;
        });
    }

    /** The best covering pre-auth for a coverage link at a cost —
     *  approved, in-window, headroom ≥ the amount (usableFor scope +
     *  remainingApproved, all derived). $excludeClaimId keeps a claim
     *  from counting against its own reservation when the gate checks
     *  it (prepareClaim stamps preauth_id before submit). */
    public function coveringPreauth(PatientSponsor $coverage, float $amount,
        ?int $excludeClaimId = null): ?InsurancePreauth
    {
        return InsurancePreauth::usableFor($coverage->id)->get()
            ->first(fn (InsurancePreauth $p) =>
                $p->remainingApproved($excludeClaimId) >= $amount - 0.004);
    }

    /** B11.1 gate — called by ChargeService BEFORE its submit tx so the
     *  denied audit survives the rollback. Returns the covering
     *  pre-auth to stamp on the claim, or throws (armed sponsor +
     *  nothing covers). Unarmed sponsors pass through with null. */
    public function assertPreauthFor(InsuranceClaim $claim, float $amount, User $actor): ?InsurancePreauth
    {
        $coverage = $claim->patientSponsor;
        $sponsor = $claim->sponsor ?? $coverage?->sponsor;
        if (! $sponsor?->requires_preauth) {
            return null;
        }

        $preauth = $coverage ? $this->coveringPreauth($coverage, $amount, $claim->id) : null;
        if (! $preauth) {
            AuditLogger::record('denied', $claim, new: [
                'claim' => $claim->claim_number,
                'sponsor' => $sponsor->name,
                'amount' => $amount,
            ], module: 'billing', pageKey: 'B11.1',
                reason: 'Claim submission refused — sponsor requires pre-authorization and nothing covers it',
                user: $actor);
            throw ValidationException::withMessages([
                'preauth' => "{$sponsor->name} requires pre-authorization — no approved pre-auth covers "
                    .number_format($amount, 2).'. Record one under Billing → Pre-authorizations.',
            ]);
        }

        return $preauth;
    }
}
