<?php

namespace App\Http\Controllers;

use App\Models\NursingNote;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\NursingNoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.3 — nursing notes: the timestamped, append-only narrative on
 *  a visit. Part of the nurse's visit workspace alongside B4.1
 *  vitals — reached from the triage lane and cross-linked. */
class NursingNoteController extends Controller
{
    public function show(Visit $visit): Response
    {
        AuditLogger::record('view', $visit, module: 'visits', pageKey: 'B4.3',
            reason: "Nursing notes viewed for {$visit->visit_number}");

        $visit->loadMissing([
            'patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'patient.gender:id,name',
        ]);

        $notes = NursingNote::query()
            ->where('visit_id', $visit->id)
            ->with('author:id,name')
            ->latest('id')
            ->get()
            ->map(fn (NursingNote $n) => [
                'id' => $n->id,
                'category' => $n->category,
                'note' => $n->note,
                'author' => $n->author?->name,
                'created_at' => $n->created_at?->toIso8601String(),
            ])->all();

        return Inertia::render('Visits/NursingNotes', [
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
            'categories' => NursingNote::CATEGORIES,
            'notes' => $notes,
        ]);
    }

    public function store(Visit $visit, Request $request, NursingNoteService $service): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(NursingNote::CATEGORIES)],
            'note' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $service->add($visit, $request->user(), $data['category'], $data['note']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Note added to '.$visit->visit_number.'.');
    }
}
