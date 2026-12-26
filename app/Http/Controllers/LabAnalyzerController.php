<?php

namespace App\Http\Controllers;

use App\Models\AnalyzerTestMapping;
use App\Models\IntegrationKey;
use App\Models\LabAnalyzer;
use App\Models\LabTestParameter;
use App\Models\UnitOfMeasure;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A6.10 — the analyzer registry: branch-owned instruments a frame's
 *  credential (`integration_key_id`) or logged name resolves to. An
 *  instrument that has logged frames or QC is never deleted (D-7).
 *  A6.11 — per-analyzer test mappings ride inside each row's dialog:
 *  analyzer × parameter → the machine's analyte code, which wins the
 *  inbound resolution over the parameter's global `analyzer_code`. */
class LabAnalyzerController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'A6.10',
            reason: 'Lab analyzers viewed');

        $rows = LabAnalyzer::withTrashed()
            ->with(['branch:id,name', 'integrationKey:id,name,revoked_at'])
            ->withCount(['mappings', 'messages'])
            ->orderBy('name')
            ->get()
            ->map(fn (LabAnalyzer $a) => [
                'id' => $a->id,
                'branch' => $a->branch?->name,
                'branch_id' => $a->branch_id,
                'code' => $a->code,
                'name' => $a->name,
                'model' => $a->model,
                'integration_key_id' => $a->integration_key_id,
                'integration_key' => $a->integrationKey
                    ? $a->integrationKey->name.($a->integrationKey->revoked_at ? ' (revoked)' : '')
                    : null,
                'description' => $a->description,
                'mappings' => $a->mappings_count,
                'frames' => $a->messages_count,
                'active' => (bool) $a->active,
                'deleted' => $a->trashed(),
            ]);

        return Inertia::render('Masters/LabAnalyzers', [
            'rows' => $rows,
            'branchOptions' => $request->user()->company->branches()
                ->where('is_active', true)->orderBy('name')->get(['branches.id', 'branches.name']),
            'keyOptions' => IntegrationKey::query()
                ->where('scope', 'lab_analyzer')->whereNull('revoked_at')
                ->orderBy('name')->get(['id', 'name']),
            'parameterOptions' => LabTestParameter::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => "{$p->name} ({$p->code})"])->all(),
            'unitOptions' => UnitOfMeasure::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** A6.11 — one analyzer's mapping rows (the dialog's feed). */
    public function mappings(LabAnalyzer $labAnalyzer): \Illuminate\Http\JsonResponse
    {
        abort_unless(LabAnalyzer::whereKey($labAnalyzer->id)->exists(), 404);

        return response()->json(
            $labAnalyzer->mappings()
                ->with(['parameter:id,name,code', 'unit:id,name'])
                ->orderBy('id')->get()
                ->map(fn (AnalyzerTestMapping $m) => [
                    'id' => $m->id,
                    'lab_test_parameter_id' => $m->lab_test_parameter_id,
                    'parameter' => $m->parameter?->name,
                    'parameter_code' => $m->parameter?->code,
                    'analyte_code' => $m->analyte_code,
                    'unit' => $m->unit?->name,
                ])->all()
        );
    }

    protected function rules(Request $request, ?LabAnalyzer $analyzer = null): array
    {
        $cid = $request->user()->company_id;
        $branch = $request->input('branch_id', $analyzer?->branch_id);

        return [
            'branch_id' => ['required', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $cid)],
            'code' => ['required', 'string', 'max:30',
                Rule::unique('lab_analyzers', 'code')->where('branch_id', $branch)->ignore($analyzer?->id)],
            'name' => ['required', 'string', 'max:100',
                Rule::unique('lab_analyzers', 'name')->where('branch_id', $branch)->ignore($analyzer?->id)],
            'model' => ['nullable', 'string', 'max:100'],
            'integration_key_id' => ['nullable', 'integer',
                Rule::exists('integration_keys', 'id')
                    ->where('company_id', $cid)->where('scope', 'lab_analyzer')->whereNull('revoked_at')],
            'description' => ['nullable', 'string', 'max:300'],
        ];
    }

    protected function audited(LabAnalyzer $a): array
    {
        return [
            'branch' => $a->branch?->name, 'code' => $a->code, 'name' => $a->name,
            'model' => $a->model, 'key' => $a->integrationKey?->name,
            'active' => (bool) $a->active,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        // branch_id is guarded (the trait auto-fills the actor's own
        // branch) — forceFill honours the form's pick.
        $analyzer = new LabAnalyzer;
        $analyzer->forceFill([
            'branch_id' => $data['branch_id'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'model' => isset($data['model']) ? trim($data['model']) : null,
            'integration_key_id' => $data['integration_key_id'] ?? null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ])->save();

        AuditLogger::record('create', $analyzer, new: $this->audited($analyzer->loadMissing(['branch', 'integrationKey'])),
            module: 'laboratory', pageKey: 'A6.10');

        return back()->with('success', "Analyzer “{$analyzer->name}” registered.");
    }

    public function update(Request $request, LabAnalyzer $labAnalyzer): RedirectResponse
    {
        $data = $request->validate($this->rules($request, $labAnalyzer));

        $old = $this->audited($labAnalyzer->loadMissing(['branch', 'integrationKey']));
        $labAnalyzer->forceFill([
            'branch_id' => $data['branch_id'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'model' => isset($data['model']) ? trim($data['model']) : null,
            'integration_key_id' => $data['integration_key_id'] ?? null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ])->save();

        AuditLogger::record('update', $labAnalyzer, old: $old,
            new: $this->audited($labAnalyzer->loadMissing(['branch', 'integrationKey'])),
            module: 'laboratory', pageKey: 'A6.10');

        return back()->with('success', "Analyzer “{$labAnalyzer->name}” updated.");
    }

    public function status(LabAnalyzer $labAnalyzer): RedirectResponse
    {
        $labAnalyzer->forceFill(['active' => ! $labAnalyzer->active])->save();

        AuditLogger::record('update', $labAnalyzer,
            old: ['active' => ! $labAnalyzer->active], new: ['active' => $labAnalyzer->active],
            module: 'laboratory', pageKey: 'A6.10',
            reason: $labAnalyzer->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $labAnalyzer->active ? 'Analyzer activated.' : 'Analyzer deactivated — frames still log by name but map nowhere new.');
    }

    public function destroy(LabAnalyzer $labAnalyzer): RedirectResponse
    {
        if ($labAnalyzer->isInUse()) {
            AuditLogger::record('denied', $labAnalyzer,
                old: $this->audited($labAnalyzer->loadMissing(['branch', 'integrationKey'])),
                module: 'laboratory', pageKey: 'A6.10',
                reason: 'Delete refused — frames or QC cite this analyzer');

            return back()->withErrors(['delete' => "“{$labAnalyzer->name}” has logged frames or QC — deactivate it instead."]);
        }

        $old = $this->audited($labAnalyzer->loadMissing(['branch', 'integrationKey']));
        $labAnalyzer->mappings()->delete();
        $labAnalyzer->delete();

        AuditLogger::record('delete', $labAnalyzer, old: $old,
            module: 'laboratory', pageKey: 'A6.10');

        return back()->with('success', "Analyzer “{$labAnalyzer->name}” removed.");
    }

    /** A6.11 — add/replace one analyte-code mapping (unique pair →
     *  upsert keeps the dialog one-click). */
    public function storeMapping(Request $request, LabAnalyzer $labAnalyzer): RedirectResponse
    {
        abort_unless(LabAnalyzer::whereKey($labAnalyzer->id)->exists(), 404);
        $cid = $request->user()->company_id;
        $data = $request->validate([
            'lab_test_parameter_id' => ['required', 'integer',
                Rule::exists('lab_test_parameters', 'id')->where('company_id', $cid)],
            'analyte_code' => ['required', 'string', 'max:40'],
            'unit_of_measure_id' => ['nullable', 'integer',
                Rule::exists('units_of_measure', 'id')->where('company_id', $cid)],
        ]);

        $mapping = AnalyzerTestMapping::updateOrCreate(
            ['lab_analyzer_id' => $labAnalyzer->id, 'lab_test_parameter_id' => $data['lab_test_parameter_id']],
            [
                'analyte_code' => strtoupper(trim($data['analyte_code'])),
                'unit_of_measure_id' => $data['unit_of_measure_id'] ?? null,
            ]
        );

        AuditLogger::record($mapping->wasRecentlyCreated ? 'create' : 'update', $labAnalyzer,
            new: [
                'parameter' => $mapping->parameter?->name,
                'analyte_code' => $mapping->analyte_code,
                'unit' => $mapping->unit?->name,
            ],
            module: 'laboratory', pageKey: 'A6.11',
            reason: "Mapping {$mapping->analyte_code} → {$mapping->parameter?->name} on {$labAnalyzer->name}");

        return back()->with('success', "Mapped {$mapping->analyte_code} → {$mapping->parameter?->name}.");
    }

    public function destroyMapping(LabAnalyzer $labAnalyzer, AnalyzerTestMapping $mapping): RedirectResponse
    {
        abort_unless(
            LabAnalyzer::whereKey($labAnalyzer->id)->exists()
            && $mapping->lab_analyzer_id === $labAnalyzer->id, 404);

        $label = "{$mapping->analyte_code} → {$mapping->parameter?->name}";
        $mapping->delete();

        AuditLogger::record('delete', $labAnalyzer, old: ['mapping' => $label],
            module: 'laboratory', pageKey: 'A6.11', reason: "Mapping {$label} removed from {$labAnalyzer->name}");

        return back()->with('success', "Mapping {$label} removed.");
    }
}
