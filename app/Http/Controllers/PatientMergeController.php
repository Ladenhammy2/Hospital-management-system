<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Scopes\BranchScope;
use App\Services\AuditLogger;
use App\Services\PatientMergeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B1.4 — duplicate detection & merge. Thin shell; the pair scan and
 *  merge transaction live in PatientMergeService (K-4). Merge targets
 *  resolve company-wide: deduplication must reach records registered
 *  at other facilities of the same company. */
class PatientMergeController extends Controller
{
    /** Company-scoped (not branch) resolution for merge operations. */
    protected function findForMerge(mixed $id): Patient
    {
        return Patient::withoutGlobalScope(BranchScope::class)
            ->findOrFail($id); // company scope still applies
    }

    /** Detected duplicate candidate pairs. */
    public function index(PatientMergeService $service): Response
    {
        AuditLogger::record('view', null, module: 'patients', pageKey: 'B1.4',
            reason: 'Duplicate scan viewed');

        return Inertia::render('Patients/Duplicates', [
            'pairs' => $service->duplicatePairs(request()->user()->company_id),
        ]);
    }

    /** Merge workspace — optionally pre-filled with a pair. */
    public function create(Request $request): Response
    {
        $keep = $request->integer('keep') ? $this->findForMerge($request->integer('keep')) : null;
        $drop = $request->integer('drop') ? $this->findForMerge($request->integer('drop')) : null;

        return Inertia::render('Patients/Merge', [
            'keep' => $keep ? $this->card($keep) : null,
            'drop' => $drop ? $this->card($drop) : null,
        ]);
    }

    /** Patient picker feed for the workspace — minimal fields only (P-6). */
    public function search(Request $request, PatientMergeService $service): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = Patient::withoutGlobalScope(BranchScope::class)
            ->whereNull('merged_into_id')
            ->when(strlen($q) >= 2, fn ($s) => $s->where(function ($w) use ($q) {
                $w->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            }))
            ->orderByDesc('registered_at')
            ->limit(10)
            ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone', 'patient_category_id'])
            ->map(fn (Patient $p) => [
                'id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(),
                'dob' => $p->dob?->toDateString(), 'phone' => $p->phone,
                'category' => $p->category?->name,
            ]);

        AuditLogger::record('view', null, module: 'patients', pageKey: 'B1.4',
            reason: 'Merge search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows]);
    }

    public function merge(Request $request, PatientMergeService $service): RedirectResponse
    {
        $data = $request->validate([
            'keep_id' => ['required', 'integer'],
            'drop_id' => ['required', 'integer', 'different:keep_id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $keep = $this->findForMerge($data['keep_id']);
        $drop = $this->findForMerge($data['drop_id']);

        $service->merge($keep, $drop, $data['reason'] ?? null);

        return redirect()->route('patients.duplicates')
            ->with('success', "{$drop->mrn} merged into {$keep->mrn}.");
    }

    /** Side-by-side comparison card (minimal fields, P-6). */
    protected function card(Patient $p): array
    {
        return [
            'id' => $p->id,
            'mrn' => $p->mrn,
            'name' => $p->fullName(),
            'dob' => $p->dob?->toDateString(),
            'dob_estimated' => $p->dob_estimated,
            'age' => $p->ageLabel(),
            'gender' => $p->gender?->name,
            'phone' => $p->phone,
            'email' => $p->email,
            'identity' => $p->id_type_id && $p->id_number ? $p->idType?->name.' — '.$p->id_number : $p->id_number,
            'category' => $p->category?->name,
            'location' => $p->location?->name,
            'nok' => $p->nok_name,
            'registered_at' => $p->registered_at?->toIso8601String(),
            'branch' => $p->branch?->name,
            'status' => $p->status,
            'merged' => (bool) $p->merged_into_id,
            'unidentified' => $p->is_unidentified,
        ];
    }
}
