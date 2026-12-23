<?php

namespace App\Http\Controllers;

use App\Models\InsurancePreauth;
use App\Models\PatientSponsor;
use App\Services\AuditLogger;
use App\Services\ClaimService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B11.1 — pre-authorization register. Requests ride coverage links
 *  (patient_sponsors); the insurer's verdict is recorded by an
 *  approve-cap holder — it unlocks claim money, so it's a senior act.
 *  Armed sponsors (sponsors.requires_preauth) gate claim submission
 *  on a covering approved pre-auth — see ClaimService::assertPreauthFor. */
class InsurancePreauthController extends Controller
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

        $rows = InsurancePreauth::with([
            'patient:id,mrn,first_name,middle_name,last_name',
            'sponsor:id,name', 'requestedBy:id,name', 'decidedBy:id,name',
        ])
            ->when(in_array($status, InsurancePreauth::STATUSES, true),
                fn ($s) => $s->where('status', $status))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('preauth_number', 'like', "%{$q}%")
                ->orWhere('insurer_ref', 'like', "%{$q}%")
                ->orWhereHas('sponsor', fn ($x) => $x->where('name', 'like', "%{$q}%"))
                ->orWhereHas('patient', fn ($p) => $p
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(300)->get()
            ->map(fn (InsurancePreauth $p) => $this->row($p));

        AuditLogger::record('read', null, module: 'billing', pageKey: 'B11.1',
            user: $request->user(), reason: "Pre-auth register viewed ({$rows->count()} rows)");

        return Inertia::render('Billing/PreAuths', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q, 'from' => $from, 'to' => $to],
            // Coverage picker — in-force links only (S-2: the service
            // re-verifies; this just narrows the select).
            'coverages' => PatientSponsor::with([
                'patient:id,mrn,first_name,middle_name,last_name',
                'sponsor:id,name,requires_preauth',
            ])->current()->orderByDesc('id')->limit(400)->get()
                ->map(fn (PatientSponsor $l) => [
                    'id' => $l->id,
                    'patient' => $l->patient?->fullName(),
                    'mrn' => $l->patient?->mrn,
                    'sponsor' => $l->sponsor?->name,
                    'membership' => $l->member_no ?? $l->policy_no,
                    'armed' => (bool) $l->sponsor?->requires_preauth,
                ])->all(),
            'stats' => [
                'open' => InsurancePreauth::whereIn('status', ['draft', 'submitted'])->count(),
                'approved' => InsurancePreauth::where('status', 'approved')->count(),
                'approved_value' => round((float) InsurancePreauth::where('status', 'approved')
                    ->sum('amount_approved'), 2),
                'rejected' => InsurancePreauth::where('status', 'rejected')->count(),
            ],
        ]);
    }

    /** Row detail — the claims this pre-auth covers (feeds the
     *  register's detail dialog; JSON, not a page). */
    public function show(InsurancePreauth $preauth)
    {
        $preauth->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name',
            'sponsor:id,name', 'patientSponsor:id,member_no,policy_no,coverage_limit',
            'requestedBy:id,name', 'submittedBy:id,name', 'decidedBy:id,name',
            'claims:id,claim_number,status,amount,preauth_id',
        ]);

        return response()->json([
            'preauth' => $this->row($preauth),
            'coverage' => [
                'membership' => $preauth->patientSponsor?->member_no ?? $preauth->patientSponsor?->policy_no,
                'limit' => $preauth->patientSponsor?->coverage_limit !== null
                    ? (float) $preauth->patientSponsor->coverage_limit : null,
            ],
            'claims' => $preauth->claims->map(fn ($c) => [
                'id' => $c->id, 'number' => $c->claim_number,
                'status' => $c->status, 'amount' => (float) $c->amount,
            ])->all(),
        ]);
    }

    public function store(Request $request, ClaimService $svc): RedirectResponse
    {
        $data = $request->validate([
            'patient_sponsor_id' => ['required', 'integer',
                Rule::exists('patient_sponsors', 'id')
                    ->where('company_id', $request->user()->company_id)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $coverage = PatientSponsor::findOrFail($data['patient_sponsor_id']);

        try {
            $preauth = $svc->requestPreauth($coverage, (float) $data['amount'], [
                'from' => $data['valid_from'] ?? null,
                'to' => $data['valid_to'] ?? null,
            ], $data['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Pre-auth {$preauth->preauth_number} drafted — submit it to the insurer.");
    }

    public function submit(InsurancePreauth $preauth, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsurancePreauth::whereKey($preauth->id)->exists(), 404);

        try {
            $svc->submitPreauth($preauth, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Pre-auth {$preauth->preauth_number} submitted to the insurer.");
    }

    public function verdict(InsurancePreauth $preauth, Request $request, ClaimService $svc): RedirectResponse
    {
        abort_unless(InsurancePreauth::whereKey($preauth->id)->exists(), 404);
        $data = $request->validate([
            'verdict' => ['required', Rule::in(['approved', 'rejected'])],
            'amount_approved' => ['nullable', 'numeric', 'gt:0'],
            'insurer_ref' => ['nullable', 'string', 'max:60'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $svc->recordVerdict($preauth, $data['verdict'],
                isset($data['amount_approved']) ? (float) $data['amount_approved'] : null,
                $data['insurer_ref'] ?? null,
                ['from' => $data['valid_from'] ?? null, 'to' => $data['valid_to'] ?? null],
                $data['reason'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Verdict recorded — {$preauth->preauth_number} {$data['verdict']}.");
    }

    private function row(InsurancePreauth $p): array
    {
        return [
            'id' => $p->id,
            'number' => $p->preauth_number,
            'patient' => $p->patient?->fullName(),
            'mrn' => $p->patient?->mrn,
            'sponsor' => $p->sponsor?->name,
            'requested' => (float) $p->amount_requested,
            'approved' => $p->amount_approved !== null ? (float) $p->amount_approved : null,
            'remaining' => $p->status === 'approved' ? $p->remainingApproved() : null,
            'valid_from' => $p->valid_from?->toDateString(),
            'valid_to' => $p->valid_to?->toDateString(),
            'status' => $p->status,
            'insurer_ref' => $p->insurer_ref,
            'note' => $p->note,
            'rejection_reason' => $p->rejection_reason,
            'requested_by' => $p->requestedBy?->name,
            'submitted_by' => $p->submittedBy?->name,
            'decided_by' => $p->decidedBy?->name,
            'decided_at' => $p->decided_at?->toDateTimeString(),
            'created_at' => $p->created_at?->toDateTimeString(),
        ];
    }
}
