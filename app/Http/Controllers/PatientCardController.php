<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Services\AuditLogger;
use Inertia\Inertia;
use Inertia\Response;

/** B1.6 — patient ID card / barcode print. Rendering the card is a
 *  patient-record read, so the view is audited (U-2); no data changes
 *  happen here. Records resolve through the tenant scopes (S-5). */
class PatientCardController extends Controller
{
    public function show($id): Response
    {
        $patient = Patient::query()->findOrFail($id);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.6',
            reason: 'ID card printed');

        return Inertia::render('Patients/Card', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'full_name' => $patient->fullName(),
                'dob' => $patient->dob?->toDateString(),
                'age_label' => $patient->ageLabel(),
                'gender' => $patient->gender?->name,
                'phone' => $patient->phone,
                'blood_group' => $patient->bloodGroup?->name,
                'category' => $patient->category?->name,
                'category_colour' => $patient->category?->colour_tag,
                'has_photo' => $patient->photo_path !== null,
                'registered_at' => $patient->registered_at?->toIso8601String(),
                'is_unidentified' => $patient->is_unidentified,
            ],
        ]);
    }
}
