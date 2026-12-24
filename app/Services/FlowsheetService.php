<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientFlowsheet;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalReading;
use App\Models\VitalSignType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** B5.14 — flowsheets: a grouping frame over vital readings. The
 *  KIND map declares which A5.9 vital-sign-type codes each flowsheet
 *  grids — the measurements stay catalogue data; a flowsheet stores
 *  none itself (readings join via `vital_readings.flowsheet_id`).
 *
 *  Lifecycle: one ACTIVE flowsheet per patient+kind (checked under a
 *  row lock — MySQL lacks partial indexes); closing stamps
 *  closed_by/at + mandatory reason (F-4). Reading capture rides
 *  VitalsService::record — the visit's own contract (live statuses
 *  only) is untouched. */
class FlowsheetService
{
    /** kind → which vital codes grid, label, and its meta anchors. */
    public const KINDS = [
        'growth' => [
            'label' => 'Growth',
            'types' => ['weight', 'height', 'hc', 'muac'],
            'meta' => [],
            'hint' => 'Weight, height/length, head circumference, MUAC — plotted against age.',
        ],
        'anc' => [
            'label' => 'Antenatal (ANC)',
            'types' => ['weight', 'bp', 'fundal', 'fhr'],
            'meta' => ['lmp', 'edd', 'gravida', 'para'],
            'hint' => 'Weight, BP, fundal height and fetal heart across the pregnancy — scheduled off LMP/EDD.',
        ],
        'chronic' => [
            'label' => 'Chronic care',
            'types' => ['bp', 'weight', 'bgl', 'hba1c'],
            'meta' => ['diagnosis_id'],
            'hint' => 'BP, weight, blood glucose and HbA1c for long-term conditions.',
        ],
    ];

    /** WHO-recommended ANC contact weeks — guidance rows, not rules. */
    public const ANC_CONTACT_WEEKS = [12, 20, 26, 30, 34, 36, 38, 40];

    /** A patient's flowsheets — open first, then by kind. */
    public function flowsheetsFor(Patient $patient): Collection
    {
        return PatientFlowsheet::where('patient_id', $patient->id)
            ->with(['openedBy:id,name', 'closedBy:id,name'])
            ->withCount('readings')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('opened_at')
            ->get();
    }

    /** Open a flowsheet. One active per patient+kind (D-9) — checked
     *  under the write lock. ANC anchors need lmp (edd derives when
     *  not given: lmp + 280d); chronic accepts a diagnosis link. */
    public function openFlowsheet(Patient $patient, string $kind, ?string $title, array $meta, User $actor): PatientFlowsheet
    {
        $config = self::KINDS[$kind] ?? null;
        if (! $config) {
            throw ValidationException::withMessages(['kind' => 'Unknown flowsheet kind.']);
        }

        // Only the declared meta keys are kept — no free-form blob.
        $meta = collect($meta)->only($config['meta'])->filter(
            fn ($v) => $v !== null && trim((string) $v) !== '')->all();

        if ($kind === 'anc') {
            if (empty($meta['lmp'])) {
                throw ValidationException::withMessages(['lmp' => 'ANC needs the last menstrual period date.']);
            }
            $lmp = Carbon::parse($meta['lmp']);
            $meta['lmp'] = $lmp->toDateString();
            $meta['edd'] = ! empty($meta['edd'])
                ? Carbon::parse($meta['edd'])->toDateString()
                : $lmp->copy()->addDays(280)->toDateString();
        }

        if ($kind === 'chronic' && ! empty($meta['diagnosis_id'])) {
            // Diagnoses hang off encounters — verify the id belongs to
            // this patient through visit → encounter (S-7).
            $ok = \App\Models\Diagnosis::whereKey((int) $meta['diagnosis_id'])
                ->whereHas('encounter.visit', fn ($q) => $q->where('patient_id', $patient->id))->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['diagnosis_id' => 'Diagnosis does not belong to this patient.']);
            }
            $meta['diagnosis_id'] = (int) $meta['diagnosis_id'];
        }

        return DB::transaction(function () use ($patient, $kind, $title, $meta, $config, $actor) {
            // Lock the patient's flowsheet rows: second opener waits,
            // then sees the live one (D-9, V-9).
            $clash = PatientFlowsheet::where('patient_id', $patient->id)
                ->where('kind', $kind)->where('status', 'active')
                ->lockForUpdate()->exists();
            if ($clash) {
                throw ValidationException::withMessages([
                    'kind' => 'An active '.strtolower($config['label'])." flowsheet already exists — close it first.",
                ]);
            }

            $fs = PatientFlowsheet::create([
                'patient_id' => $patient->id,
                'kind' => $kind,
                'title' => $title ?: $config['label'],
                'meta' => $meta ?: null,
                'status' => 'active',
                'opened_by' => $actor->id,
                'opened_at' => now(),
            ]);

            AuditLogger::record('create', $fs,
                new: ['patient' => $patient->mrn, 'kind' => $kind, 'meta' => $meta],
                module: 'visits', pageKey: 'B5.14',
                reason: "{$config['label']} flowsheet opened on {$patient->mrn}");

            return $fs;
        });
    }

    /** Close a flowsheet — terminal, with a reason (F-4). Readings it
     *  collected stay on the record; it just stops accepting new ones. */
    public function closeFlowsheet(PatientFlowsheet $flowsheet, string $reason, User $actor): PatientFlowsheet
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'A close reason is required.']);
        }

        return DB::transaction(function () use ($flowsheet, $reason, $actor) {
            $doc = PatientFlowsheet::whereKey($flowsheet->id)->lockForUpdate()->firstOrFail();
            if (! $doc->isActive()) {
                throw ValidationException::withMessages(['flowsheet' => 'Only an active flowsheet can close.']);
            }

            $doc->forceFill([
                'status' => 'closed',
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'close_reason' => trim($reason),
            ])->save();

            AuditLogger::record('update', $doc,
                old: ['status' => 'active'], new: ['status' => 'closed', 'close_reason' => trim($reason)],
                module: 'visits', pageKey: 'B5.14',
                reason: "Flowsheet closed: {$reason}");

            return $doc->fresh();
        });
    }

    /** Record a capture session against the flowsheet — the reading
     *  lands on the patient's live visit (VitalsService's contract:
     *  in_triage / in_consultation only). Returns the reading. */
    public function recordOnFlowsheet(PatientFlowsheet $flowsheet, array $submitted, ?string $note, User $actor): VitalReading
    {
        $flowsheet = PatientFlowsheet::findOrFail($flowsheet->id); // re-verify (S-7)
        if (! $flowsheet->isActive()) {
            throw ValidationException::withMessages(['flowsheet' => 'This flowsheet is closed — reopen or close and open anew.']);
        }

        $visit = Visit::where('patient_id', $flowsheet->patient_id)
            ->whereIn('status', ['in_triage', 'in_consultation'])
            ->latest('arrived_at')->first();
        if (! $visit) {
            throw ValidationException::withMessages([
                'visit' => 'No live visit for this patient — vitals capture needs the patient in triage or consultation (B4.1).',
            ]);
        }

        return app(VitalsService::class)->record($visit, $actor, $submitted, $note, $flowsheet);
    }

    /**
     * The grid: vital types (rows) × reading sessions (columns),
     * cells rendered with the type's own formatter + range flag.
     * @return array{types: array, columns: array, cells: array}
     */
    public function matrix(PatientFlowsheet $flowsheet): array
    {
        $config = self::KINDS[$flowsheet->kind] ?? ['types' => []];

        $types = VitalSignType::where('active', true)
            ->forBranch($flowsheet->branch_id)
            ->whereIn('code', $config['types'])
            ->get(['id', 'code', 'name', 'unit', 'value_kind', 'normal_min', 'normal_max'])
            // Configured order, not alphabetical — sorted in PHP so
            // the matrix works on SQLite too (no FIELD()).
            ->sortBy(fn (VitalSignType $t) => array_search($t->code, $config['types'], true))
            ->values();

        $readings = $flowsheet->readings()
            ->with(['values', 'takenBy:id,name', 'visit:id,visit_number'])
            ->orderBy('taken_at')->get();

        $columns = $readings->map(fn (VitalReading $r) => [
            'id' => $r->id,
            'taken_at' => $r->taken_at?->toIso8601String(),
            'taken_by' => $r->takenBy?->name,
            'visit' => $r->visit?->visit_number,
            'note' => $r->note,
        ])->values()->all();

        $cells = [];
        foreach ($readings as $r) {
            foreach ($r->values as $v) {
                if (! $types->contains('id', $v->vital_sign_type_id)) {
                    continue; // captured a type outside this kind's grid
                }
                $t = $types->firstWhere('id', $v->vital_sign_type_id);
                $cells[$v->vital_sign_type_id][$r->id] = [
                    'display' => $t?->renderValue($v),
                    'out_of_range' => $t?->isOutOfRange($v) ?? false,
                ];
            }
        }

        return [
            'types' => $types->map(fn (VitalSignType $t) => [
                'id' => $t->id, 'code' => $t->code, 'name' => $t->name,
                'unit' => $t->unit, 'value_kind' => $t->value_kind,
            ])->values()->all(),
            'columns' => $columns,
            'cells' => $cells,
        ];
    }

    /** Per-kind derived anchors for the header — ANC gestation +
     *  contact schedule; chronic's linked diagnosis. */
    public function anchors(PatientFlowsheet $flowsheet): array
    {
        $meta = $flowsheet->meta ?? [];
        $out = [];

        if ($flowsheet->kind === 'anc' && ! empty($meta['lmp'])) {
            $lmp = Carbon::parse($meta['lmp']);
            $out['lmp'] = $lmp->toDateString();
            $out['edd'] = $meta['edd'] ?? $lmp->copy()->addDays(280)->toDateString();
            $out['gestation_weeks'] = (int) floor($lmp->diffInDays(now()) / 7);
            $out['gravida'] = $meta['gravida'] ?? null;
            $out['para'] = $meta['para'] ?? null;

            // Contact schedule: each recommended week + whether a
            // reading landed inside its window (±2 weeks).
            $out['contacts'] = collect(self::ANC_CONTACT_WEEKS)->map(function ($w) use ($lmp, $flowsheet) {
                $due = $lmp->copy()->addWeeks($w);
                $covered = $flowsheet->readings()
                    ->whereBetween('taken_at', [
                        $due->copy()->subWeeks(2)->startOfDay(),
                        $due->copy()->addWeeks(2)->endOfDay(),
                    ])->exists();

                return ['week' => $w, 'due_at' => $due->toDateString(),
                    'covered' => $covered, 'past' => $due->isPast()];
            })->all();
        }

        if ($flowsheet->kind === 'chronic' && ! empty($meta['diagnosis_id'])) {
            $diag = \App\Models\Diagnosis::with('code:id,code,description')->find($meta['diagnosis_id']);
            $out['diagnosis'] = $diag ? trim(($diag->code?->code ?? '').' '.($diag->code?->description ?? '')) : null;
        }

        return $out;
    }

    /** Series data for the kind's primary chart (first configured
     *  type present) — [date, numeric value] pairs. */
    public function chart(PatientFlowsheet $flowsheet): array
    {
        ['types' => $types, 'columns' => $columns, 'cells' => $cells] = $this->matrix($flowsheet);
        $series = [];
        foreach ($types as $t) {
            if (empty($cells[$t['id']]) || $t['value_kind'] !== 'number') {
                continue;
            }
            $points = [];
            foreach ($columns as $col) {
                $cell = $cells[$t['id']][$col['id']] ?? null;
                if ($cell && is_numeric($cell['display'])) {
                    $points[] = ['date' => substr((string) $col['taken_at'], 0, 10), 'value' => (float) $cell['display']];
                }
            }
            if (count($points) >= 2) {
                $series[] = ['name' => $t['name'].($t['unit'] ? " ({$t['unit']})" : ''), 'points' => $points];
            }
        }

        return $series;
    }
}
