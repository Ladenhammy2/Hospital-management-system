<?php

namespace App\Http\Controllers;

use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\AuditLogger;
use App\Services\LabResultService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.5 — Result Entry: the bench queue of received items awaiting
 *  values + the tech's own preliminary drafts. The grid is the test's
 *  parameter map (A6.4) — each numeric value is flagged at save by
 *  the resolved reference range (C-4); criticals auto-raise alerts.
 *  Every bound row is re-verified under the tenant scope (S-7). */
class LabResultEntryController extends Controller
{
    /** The entry worklist: received items + preliminary drafts. */
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.5',
            reason: 'Result entry queue viewed');

        $user = $request->user();
        $row = function (LabOrderItem $i) use ($user) {
            $o = $i->order;
            $p = $o?->encounter?->visit?->patient;
            $latest = $i->latestResult();
            $received = $i->latestSample();
            $restricted = (bool) $i->test?->restricted;
            $masked = $restricted && ! RestrictedLab::sees($i->test, $user, $i);

            return [
                'id' => $i->id,
                'status' => $i->status,
                'priority' => $o?->priority,
                // S-9 — masked server-side without B6.R + care relation.
                'test' => $masked ? RestrictedLab::MASKED_NAME : $i->test?->name,
                'code' => $masked ? null : $i->test?->code,
                'restricted' => $restricted,
                'masked' => $masked,
                'section' => $i->test?->section?->name,
                'parameter_count' => $i->test?->parameters->count() ?? 0,
                'ordered_by' => $o?->orderedBy?->name,
                'received_at' => $received?->received_at?->format('d/m H:i'),
                'accession' => $received?->accession_number,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : null,
                'draft' => $latest && $latest->isPreliminary() ? [
                    'id' => $latest->id,
                    'version' => $latest->version,
                    'entered_by' => $latest->enteredBy?->name,
                    'entered_at' => $latest->entered_at?->format('d/m H:i'),
                    'values_filled' => $latest->values->count(),
                ] : null,
            ];
        };

        $awaiting = LabOrderItem::query()
            ->whereIn('status', ['received', 'resulted'])
            ->where(fn ($q) => $q
                ->where('status', 'received')
                ->orWhereHas('results', fn ($r) => $r->where('status', 'preliminary')))
            ->with([
                'test:id,name,code,lab_section_id,restricted',
                'test.section:id,name',
                'test.parameters:id',
                'results' => fn ($r) => $r->where('status', 'preliminary')->with(['enteredBy:id,name', 'values:id,lab_result_id']),
                'order:id,encounter_id,ordered_by,ordered_at,priority',
                'order.orderedBy:id,name',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'order.encounter.visit.patient.gender:id,name',
                'order.encounter.doctorProfile:id,staff_id',
                'order.encounter.doctorProfile.staff:id,user_id',
                'samples:id,collected_by,received_by',
            ])
            ->get()
            ->sortBy(fn ($i) => ($i->order?->priority === 'stat' ? '0' : '1').$i->order?->ordered_at?->timestamp)
            ->values()
            ->map($row)->all();

        // The recently-released feed takes an optional release window;
        // no dates = the latest few, unchanged. The entry queue itself
        // is live state — a range never filters it.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $recent = LabResult::query()
            ->whereNotNull('released_at')
            ->when($from, fn ($q) => $q->whereDate('released_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('released_at', '<=', $to))
            ->with(['orderItem.test:id,name,restricted', 'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name',
                'orderItem.order:id,encounter_id,ordered_by',
                'orderItem.order.encounter.doctorProfile:id,staff_id',
                'orderItem.order.encounter.doctorProfile.staff:id,user_id',
                'orderItem.samples:id,collected_by,received_by',
                'releasedBy:id,name', 'values'])
            ->orderByDesc('released_at')
            ->limit($from || $to ? 200 : 10)
            ->get()
            ->map(fn (LabResult $r) => [
                'id' => $r->id,
                'test' => RestrictedLab::testName($r->orderItem?->test, $user, $r->orderItem),
                'restricted' => (bool) $r->orderItem?->test?->restricted,
                'patient' => $r->orderItem?->order?->encounter?->visit?->patient?->fullName(),
                'flagged' => $r->values->where('flag', '!=', 'normal')->count(),
                'released_at' => $r->released_at?->format('d/m H:i'),
                'released_by' => $r->releasedBy?->name,
            ])->all();

        return Inertia::render('Laboratory/ResultEntry', [
            'queue' => $awaiting,
            'recentReleased' => $recent,
            'stats' => [
                'awaiting' => collect($awaiting)->whereNull('draft')->count(),
                'drafts' => collect($awaiting)->whereNotNull('draft')->count(),
                'released_today' => LabResult::query()->whereNotNull('released_at')
                    ->whereDate('released_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** The grid form for one received item (or the author's draft).
     *  A restricted test opens for B6.R holders — anyone else needs an
     *  S-10 break-glass grant (read-only: writes still demand B6.R). */
    public function enter(LabOrderItem $item, Request $request): Response
    {
        abort_unless(LabOrderItem::whereKey($item->id)->exists(), 404);
        abort_unless(in_array($item->status, ['received', 'resulted']), 404);

        $user = $request->user();
        $viaBreakGlass = false;
        if (! RestrictedLab::mayViewDetail($item->test, $user, 'item', $item->id, $item)) {
            AuditLogger::denied('B6.5', 'view', $user);
            abort(403);
        }
        $viaBreakGlass = (bool) $item->test?->restricted && ! RestrictedLab::sees($item->test, $user, $item);

        AuditLogger::record('view', $item, module: 'laboratory', pageKey: 'B6.5',
            reason: 'Result entry opened — '.RestrictedLab::auditName($item->test)
                .($viaBreakGlass ? ' (break-glass)' : ''));

        $item->loadMissing([
            'test.parameters.unit:id,name',
            'test:id,name,code,lab_section_id',
            'order:id,encounter_id,ordered_by,ordered_at,priority,clinical_note',
            'order.orderedBy:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
        ]);

        $o = $item->order;
        $patient = $o?->encounter?->visit?->patient;
        $draft = $item->latestResult();
        $draftValues = $draft && $draft->isPreliminary()
            ? $draft->values->keyBy('lab_test_parameter_id') : collect();

        $service = app(LabResultService::class);

        return Inertia::render('Laboratory/ResultEntryForm', [
            'item' => [
                'id' => $item->id,
                'status' => $item->status,
                'test' => $item->test?->name,
                'code' => $item->test?->code,
                'priority' => $o?->priority,
                'ordered_by' => $o?->orderedBy?->name,
                'clinical_note' => $o?->clinical_note,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'accession' => $item->latestSample()?->accession_number,
                'restricted' => (bool) $item->test?->restricted,
                'consent_obtained' => (bool) $item->consent_obtained,
                'patient' => $patient ? [
                    'name' => $patient->fullName(), 'mrn' => $patient->mrn,
                    'dob' => $patient->dob?->format('d/m/Y'),
                    'sex' => $patient->gender?->name, 'age' => $patient->ageLabel(),
                ] : null,
            ],
            // S-10 — under break-glass the grid is a read view; the
            // save endpoint still demands B6.R.
            'read_only' => $viaBreakGlass,
            'parameters' => $item->test?->parameters->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code,
                'value_type' => $p->value_type,
                'options' => $p->value_type === 'select' ? $p->optionList() : [],
                'unit' => $p->unit?->name,
                // The range that will flag this patient's value — resolved now so
                // the tech sees the applied band before typing (C-4/D-8 preview).
                'range' => ($range = $service->resolveRange($p, $item->lab_test_id, $patient)) ? [
                    'label' => $range->label(),
                    'low' => $range->low !== null ? (float) $range->low : null,
                    'high' => $range->high !== null ? (float) $range->high : null,
                    'critical_low' => $range->critical_low !== null ? (float) $range->critical_low : null,
                    'critical_high' => $range->critical_high !== null ? (float) $range->critical_high : null,
                ] : null,
            ])->values()->all() ?? [],
            // A6.15 — interpretation boilerplate scoped to the test's
            // section (generic rows always offered); picking one fills
            // the note field — a snapshot, never a link.
            'templateOptions' => \App\Models\LabInterpretationTemplate::query()
                ->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->where(fn ($q) => $q->whereNull('lab_section_id')
                    ->orWhere('lab_section_id', $item->test?->lab_section_id))
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'body']),
            'draft' => $draft && $draft->isPreliminary() ? [
                'id' => $draft->id,
                'version' => $draft->version,
                'entered_by' => $draft->enteredBy?->name,
                'entered_by_id' => $draft->entered_by,
                'notes' => $draft->notes,
                'values' => $draftValues->map(fn ($v) => ['parameter_id' => $v->lab_test_parameter_id, 'value' => $v->value])->values()->all(),
            ] : null,
        ]);
    }

    /** Save the grid — new result, or the author's own draft rewrite. */
    public function store(LabOrderItem $item, Request $request, LabResultService $service): RedirectResponse
    {
        abort_unless(LabOrderItem::whereKey($item->id)->exists(), 404);

        // S-9/S-10 — writes on restricted tests need the full gate
        // (B6.R + care relationship); break-glass is read-only.
        if (! RestrictedLab::mayWrite($item->test, $request->user(), $item)) {
            AuditLogger::denied('B6.5', 'create', $request->user());

            return back()->withErrors(['values' => 'This restricted test needs the restricted-data permission (B6.R) and a care relationship to this patient.']);
        }

        $data = $request->validate([
            'values' => ['required', 'array', 'min:1', 'max:60'],
            'values.*.parameter_id' => ['required', 'integer'],
            'values.*.value' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $service->enter($item, $data['values'], $data['notes'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect('/laboratory/results')->with('success',
            "Result v{$result->version} entered for ".RestrictedLab::testName($item->test, $request->user(), $item)." — awaiting validation.");
    }
}
