<?php

namespace App\Http\Controllers;

use App\Models\Visit;
use App\Models\VitalReading;
use App\Models\VitalSignType;
use App\Services\AuditLogger;
use App\Services\VitalsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.1 — vitals capture: the nurse records a reading set against an
 *  in-triage visit. The form is catalog-driven (A5.9 vital sign types)
 *  so the measurable set is configurable; the capture itself is a
 *  {visit}-scoped page reached from the triage lane. */
class VitalsController extends Controller
{
    public function show(Visit $visit): Response
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        AuditLogger::record('view', $visit, module: 'visits', pageKey: 'B4.1',
            reason: "Vitals screen viewed for {$visit->visit_number}");

        // Only types this facility offers — restricted types stay
        // off the grid entirely (S-7: the pivot is the grant).
        $types = VitalSignType::query()->where('active', true)
            ->forBranch($visit->branch_id)
            ->orderBy('display_order')->orderBy('name')
            ->get()
            ->map(fn (VitalSignType $t) => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'unit' => $t->unit,
                'value_kind' => $t->value_kind,
                'normal_min' => $t->normal_min,
                'normal_max' => $t->normal_max,
            ])->all();

        // Latest value per type — the reference column on the form.
        $latest = [];
        $readings = VitalReading::query()
            ->where('visit_id', $visit->id)
            ->with(['values.type', 'takenBy:id,name'])
            ->orderByDesc('taken_at')
            ->get();

        $history = $readings->map(function (VitalReading $r) {
            return [
                'id' => $r->id,
                'taken_at' => $r->taken_at?->toIso8601String(),
                'taken_by' => $r->takenBy?->name,
                'note' => $r->note,
                'values' => $r->values->sortBy('vital_sign_type_id')->values()
                    ->map(fn ($v) => [
                        'name' => $v->type?->name ?? '—',
                        'unit' => $v->type?->unit,
                        'display' => $v->type?->renderValue($v),
                        'out_of_range' => $v->type?->isOutOfRange($v) ?? false,
                    ])->all(),
            ];
        })->all();

        foreach ($readings as $reading) {
            foreach ($reading->values as $v) {
                if (! isset($latest[$v->vital_sign_type_id]) && $v->type) {
                    $latest[$v->vital_sign_type_id] = [
                        'display' => $v->type->renderValue($v),
                        'out_of_range' => $v->type->isOutOfRange($v),
                        // Raw values — the form pre-fills its inputs so a
                        // returning nurse sees what was already captured.
                        'value' => $v->value,
                        'value_2' => $v->value_2,
                        'value_text' => $v->value_text,
                        'taken_by' => $reading->takenBy?->name,
                        'taken_at' => $reading->taken_at?->toIso8601String(),
                    ];
                }
            }
        }

        $visit->loadMissing(['patient:id,mrn,first_name,middle_name,last_name,dob,gender_id', 'patient.gender:id,name']);

        return Inertia::render('Visits/Vitals', [
            'visit' => [
                'id' => $visit->id,
                'visit_number' => $visit->visit_number,
                'status' => $visit->status,
                'can_record' => in_array($visit->status, ['in_triage', 'in_consultation'], true),
            ],
            'patient' => $visit->patient ? [
                'id' => $visit->patient->id,
                'name' => $visit->patient->fullName(),
                'mrn' => $visit->patient->mrn,
                'age' => $visit->patient->ageLabel(),
                'sex' => $visit->patient->gender?->name,
            ] : null,
            'types' => $types,
            'latest' => $latest,
            'readings' => $history,
        ]);
    }

    public function store(Visit $visit, Request $request, VitalsService $service): RedirectResponse
    {
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $data = $request->validate([
            'readings' => ['required', 'array'],
            'readings.*.type_id' => ['required', 'integer',
                Rule::exists('vital_sign_types', 'id')
                    ->where('company_id', $request->user()->company_id)
                    ->whereNull('deleted_at')],
            'readings.*.value' => ['nullable', 'numeric', 'between:-100,2000'],
            'readings.*.value_2' => ['nullable', 'numeric', 'between:-100,2000'],
            'readings.*.value_text' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $reading = $service->record($visit, $request->user(),
                $data['readings'], $data['note'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $count = $reading->values()->count();

        return back()->with('success',
            "{$visit->visit_number} — {$count} vital(s) recorded.");
    }
}
