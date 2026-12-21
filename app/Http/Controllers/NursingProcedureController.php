<?php

namespace App\Http\Controllers;

use App\Models\NursingProcedure;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\NursingProcedureService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.4 — treatment-room register: injections, dressings and small
 *  procedures on an open visit. Third page of the nurse's visit
 *  workspace (alongside B4.1 vitals, B4.3 notes). */
class NursingProcedureController extends Controller
{
    public function show(Visit $visit): Response
    {
        AuditLogger::record('view', $visit, module: 'visits', pageKey: 'B4.4',
            reason: "Procedure register viewed for {$visit->visit_number}");

        $visit->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'patient.gender:id,name',
        ]);

        $entries = NursingProcedure::query()
            ->where('visit_id', $visit->id)
            ->with('doneBy:id,name')
            ->latest('id')
            ->get()
            ->map(fn (NursingProcedure $p) => [
                'id' => $p->id,
                'kind' => $p->kind,
                'summary' => $p->summary(),
                'description' => $p->description,
                'outcome' => $p->outcome,
                'done_by' => $p->doneBy?->name,
                'done_at' => $p->done_at?->toIso8601String(),
            ])->all();

        return Inertia::render('Visits/Procedures', [
            'visit' => [
                'id' => $visit->id,
                'visit_number' => $visit->visit_number,
                'status' => $visit->status,
                'priority' => $visit->priority,
                'is_open' => $visit->isOpen(),
            ],
            'patient' => $visit->patient ? [
                'id' => $visit->patient->id,
                'name' => $visit->patient->fullName(),
                'mrn' => $visit->patient->mrn,
                'age' => $visit->patient->ageLabel(),
                'sex' => $visit->patient->gender?->name,
            ] : null,
            'kinds' => NursingProcedure::KINDS,
            'routes' => NursingProcedure::ROUTES,
            'entries' => $entries,
        ]);
    }

    public function store(Visit $visit, Request $request, NursingProcedureService $service): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(NursingProcedure::KINDS)],
            'drug' => ['nullable', 'string', 'max:150'],
            'dose' => ['nullable', 'string', 'max:100'],
            'route' => ['nullable', Rule::in(NursingProcedure::ROUTES)],
            'site' => ['nullable', 'string', 'max:100'],
            'procedure_name' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'outcome' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $entry = $service->record($visit, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "{$entry->summary()} recorded on {$visit->visit_number}.");
    }
}
