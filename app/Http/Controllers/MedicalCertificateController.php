<?php

namespace App\Http\Controllers;

use App\Models\MedicalCertificate;
use App\Models\Staff;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\MedicalCertificateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.11 — medical certificates / sick notes issued from the
 *  consultation. The document anchors on the encounter (D-2):
 *  issue copies template + dx into its own row, print reprints
 *  that frozen copy, cancel stamps the D-9 reversal. */
class MedicalCertificateController extends Controller
{
    /** Compose + issue — paperwork is issued on write; "editing"
     *  means cancelling and issuing a corrected certificate. */
    public function store(Visit $visit, Request $request, MedicalCertificateService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $data = $request->validate([
            'certificate_template_id' => ['nullable', 'integer',
                Rule::exists('certificate_templates', 'id')->where('company_id', $company)->where('active', true)],
            'cert_type' => ['required', Rule::in(MedicalCertificate::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:4000'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'attach_diagnoses' => ['boolean'],
        ]);

        $encounter = $visit->currentEncounter();
        if (! $encounter) {
            return back()->withErrors(['certificate' => 'No open encounter — start the consultation first.']);
        }

        // What the certificate discloses is frozen at issue — a dx
        // edited later must never rewrite issued paperwork.
        $snapshot = ($data['attach_diagnoses'] ?? false)
            ? $encounter->diagnoses()
                ->where('status', 'active')
                ->with('code:id,code,name')
                ->get()
                ->map(fn ($d) => $d->label())
                ->values()
                ->all()
            : null;

        try {
            $cert = $service->issue($encounter, $request->user(), [
                'diagnosis_snapshot' => $snapshot,
            ] + $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Certificate {$cert->cert_number} issued — print it for the patient.");
    }

    public function cancel(Visit $visit, MedicalCertificate $certificate, Request $request,
        MedicalCertificateService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $certificate);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $service->cancel($certificate, $request->user(), $data['reason']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Certificate {$certificate->cert_number} cancelled.");
    }

    /** The document — a cancelled one prints behind its watermark. */
    public function print(MedicalCertificate $certificate): Response
    {
        // Route binding resolves before ResolveTenantContext — re-verify
        // the certificate under the resolved tenant scope (S-7).
        abort_unless(MedicalCertificate::whereKey($certificate->id)->exists(), 404);

        $certificate->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'patient.gender:id,name',
            'visit:id,visit_number',
            'issuedBy:id,name',
        ]);

        $patient = $certificate->patient;
        // C-9 — the issuing clinician's council registration number.
        $regNo = $certificate->issuedBy
            ? Staff::where('user_id', $certificate->issuedBy->id)->first()?->doctorProfile?->registration_number
            : null;

        AuditLogger::record('view', $certificate, module: 'consultations', pageKey: 'B5.11',
            reason: "Certificate {$certificate->cert_number} printed");

        return Inertia::render('Certificates/Print', [
            'certificate' => [
                'number' => $certificate->cert_number,
                'status' => $certificate->status,
                'type' => $certificate->typeLabel(),
                'title' => $certificate->title,
                'body' => $certificate->body,
                'validity' => $certificate->validityLabel(),
                'valid_from' => $certificate->valid_from?->toDateString(),
                'valid_to' => $certificate->valid_to?->toDateString(),
                'issued_at' => $certificate->created_at?->toIso8601String(),
                'diagnoses' => $certificate->diagnosis_snapshot ?? [],
                'issued_by' => $certificate->issuedBy?->name,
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

    protected function abortIfOffVisit(Visit $visit, MedicalCertificate $certificate): void
    {
        // Bindings resolve pre-tenant-context — confirm both rows under
        // the resolved scope before trusting the URL pair (S-7/Z-1).
        abort_unless(
            $certificate->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && MedicalCertificate::whereKey($certificate->id)->exists(),
            404
        );
    }
}
