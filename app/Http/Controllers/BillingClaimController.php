<?php

namespace App\Http\Controllers;

use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Models\PrintTemplate;
use App\Services\AuditLogger;
use App\Services\ChargeService;
use App\Services\ClaimService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B9.4 — insurance claim preparation. A claim is the paper an
 *  insurer settles: prepared from a sponsor-billed invoice (B9.5),
 *  `CLM-` numbered (F-9), draft → submitted. B11 builds tracking,
 *  remittance and resubmission on top. */
class BillingClaimController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString() ?: 'all';
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = InsuranceClaim::with([
            'invoices:id,invoice_number,patient_id,total,status,insurance_claim_id',
            'invoices.patient:id,mrn,first_name,middle_name,last_name',
            'patient:id,mrn,first_name,middle_name,last_name',
            'sponsor:id,name', 'preparedBy:id,name', 'submittedBy:id,name',
        ])
            ->when($status !== 'all', fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('claim_number', 'like', "%{$q}%")
                ->orWhereHas('sponsor', fn ($x) => $x->where('name', 'like', "%{$q}%"))
                ->orWhereHas('invoices', fn ($x) => $x->where('invoice_number', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (InsuranceClaim $c) => [
                'id' => $c->id,
                'number' => $c->claim_number,
                'invoices' => $c->invoices->map(fn ($i) => [
                    'id' => $i->id, 'number' => $i->invoice_number,
                ])->all(),
                'patient' => $c->patient?->fullName() ?? $c->invoices->first()?->patient?->fullName(),
                'mrn' => $c->patient?->mrn ?? $c->invoices->first()?->patient?->mrn,
                'sponsor' => $c->sponsor?->name,
                'amount' => (float) $c->amount,
                'invoice_total' => (float) $c->invoices->sum('total'),
                'status' => $c->status,
                'prepared_by' => $c->preparedBy?->name,
                'submitted_by' => $c->submittedBy?->name,
                'submitted_at' => $c->submitted_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Billing/Claims', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            'stats' => [
                'drafts' => InsuranceClaim::where('status', 'draft')->count(),
                'submitted' => InsuranceClaim::where('status', 'submitted')->count(),
                'submitted_value' => (float) InsuranceClaim::where('status', 'submitted')->sum('amount'),
            ],
        ]);
    }

    /** Prepare the claim shell on a sponsor-billed invoice. */
    public function store(Request $request, Invoice $invoice, ChargeService $charges): RedirectResponse
    {
        abort_unless(Invoice::whereKey($invoice->id)->exists(), 404);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:500']]);

        try {
            $charges->prepareClaim($invoice, $data['notes'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Claim prepared — review and submit it.');
    }

    public function submit(Request $request, InsuranceClaim $claim, ChargeService $charges): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);

        try {
            $charges->submitClaim($claim, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->fresh()->claim_number} submitted.");
    }

    // ---------- B11.3 — tracking page ----------

    /** The claim document + tracking feed: paper header, the bill set
     *  riding it, remittance legs, the covering pre-auth, and the
     *  append-only event timeline. */
    public function show(InsuranceClaim $claim): Response
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        AuditLogger::record('read', $claim, new: ['claim' => $claim->claim_number],
            module: 'billing', pageKey: 'B11.3', reason: 'Claim tracking viewed');

        return Inertia::render('Billing/ClaimShow', $this->claimProps($claim));
    }

    /** The printable claim paper — same props, print surface. */
    public function print(InsuranceClaim $claim): Response
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        AuditLogger::record('read', $claim, new: ['claim' => $claim->claim_number],
            module: 'billing', pageKey: 'B11.3', reason: 'Claim paper printed');

        return Inertia::render('Billing/ClaimPrint', [
            ...$this->claimProps($claim),
            'template' => PrintTemplate::forDoc('claim')?->toDoc(),
        ]);
    }

    // ---------- B11.2 — lifecycle verbs ----------

    /** Insurer queried the paper (F-4 note = the question itself). */
    public function query(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);

        try {
            $svc->queryClaim($claim, $data['note'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->claim_number} marked queried.");
    }

    /** Answer the insurer's query — the paper goes back out. */
    public function answer(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);

        try {
            $svc->answerQuery($claim, $data['note'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->fresh()->claim_number} resubmitted (attempt {$claim->fresh()->attempt}).");
    }

    /** Withdraw the paper — second user once it's been sent (Z-4). */
    public function cancel(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        try {
            $svc->cancelClaim($claim, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return to_route('billing.claims.index')
            ->with('success', "Claim {$claim->claim_number} cancelled — bills return to the unclaimed pool.");
    }

    // ---------- B11.4 — remittance posting ----------

    /** Post sponsor settlement — legs stamp paid_total and the claim
     *  rolls part_paid/paid from them (F-10). */
    public function remit(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'in:'.implode(',', \App\Models\InsuranceRemittance::METHODS)],
            'reference' => ['nullable', 'string', 'max:80'],
            'allocations' => ['nullable', 'array'],
            'allocations.*' => ['numeric', 'gt:0'],
            'client_ref' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $r = $svc->postRemittance($claim, (float) $data['amount'], $data['method'],
                $data['reference'] ?? null, $data['allocations'] ?? null,
                $data['client_ref'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Remittance {$r->remittance_number} posted.");
    }

    /** Unwind settlement legs — Z-4 second user, no override. */
    public function reverseRemittance(\App\Models\InsuranceRemittance $remittance,
        Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(\App\Models\InsuranceRemittance::whereKey($remittance->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        try {
            $svc->reverseRemittance($remittance, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Remittance {$remittance->remittance_number} reversed — the claim re-opened.");
    }

    // ---------- B11.5 — rejection & resubmission ----------

    /** Record the insurer's rejection — a fact, not a decision (no
     *  Z-4); reason + their ref captured (F-4). */
    public function reject(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'insurer_ref' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $svc->rejectClaim($claim, $data['reason'], $data['insurer_ref'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->fresh()->claim_number} recorded as rejected.");
    }

    /** Send dead paper back out — same claim number, attempt++ (V-8). */
    public function resubmit(InsuranceClaim $claim, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsuranceClaim::whereKey($claim->id)->exists(), 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $svc->resubmitClaim($claim, $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->fresh()->claim_number} resubmitted (attempt {$claim->fresh()->attempt}).");
    }

    private function claimProps(InsuranceClaim $claim): array
    {
        $claim->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,phone',
            'sponsor:id,name', 'patientSponsor:id,member_no,policy_no,coverage_limit',
            'preauth:id,preauth_number,status,amount_approved,valid_to',
            'preparedBy:id,name', 'submittedBy:id,name',
            'invoices' => fn ($q) => $q->orderBy('id'),
            'events.createdBy:id,name',
            'remittances' => fn ($q) => $q->orderByDesc('id'),
            'remittances.allocations.invoice:id,invoice_number',
            'remittances.receivedBy:id,name', 'remittances.reversedBy:id,name',
        ]);

        return [
            'claim' => [
                'id' => $claim->id,
                'number' => $claim->claim_number,
                'status' => $claim->status,
                'attempt' => $claim->attempt,
                'amount' => (float) $claim->amount,
                'live_total' => $claim->liveTotal(),
                'paid' => $claim->amountPaid(),
                'exceeds_limit' => (bool) $claim->exceeds_limit,
                'sponsor' => $claim->sponsor?->name,
                'sponsor_requires_preauth' => (bool) $claim->sponsor?->requires_preauth,
                'coverage' => $claim->patientSponsor ? [
                    'id' => $claim->patientSponsor->id,
                    'member_no' => $claim->patientSponsor->member_no,
                    'policy_no' => $claim->patientSponsor->policy_no,
                    'limit' => $claim->patientSponsor->coverage_limit !== null
                        ? (float) $claim->patientSponsor->coverage_limit : null,
                    // A9.20 — member override over the plan default.
                    'copay_pct' => $claim->patientSponsor->copayPct(),
                ] : null,
                'patient' => $claim->patient ? [
                    'name' => $claim->patient->fullName(),
                    'mrn' => $claim->patient->mrn,
                    'phone' => $claim->patient->phone,
                ] : null,
                'preauth' => $claim->preauth ? [
                    'id' => $claim->preauth->id,
                    'number' => $claim->preauth->preauth_number,
                    'status' => $claim->preauth->status,
                    'approved' => $claim->preauth->amount_approved !== null
                        ? (float) $claim->preauth->amount_approved : null,
                    'valid_to' => $claim->preauth->valid_to?->toDateString(),
                ] : null,
                'prepared_by' => $claim->preparedBy?->name,
                'submitted_by' => $claim->submittedBy?->name,
                'submitted_by_id' => $claim->submitted_by,
                'resubmitted_by_id' => $claim->resubmitted_by,
                'submitted_at' => $claim->submitted_at?->toDateTimeString(),
                'query_note' => $claim->query_note,
                'queried_at' => $claim->queried_at?->toDateTimeString(),
                'rejection_reason' => $claim->rejection_reason,
                'rejection_ref' => $claim->rejection_ref,
                'rejected_at' => $claim->rejected_at?->toDateTimeString(),
                'cancel_reason' => $claim->cancel_reason,
                'cancelled_at' => $claim->cancelled_at?->toDateTimeString(),
                'notes' => $claim->notes,
                'created_at' => $claim->created_at?->toDateTimeString(),
            ],
            'invoices' => $claim->invoices->map(fn (Invoice $i) => [
                'id' => $i->id, 'number' => $i->invoice_number,
                'status' => $i->status,
                'total' => (float) $i->total,
                'paid' => (float) $i->paid_total,
                'due' => $i->balanceDue(),
                'raised_at' => $i->created_at?->toDateTimeString(),
                'source' => $i->source_type ?? 'manual',
            ])->all(),
            'remittances' => $claim->remittances->map(fn ($r) => [
                'id' => $r->id, 'number' => $r->remittance_number,
                'amount' => (float) $r->amount, 'method' => $r->method,
                'reference' => $r->reference, 'status' => $r->status,
                'received_by' => $r->receivedBy?->name,
                'received_by_id' => $r->received_by,
                'received_at' => $r->received_at?->toDateTimeString(),
                'reversed_by' => $r->reversedBy?->name,
                'reversed_reason' => $r->reversed_reason,
                'legs' => $r->allocations->map(fn ($a) => [
                    'invoice' => $a->invoice?->invoice_number,
                    'amount' => (float) $a->amount,
                ])->all(),
            ])->all(),
            'events' => $claim->events->map(fn ($e) => [
                'event' => $e->event, 'note' => $e->note,
                'by' => $e->createdBy?->name,
                'at' => $e->created_at?->toDateTimeString(),
            ])->all(),
        ];
    }
}
