<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\Vaccination;
use App\Models\Vaccine;
use App\Services\AuditLogger;
use App\Services\VaccinationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B5.15 — the vaccination card: catalogue × dose cells per patient.
 *  Records append; corrections are void + re-record (D-7). Visit
 *  linkage is optional — external doses are recorded unlinked with
 *  the vaccinator named. */
class VaccinationController extends Controller
{
    public function index(Patient $patient, VaccinationService $svc): Response
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);

        AuditLogger::record('view', $patient, module: 'visits', pageKey: 'B5.15',
            reason: "Vaccination card viewed for {$patient->mrn}");

        ['card' => $card, 'due' => $due] = $svc->cardFor($patient);

        return Inertia::render('Patients/Vaccinations', [
            'patient' => [
                'id' => $patient->id,
                'name' => $patient->fullName(),
                'mrn' => $patient->mrn,
                'age' => $patient->ageLabel(),
                'sex' => $patient->gender?->name,
            ],
            'card' => $card,
            'due' => $due,
        ]);
    }

    public function store(Patient $patient, Request $request, VaccinationService $svc): RedirectResponse
    {
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);

        $data = $request->validate([
            'vaccine_id' => ['required', 'integer',
                Rule::exists('vaccines', 'id')->where('company_id', $request->user()->company_id)],
            'dose_no' => ['nullable', 'integer', 'min:1', 'max:10'],
            'administered_at' => ['required', 'date', 'before_or_equal:today'],
            'visit_id' => ['nullable', 'integer',
                Rule::exists('visits', 'id')->where('company_id', $request->user()->company_id)],
            'vaccinator' => ['nullable', 'string', 'max:100'],
            'lot' => ['nullable', 'string', 'max:60'],
            'site' => ['nullable', 'string', 'max:60'],
            'adverse_note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $row = $svc->record($patient, $data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            "Dose {$row->dose_no} of {$row->vaccine->name} recorded on {$patient->mrn}.");
    }

    public function void(Patient $patient, Vaccination $vaccination, Request $request, VaccinationService $svc): RedirectResponse
    {
        abort_unless(Patient::whereKey($patient->id)->exists(), 404);
        abort_unless($vaccination->patient_id === $patient->id, 404); // S-7

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $svc->void($vaccination, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Dose {$vaccination->dose_no} voided — re-record to correct.");
    }
}
