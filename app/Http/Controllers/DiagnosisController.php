<?php

namespace App\Http\Controllers;

use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\DiagnosisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B5.4 — diagnosis entry on the encounter: catalogue search feed +
 *  the three writes (add / retype / withdraw). The diagnosis list
 *  itself rides inside the B5.2 chart payload. */
class DiagnosisController extends Controller
{
    /** ICD picker feed — active codes this facility may use (S-7). */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.4',
            reason: 'Diagnosis catalogue search: '.mb_substr($q, 0, 60));

        $rows = DiagnosisCode::query()
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('code', 'like', "%{$q}%")
                ->orWhere('name', 'like', "%{$q}%"))
            ->orderBy('display_order')->orderBy('code')
            ->limit(15)
            ->get(['id', 'code', 'name', 'notifiable']);

        return response()->json($rows->map(fn ($c) => [
            'id' => $c->id,
            'code' => $c->code,
            'description' => $c->name,
            'notifiable' => $c->notifiable,
        ])->all());
    }

    public function store(Visit $visit, Request $request, DiagnosisService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $data = $request->validate($this->rules($request));

        $encounter = $visit->currentEncounter();
        if (! $encounter?->isOpen()) {
            return back()->withErrors([
                'type' => 'No open encounter — start the consultation from the worklist first.',
            ]);
        }

        try {
            $dx = $service->add($encounter, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            'Diagnosis recorded.'
            .($dx->notifiable ? ' Flagged NOTIFIABLE — surveillance workflow picks it up.' : ''));
    }

    public function update(Visit $visit, Diagnosis $diagnosis, Request $request, DiagnosisService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $diagnosis);
        $data = $request->validate([
            'type' => ['required', Rule::in(Diagnosis::TYPES)],
            'rank' => ['nullable', 'integer', 'min:0', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $service->update($diagnosis, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Diagnosis updated.');
    }

    public function withdraw(Visit $visit, Diagnosis $diagnosis, Request $request, DiagnosisService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $diagnosis);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->withdraw($diagnosis, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Diagnosis withdrawn — kept on the record.');
    }

    /** Parentage + tenant re-verify — bindings resolve
     *  pre-tenant-context (S-7/Z-1). */
    protected function abortIfOffVisit(Visit $visit, Diagnosis $diagnosis): void
    {
        abort_unless(
            $diagnosis->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && Diagnosis::whereKey($diagnosis->id)->exists(),
            404
        );
    }

    protected function rules(Request $request): array
    {
        $codeExists = Rule::exists('diagnosis_codes', 'id')
            ->where('company_id', $request->user()->company_id)
            ->where('active', true);

        return [
            'diagnosis_code_id' => ['nullable', 'integer', 'required_without:other_diagnosis', $codeExists],
            'other_diagnosis' => ['nullable', 'string', 'max:200', 'required_without:diagnosis_code_id'],
            'type' => ['required', Rule::in(Diagnosis::TYPES)],
            'rank' => ['nullable', 'integer', 'min:0', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
