<?php

namespace App\Http\Controllers;

use App\Models\InsuranceClaim;
use App\Models\Invoice;
use App\Models\PatientSponsor;
use App\Models\Sponsor;
use App\Services\ChargeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B9.12 — Later Billing: the corporate / sponsor-billed AR desk. Bills
 *  pointed at in-force coverage (B9.5) never enter the till worklist
 *  (B9.3 refuses their money); they queue here — grouped per patient
 *  coverage like the OP invoice — and settle through the B9.4 claim
 *  lifecycle as ONE paper per group. */
class LaterBillingController extends Controller
{
    /** Grouped index — one row per patient coverage (patient_sponsor),
     *  the unit a claim paper actually goes out on. */
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString() ?: 'open';
        $sponsorId = $request->integer('sponsor') ?: null;
        $q = trim($request->string('q')->toString());
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $invoices = Invoice::with([
            'patient:id,mrn,first_name,middle_name,last_name',
            'patientSponsor.sponsor:id,name',
            'claim:id,claim_number,status',
        ])
            ->where('payer', 'sponsor')
            ->whereNotNull('patient_id')
            ->when($status === 'open', fn ($s) => $s->whereIn('status', ['unpaid', 'part_paid']))
            ->when(in_array($status, Invoice::STATUSES, true), fn ($s) => $s->where('status', $status))
            ->when($sponsorId, fn ($s) => $s->whereHas(
                'patientSponsor', fn ($c) => $c->where('sponsor_id', $sponsorId)))
            ->when($q !== '', fn ($s) => $s->where(fn ($w) => $w
                ->where('invoice_number', 'like', "%{$q}%")
                ->orWhereHas('patient', fn ($p) => $p
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%"))
                ->orWhereHas('patientSponsor.sponsor', fn ($x) => $x->where('name', 'like', "%{$q}%"))
            ))
            ->when($from, fn ($s) => $s->whereDate('created_at', '>=', $from))
            ->when($to, fn ($s) => $s->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')->limit(300)->get();

        $groups = $invoices->groupBy('patient_sponsor_id')
            ->map(fn ($g) => $this->groupRow($g))
            ->sortByDesc('last')->values();

        $open = Invoice::where('payer', 'sponsor')->whereIn('status', ['unpaid', 'part_paid']);

        return Inertia::render('Billing/LaterBilling', [
            'rows' => $groups,
            'filters' => [
                'status' => $status, 'q' => $q,
                'sponsor' => $sponsorId, 'from' => $from, 'to' => $to,
            ],
            'sponsors' => Sponsor::where('active', true)->orderBy('name')->get(['id', 'name']),
            'stats' => [
                'open' => (clone $open)->count(),
                'outstanding' => (float) (clone $open)
                    ->selectRaw('COALESCE(SUM(total - paid_total),0) as due')->value('due'),
                'unclaimed' => (clone $open)->whereNull('insurance_claim_id')->count(),
                'claimed' => (float) InsuranceClaim::where('status', 'submitted')->sum('amount'),
            ],
        ]);
    }

    /** The consolidated corporate statement for one coverage — every
     *  bill papered to it, plus the claims those bills ride on. */
    public function show(Request $request, PatientSponsor $patientSponsor): Response
    {
        $patientSponsor->loadMissing(['patient:id,mrn,first_name,middle_name,last_name,phone',
            'sponsor:id,name']);

        $invoices = Invoice::with(['claim:id,claim_number,status'])
            ->where('patient_sponsor_id', $patientSponsor->id)
            ->where('payer', 'sponsor')
            ->orderByDesc('id')->get();

        $claims = InsuranceClaim::with(['preparedBy:id,name', 'submittedBy:id,name'])
            ->where('patient_sponsor_id', $patientSponsor->id)
            ->orderByDesc('id')->get()
            ->map(fn (InsuranceClaim $c) => [
                'id' => $c->id,
                'number' => $c->claim_number,
                'amount' => (float) $c->amount,
                'status' => $c->status,
                'prepared_by' => $c->preparedBy?->name,
                'submitted_by' => $c->submittedBy?->name,
                'submitted_at' => $c->submitted_at?->toDateTimeString(),
                'created_at' => $c->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Billing/LaterBillingGroup', [
            'patient' => $patientSponsor->patient ? [
                'id' => $patientSponsor->patient->id,
                'name' => $patientSponsor->patient->fullName(),
                'mrn' => $patientSponsor->patient->mrn,
                'phone' => $patientSponsor->patient->phone,
            ] : null,
            'coverage' => [
                'id' => $patientSponsor->id,
                'sponsor' => $patientSponsor->sponsor?->name,
                'member_no' => $patientSponsor->member_no,
                'policy_no' => $patientSponsor->policy_no,
            ],
            // B11.1 — armed coverage: surface the covering pre-auth (or
            // its absence) before the operator submits a claim.
            'preauth' => $patientSponsor->sponsor?->requires_preauth
                ? (function () use ($patientSponsor, $invoices) {
                    $due = (float) $invoices->sum(fn ($i) => max(0, (float) $i->total - (float) $i->paid_total));
                    $p = app(\App\Services\ClaimService::class)
                        ->coveringPreauth($patientSponsor, max(0.01, $due));
                    return [
                        'required' => true,
                        'number' => $p?->preauth_number,
                        'remaining' => $p?->remainingApproved(),
                        'valid_to' => $p?->valid_to?->toDateString(),
                    ];
                })()
                : null,
            'invoices' => $invoices->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'number' => $inv->invoice_number,
                'source' => $inv->source_type ?? 'manual',
                'raised_at' => $inv->created_at?->toDateTimeString(),
                'total' => (float) $inv->total,
                'due' => $inv->balanceDue(),
                'status' => $inv->status,
                'claim' => $inv->claim ? [
                    'id' => $inv->claim->id,
                    'number' => $inv->claim->claim_number,
                    'status' => $inv->claim->status,
                ] : null,
            ]),
            'claims' => $claims,
            'unclaimed' => $invoices->whereNull('insurance_claim_id')
                ->where('status', '!=', 'cancelled')->count(),
        ]);
    }

    /** Prepare ONE draft claim covering every unclaimed bill on this
     *  coverage — the group goes to the sponsor as a single paper. */
    public function prepareClaim(Request $request, PatientSponsor $patientSponsor,
        ChargeService $charges): RedirectResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:500']]);

        $ids = Invoice::where('patient_sponsor_id', $patientSponsor->id)
            ->where('payer', 'sponsor')
            ->where('status', '!=', 'cancelled')
            ->whereNull('insurance_claim_id')
            ->pluck('id');

        try {
            $claim = $charges->prepareClaim($ids, $data['notes'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Claim {$claim->claim_number} prepared — review and submit it.");
    }

    /** One desk row per coverage: member, its bill set, the latest
     *  claim riding it, and how many bills still await paper. */
    private function groupRow(\Illuminate\Support\Collection $g): array
    {
        $first = $g->first();
        $claims = $g->pluck('claim')->filter()->sortByDesc('id');
        $claim = $claims->first();

        return [
            'key' => $first->patient_sponsor_id,
            'patient_id' => $first->patient_id,
            'patient' => $first->patient?->fullName() ?? '—',
            'mrn' => $first->patient?->mrn,
            'sponsor' => $first->patientSponsor?->sponsor?->name,
            'member_no' => $first->patientSponsor?->member_no,
            'invoices' => $g->map(fn (Invoice $i) => [
                'id' => $i->id, 'number' => $i->invoice_number,
                'status' => $i->status, 'due' => $i->balanceDue(),
            ])->values()->all(),
            'count' => $g->count(),
            'billed' => (float) $g->sum('total'),
            'due' => (float) $g->sum(fn ($i) => max(0, (float) $i->total - (float) $i->paid_total)),
            'status' => $g->every(fn ($i) => $i->status === 'paid') ? 'paid'
                : ($g->every(fn ($i) => $i->status === 'unpaid') ? 'unpaid' : 'part_paid'),
            'claim' => $claim ? [
                'id' => $claim->id, 'number' => $claim->claim_number, 'status' => $claim->status,
            ] : null,
            'unclaimed' => $g->whereNull('insurance_claim_id')
                ->where('status', '!=', 'cancelled')->count(),
            'last' => $g->max('created_at')?->toDateTimeString(),
        ];
    }
}
