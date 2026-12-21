<?php

namespace App\Http\Controllers;

use App\Models\ConsultationNote;
use App\Models\Visit;
use App\Services\ConsultationNoteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** B5.3 — SOAP note writes from the consultation chart. Read happens
 *  inside the B5.2 chart payload; these are the four mutations:
 *  draft / edit-draft / sign / addendum. */
class ConsultationNoteController extends Controller
{
    public function store(Visit $visit, Request $request, ConsultationNoteService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $data = $request->validate($this->rules());

        $encounter = $visit->currentEncounter();
        if (! $encounter?->isOpen()) {
            return back()->withErrors([
                'chief_complaint' => 'No open encounter — start the consultation from the worklist first.',
            ]);
        }

        $service->draft($encounter, $request->user(), $data);

        return back()->with('success', 'Note saved as draft.');
    }

    public function update(Visit $visit, ConsultationNote $note, Request $request, ConsultationNoteService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $note);
        $data = $request->validate($this->rules());

        try {
            $service->update($note, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Draft updated.');
    }

    public function sign(Visit $visit, ConsultationNote $note, Request $request, ConsultationNoteService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $note);

        try {
            $service->sign($note, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Note signed — it is now part of the final record.');
    }

    public function addendum(Visit $visit, ConsultationNote $note, Request $request, ConsultationNoteService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $note);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);

        try {
            $service->addAddendum($note, $request->user(), $data['note']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Addendum recorded.');
    }

    /** The note must sit on this visit's encounter — an id from a
     *  different visit (same branch) 404s, not cross-writes. Both
     *  rows are re-verified under the resolved scope — bindings
     *  resolve pre-tenant-context (S-7/Z-1). */
    protected function abortIfOffVisit(Visit $visit, ConsultationNote $note): void
    {
        abort_unless(
            $note->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && ConsultationNote::whereKey($note->id)->exists(),
            404
        );
    }

    protected function rules(): array
    {
        return [
            'chief_complaint' => ['required', 'string', 'max:5000'],
            'examination' => ['nullable', 'string', 'max:5000'],
            'assessment' => ['nullable', 'string', 'max:5000'],
            'plan' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
