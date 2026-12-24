<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\PatientFlowsheet;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\FlowsheetService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B5.14 — patient flowsheets: open/close frames and the readings grid. */
class FlowsheetController extends Controller
{
    public function __construct(private readonly FlowsheetService $service) {}

    /** GET /patients/{patient}/flowsheets — open + closed flowsheets. */
    public function index(Patient $patient): Response
    {
        $flowsheets = $this->service->flowsheetsFor($patient)->map(fn (PatientFlowsheet $f) => [
            'id' => $f->id, 'kind' => $f->kind, 'kind_label' => FlowsheetService::KINDS[$f->kind]['label'] ?? $f->kind,
            'title' => $f->title, 'status' => $f->status,
            'opened_at' => $f->opened_at?->toIso8601String(), 'opened_by' => $f->openedBy?->name,
            'closed_at' => $f->closed_at?->toIso8601String(), 'closed_by' => $f->closedBy?->name,
            'close_reason' => $f->close_reason, 'readings_count' => $f->readings_count,
        ]);

        $activeKinds = $flowsheets->where('status', 'active')->pluck('kind')->all();
        $kinds = collect(FlowsheetService::KINDS)->map(fn ($c, $k) => [
            'kind' => $k, 'label' => $c['label'], 'hint' => $c['hint'],
            'meta_fields' => $c['meta'], 'has_active' => in_array($k, $activeKinds, true),
        ])->values();

        return Inertia::render('Patients/Flowsheets', [
            'patient' => ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->full_name,
                'age_label' => $patient->age_label, 'sex' => $patient->sex],
            'flowsheets' => $flowsheets,
            'kinds' => $kinds,
        ]);
    }

    /** POST /patients/{patient}/flowsheets — open a flowsheet. */
    public function store(Request $request, Patient $patient)
    {
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(array_keys(FlowsheetService::KINDS))],
            'title' => 'nullable|string|max:120',
            'lmp' => 'nullable|date|before_or_equal:today',
            'edd' => 'nullable|date|after:lmp',
            'gravida' => 'nullable|integer|min:0|max:30',
            'para' => 'nullable|integer|min:0|max:30',
            'diagnosis_id' => 'nullable|integer|min:1',
        ]);
        $meta = $request->only(['lmp', 'edd', 'gravida', 'para', 'diagnosis_id']);

        $this->service->openFlowsheet($patient, $data['kind'], $data['title'] ?? null, $meta, Auth::user());

        return redirect()->route('patients.flowsheets.index', $patient)
            ->with('success', 'Flowsheet opened.');
    }

    /** GET /patients/{patient}/flowsheets/{flowsheet} — the grid. */
    public function show(Patient $patient, PatientFlowsheet $flowsheet): Response
    {
        abort_if($flowsheet->patient_id !== $patient->id, 404); // S-7

        $liveVisit = Visit::where('patient_id', $patient->id)
            ->whereIn('status', ['in_triage', 'in_consultation'])
            ->latest('arrived_at')->value('id');

        $matrix = $this->service->matrix($flowsheet);
        $config = FlowsheetService::KINDS[$flowsheet->kind] ?? ['label' => $flowsheet->kind];

        return Inertia::render('Patients/FlowsheetShow', [
            'patient' => ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->full_name,
                'age_label' => $patient->age_label, 'sex' => $patient->sex],
            'flowsheet' => [
                'id' => $flowsheet->id, 'kind' => $flowsheet->kind, 'kind_label' => $config['label'],
                'title' => $flowsheet->title, 'status' => $flowsheet->status,
                'opened_at' => $flowsheet->opened_at?->toIso8601String(),
                'opened_by' => $flowsheet->openedBy?->name,
                'closed_at' => $flowsheet->closed_at?->toIso8601String(),
                'closed_by' => $flowsheet->closedBy?->name,
                'close_reason' => $flowsheet->close_reason,
            ],
            'anchors' => $this->service->anchors($flowsheet),
            'types' => $matrix['types'],
            'columns' => $matrix['columns'],
            'cells' => $matrix['cells'],
            'chart' => $this->service->chart($flowsheet),
            'has_live_visit' => (bool) $liveVisit,
        ]);
    }

    /** POST /patients/{patient}/flowsheets/{flowsheet}/close */
    public function close(Request $request, Patient $patient, PatientFlowsheet $flowsheet)
    {
        abort_if($flowsheet->patient_id !== $patient->id, 404); // S-7
        $data = $request->validate(['reason' => 'required|string|max:500']);

        $this->service->closeFlowsheet($flowsheet, $data['reason'], Auth::user());

        return redirect()->route('patients.flowsheets.show', [$patient, $flowsheet])
            ->with('success', 'Flowsheet closed.');
    }

    /** POST /patients/{patient}/flowsheets/{flowsheet}/record — a capture session. */
    public function record(Request $request, Patient $patient, PatientFlowsheet $flowsheet)
    {
        abort_if($flowsheet->patient_id !== $patient->id, 404); // S-7
        $data = $request->validate([
            'readings' => 'required|array|min:1',
            'readings.*.type_id' => 'required|integer|exists:vital_sign_types,id',
            'readings.*.value' => 'nullable|string|max:50',
            'readings.*.value_2' => 'nullable|string|max:50',
            'readings.*.value_text' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:500',
        ]);

        $this->service->recordOnFlowsheet($flowsheet, $data['readings'], $data['note'] ?? null, Auth::user());

        return redirect()->route('patients.flowsheets.show', [$patient, $flowsheet])
            ->with('success', 'Readings recorded.');
    }
}
