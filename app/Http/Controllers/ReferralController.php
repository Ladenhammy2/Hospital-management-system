<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\Referral;
use App\Models\Referrer;
use App\Models\Specialty;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B3.6 — the referral registry: direction-discriminated tracking of
 *  patients sent elsewhere or received from elsewhere. Every read is
 *  facility-scoped; every state move goes through ReferralService's
 *  D-9 map so no endpoint can strand a record. */
class ReferralController extends Controller
{
    public function index(Request $request): Response
    {
        $direction = in_array($request->query('direction'), ['in', 'out'], true)
            ? $request->query('direction') : null;

        // Optional range bounds the register by referral date; no
        // dates = the latest 200, unchanged.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $base = Referral::query()
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to));

        $rows = (clone $base)
            ->with([
                'patient:id,mrn,first_name,middle_name,last_name,gender_id,dob',
                'patient.gender:id,name',
                'visit:id,visit_number',
                'referrer:id,name',
                'specialty:id,name',
            ])
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn (Referral $r) => [
                'id' => $r->id,
                'referral_number' => $r->referral_number,
                'direction' => $r->direction,
                'status' => $r->status,
                'urgency' => $r->urgency,
                'patient' => $r->patient?->fullName(),
                'mrn' => $r->patient?->mrn,
                'facility' => $r->facilityLabel(),
                'specialty' => $r->specialty?->name,
                'reason' => $r->reason,
                'visit_number' => $r->visit?->visit_number,
                'response_note' => $r->response_note,
                'cancellation_reason' => $r->cancellation_reason,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->all();

        $today = Referral::query()->whereDate('created_at', today());
        $stats = [
            'out_today' => (clone $today)->where('direction', 'out')->count(),
            'in_today' => (clone $today)->where('direction', 'in')->count(),
            'awaiting' => Referral::query()->where('status', 'sent')->count(),
            'drafts' => Referral::query()->where('status', 'draft')->count(),
        ];

        return Inertia::render('Visits/Referrals', [
            'rows' => $rows,
            'stats' => $stats,
            'direction' => $direction,
            'filters' => ['from' => $from, 'to' => $to],
            'referrerOptions' => Referrer::query()->where('active', true)
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'type'])
                ->map(fn (Referrer $r) => [
                    'id' => $r->id, 'name' => $r->name, 'type' => $r->type,
                ])->all(),
            'specialtyOptions' => Specialty::query()
                ->orderBy('name')->get(['id', 'name']),
            'urgencies' => Referral::URGENCIES,
        ]);
    }

    public function store(Request $request, ReferralService $service): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $data = $request->validate([
            'direction' => ['required', Rule::in(Referral::DIRECTIONS)],
            'patient_id' => ['required', 'integer',
                Rule::exists('patients', 'id')->where('company_id', $companyId)],
            'visit_id' => ['nullable', 'integer',
                Rule::exists('visits', 'id')->where('company_id', $companyId)],
            'referrer_id' => ['nullable', 'integer',
                Rule::exists('referrers', 'id')->where('company_id', $companyId)],
            'facility_name' => ['nullable', 'string', 'max:150',
                'required_without:referrer_id'],
            'specialty_id' => ['nullable', 'integer',
                Rule::exists('specialties', 'id')->where('company_id', $companyId)],
            'urgency' => ['required', Rule::in(Referral::URGENCIES)],
            'reason' => ['required', 'string', 'max:500'],
            'clinical_summary' => ['nullable', 'string', 'max:2000'],
        ]);

        // A linked visit must belong to the same patient — else the
        // record would point at someone else's encounter.
        if (! empty($data['visit_id'])) {
            $visit = Visit::findOrFail($data['visit_id']);
            if ((int) $visit->patient_id !== (int) $data['patient_id']) {
                return back()->withErrors(['visit_id' => 'That visit belongs to a different patient.']);
            }
        }

        $referral = $service->create($request->user(), $data);

        return back()->with('success',
            "{$referral->referral_number} recorded — referral {$referral->direction}.");
    }

    public function send(Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $service->transition($referral, 'sent', $request->user());

        return back()->with('success', "{$referral->referral_number} sent.");
    }

    public function accept(Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $service->transition($referral, 'accepted', $request->user(),
            $request->input('note'));

        return back()->with('success', "{$referral->referral_number} accepted.");
    }

    public function reject(Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $service->transition($referral, 'rejected', $request->user(),
            $request->input('note'));

        return back()->with('success', "{$referral->referral_number} rejected.");
    }

    public function complete(Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $service->transition($referral, 'completed', $request->user(),
            $request->input('note'));

        return back()->with('success', "{$referral->referral_number} completed.");
    }

    public function cancel(Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $service->transition($referral, 'cancelled', $request->user(), $data['reason']);

        return back()->with('success', "{$referral->referral_number} cancelled.");
    }

    /** Patient picker feed — facility-scoped, B3.6-gated. */
    public function patientSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = strlen($q) >= 2
            ? Patient::query()->whereNull('merged_into_id')
                ->where(fn ($w) => $w
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%"))
                ->orderByDesc('registered_at')
                ->limit(10)
                ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone'])
                ->map(fn (Patient $p) => [
                    'id' => $p->id,
                    'mrn' => $p->mrn,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.6',
            reason: 'Referral patient search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows]);
    }

    /** A patient's open visits — the linkable encounters for a new
     *  referral (out = decision made here; in = the visit it produced). */
    public function openVisits(Request $request): JsonResponse
    {
        $patient = Patient::findOrFail((int) $request->query('patient'));

        AuditLogger::record('view', $patient, module: 'visits', pageKey: 'B3.6',
            reason: "Referral open-visits feed read for {$patient->mrn}");

        $rows = Visit::query()
            ->where('patient_id', $patient->id)
            ->whereIn('status', ['waiting_triage', 'in_triage', 'waiting_doctor', 'in_consultation'])
            ->orderByDesc('arrived_at')
            ->get(['id', 'visit_number', 'status', 'arrived_at'])
            ->map(fn (Visit $v) => [
                'id' => $v->id,
                'visit_number' => $v->visit_number,
                'status' => $v->status,
            ]);

        return response()->json(['rows' => $rows]);
    }
}
