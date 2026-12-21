<?php

namespace App\Http\Controllers;

use App\Models\Encounter;
use App\Models\Referral;
use App\Models\Referrer;
use App\Models\Staff;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.10 — referral letters issued from the consultation. A letter is
 *  a `direction=out` referral anchored on the encounter (D-2); B3.6
 *  owns the tracker (accept/complete), this controller owns issue →
 *  send → print → cancel. */
class ReferralLetterController extends Controller
{
    /** Destination picker feed — the A4.16 referring facilities/doctors,
     *  active, this branch's. */
    public function searchReferrers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.10',
            reason: 'Referrer search: '.mb_substr($q, 0, 60));

        $rows = Referrer::query()
            ->where('active', true)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->with('location:id,name')
            ->get(['id', 'name', 'code', 'type', 'facility_level', 'location_id']);

        return response()->json($rows->map(fn ($r) => [
            'id' => $r->id,
            'name' => $r->name,
            'code' => $r->code,
            'type' => $r->type,
            'level' => $r->facility_level,
            'location' => $r->location?->name,
        ])->all());
    }

    /** Compose → the draft letter on the encounter. */
    public function store(Visit $visit, Request $request, ReferralService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $data = $request->validate([
            'referrer_id' => ['nullable', 'integer',
                Rule::exists('referrers', 'id')->where('company_id', $company)->where('active', true)],
            'facility_name' => ['nullable', 'string', 'max:150', 'required_without:referrer_id'],
            'specialty_id' => ['nullable', 'integer',
                Rule::exists('specialties', 'id')->where('company_id', $company)],
            'urgency' => ['required', Rule::in(Referral::URGENCIES)],
            'referral_reason_id' => ['nullable', 'integer',
                Rule::exists('referral_reasons', 'id')->where('company_id', $company)],
            'reason' => ['nullable', 'string', 'max:500', 'required_without:referral_reason_id'],
            'clinical_summary' => ['nullable', 'string', 'max:2000'],
        ]);

        $encounter = $visit->currentEncounter();
        if (! $encounter) {
            return back()->withErrors(['referral' => 'No open encounter — start the consultation first.']);
        }

        try {
            $referral = $service->create($request->user(), [
                'direction' => 'out',
                'patient_id' => $visit->patient_id,
                'visit_id' => $visit->id,
                'encounter_id' => $encounter->id,
            ] + $data, 'B5.10', 'consultations');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Referral letter {$referral->referral_number} drafted — send it when ready.");
    }

    /** Draft → sent: freezes the dx snapshot so the issued document
     *  reprints identically forever. */
    public function send(Visit $visit, Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $referral);

        try {
            // transition() itself refuses when the letter's
            // encounter is closed (K-4) — the guard can't be
            // bypassed by a second caller.
            $service->transition($referral, 'sent', $request->user(), null, 'B5.10', 'consultations');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        // Freeze the dx list the letter carries — the diagnosis table
        // can change later; a sent document may not.
        $referral->forceFill([
            'diagnosis_snapshot' => $referral->encounter->diagnoses()
                ->where('status', 'active')
                ->with('code:id,code,name')
                ->get()
                ->map(fn ($d) => $d->label())
                ->values()
                ->all(),
        ])->save();

        return back()->with('success', "Referral {$referral->referral_number} sent — print the letter for the patient.");
    }

    public function cancel(Visit $visit, Referral $referral, Request $request, ReferralService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $referral);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $service->transition($referral, 'cancelled', $request->user(), $data['reason'], 'B5.10', 'consultations');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Referral {$referral->referral_number} cancelled.");
    }

    /** The letter — prints any issued out-referral; a draft shows a
     *  watermark, a cancelled one shows its stamp. */
    public function print(Referral $referral): Response
    {
        // Route binding resolves before ResolveTenantContext — re-verify
        // the letter exists under the resolved tenant scope (S-7).
        abort_unless($referral->direction === 'out'
            && Referral::whereKey($referral->id)->exists(), 404);

        $referral->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'patient.gender:id,name',
            'visit:id,visit_number',
            'referrer:id,name,facility_level', 'referrer.location:id,name',
            'specialty:id,name', 'referralReason:id,name',
            'issuedBy:id,name',
        ]);

        $patient = $referral->patient;
        // C-9 — the issuing clinician's council registration number.
        $regNo = $referral->issuedBy
            ? Staff::where('user_id', $referral->issuedBy->id)->first()?->doctorProfile?->registration_number
            : null;

        AuditLogger::record('view', $referral, module: 'consultations', pageKey: 'B5.10',
            reason: "Referral letter {$referral->referral_number} printed");

        return Inertia::render('Referrals/Print', [
            'letter' => [
                'number' => $referral->referral_number,
                'status' => $referral->status,
                'urgency' => $referral->urgency,
                'sent_at' => $referral->sent_at?->toIso8601String(),
                'to' => $referral->facilityLabel(),
                'to_location' => $referral->referrer?->location?->name,
                'specialty' => $referral->specialty?->name,
                'reason' => $referral->referralReason?->name ?? $referral->reason,
                'reason_detail' => $referral->referralReason ? $referral->reason : null,
                'clinical_summary' => $referral->clinical_summary,
                'diagnoses' => $referral->diagnosis_snapshot ?? [],
                'issued_by' => $referral->issuedBy?->name,
                'issuer_reg' => $regNo,
            ],
            'patient' => $patient ? [
                'name' => $patient->fullName(),
                'mrn' => $patient->mrn,
                'sex' => $patient->gender?->name,
                'age' => $patient->ageLabel(),
            ] : null,
        ]);
    }

    protected function abortIfOffVisit(Visit $visit, Referral $referral): void
    {
        // Bindings resolve pre-tenant-context — a foreign-branch visit or
        // letter can bind successfully; confirm both under the resolved
        // scope before trusting the URL pair (S-7/Z-1).
        abort_unless(
            $referral->direction === 'out'
            && $referral->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && Referral::whereKey($referral->id)->exists(),
            404
        );
    }
}
