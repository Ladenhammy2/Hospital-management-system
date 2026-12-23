<?php

namespace App\Http\Controllers;

use App\Models\LabResult;
use App\Services\AuditLogger;
use App\Services\LabResultService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.7 — Result Printing / Release. The release queue holds every
 *  validated (final) result still behind the C-6 gate; releasing
 *  stamps released_by/at and makes it chart-visible + printable.
 *  The report is the released truth: values with flags, the range
 *  that flagged each (D-8 snapshot), and the ordering ↔ performing
 *  signature pair (C-9). */
class LabResultReportController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.7',
            reason: 'Release / report queue viewed');

        $user = $request->user();
        $with = [
            'orderItem.test:id,name,code,restricted',
            'orderItem.order:id,encounter_id,ordered_by,priority',
            'orderItem.order.orderedBy:id,name',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'orderItem.order.encounter.doctorProfile:id,staff_id',
            'orderItem.order.encounter.doctorProfile.staff:id,user_id',
            'orderItem.samples:id,collected_by,received_by',
            'enteredBy:id,name', 'validatedBy:id,name', 'releasedBy:id,name',
            'values.parameter:id,name',
        ];

        $row = function (LabResult $r) use ($user) {
            $restricted = (bool) $r->orderItem?->test?->restricted;
            $masked = $restricted
                && ! RestrictedLab::sees($r->orderItem?->test, $user, $r->orderItem);

            return [
            'id' => $r->id,
            'version' => $r->version,
            // S-9 — masked server-side without B6.R + care relation.
            'test' => $masked ? RestrictedLab::MASKED_NAME : $r->orderItem?->test?->name,
            'code' => $masked ? null : $r->orderItem?->test?->code,
            'restricted' => $restricted,
            'masked' => $masked,
            'priority' => $r->orderItem?->order?->priority,
            'visit_number' => $r->orderItem?->order?->encounter?->visit?->visit_number,
            'patient' => ($p = $r->orderItem?->order?->encounter?->visit?->patient) ? [
                'name' => $p->fullName(), 'mrn' => $p->mrn,
                'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
            ] : null,
            'flagged' => $r->values->where('flag', '!=', 'normal')->count(),
            'critical' => $r->values->contains(fn ($v) => $v->isCritical()),
            'validated_by' => $r->validatedBy?->name,
            'validated_at' => $r->validated_at?->format('d/m H:i'),
            'released_by' => $r->releasedBy?->name,
            'released_at' => $r->released_at?->format('d/m H:i'),
            ];
        };

        $releasable = LabResult::query()
            ->where('status', 'final')->whereNull('released_at')
            ->with($with)->orderBy('validated_at')->get()
            ->map($row)->all();

        // The released shelf takes an optional release window; no
        // dates = the latest few, unchanged. The releasable queue is
        // live state — a range never filters it.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $released = LabResult::query()
            ->whereNotNull('released_at')->where('status', 'final')
            ->when($from, fn ($q) => $q->whereDate('released_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('released_at', '<=', $to))
            ->with($with)->orderByDesc('released_at')->limit($from || $to ? 200 : 20)->get()
            ->map($row)->all();

        return Inertia::render('Laboratory/Reports', [
            'releasable' => $releasable,
            'released' => $released,
            'stats' => [
                'releasable' => count($releasable),
                'released_today' => LabResult::query()->whereNotNull('released_at')
                    ->whereDate('released_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** C-6 — release to the chart and the report. Restricted results
     *  need B6.R — a release exposes the data to the chart (S-9). */
    public function release(LabResult $result, Request $request, LabResultService $service): RedirectResponse
    {
        abort_unless(LabResult::whereKey($result->id)->exists(), 404);
        if (! RestrictedLab::mayWrite($result->orderItem?->test, $request->user(), $result->orderItem)) {
            AuditLogger::denied('B6.7', 'edit', $request->user());

            return back()->withErrors(['result' => 'This restricted result needs the restricted-data permission (B6.R) and a care relationship to this patient.']);
        }

        try {
            $service->release($result, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            'Released — '.RestrictedLab::testName($result->orderItem?->test, $request->user(), $result->orderItem)
                .' is now visible on the chart.');
    }

    /** The printable lab report — released results only (C-6). A
     *  restricted report needs B6.R or an S-10 break-glass grant —
     *  S-12 keeps it out of casual print view. */
    public function print(LabResult $result, Request $request): Response
    {
        abort_unless(LabResult::whereKey($result->id)->exists(), 404);
        abort_unless($result->isReleased(), 404);   // nothing prints behind the gate

        $user = $request->user();
        $viaBreakGlass = false;
        if (! RestrictedLab::mayViewDetail($result->orderItem?->test, $user, 'result', $result->id, $result->orderItem)) {
            AuditLogger::denied('B6.7', 'view', $user);
            abort(403);
        }
        $viaBreakGlass = (bool) $result->orderItem?->test?->restricted
            && ! RestrictedLab::sees($result->orderItem?->test, $user, $result->orderItem);

        AuditLogger::record('view', $result, module: 'laboratory', pageKey: 'B6.7',
            reason: 'Report printed — '.RestrictedLab::auditName($result->orderItem?->test)
                ." v{$result->version}".($viaBreakGlass ? ' (break-glass)' : ''));

        $result->loadMissing([
            'values.parameter:id,name',
            'orderItem.test:id,name,code,restricted',
            'orderItem.order:id,encounter_id,ordered_by,ordered_at,priority',
            'orderItem.order.orderedBy:id,name',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'enteredBy:id,name', 'validatedBy:id,name', 'releasedBy:id,name',
            'amends:id,version,released_at',
        ]);

        $item = $result->orderItem;
        $order = $item?->order;
        $patient = $order?->encounter?->visit?->patient;

        return Inertia::render('Laboratory/ResultReport', [
            'report' => [
                'test' => $item?->test?->name,
                'code' => $item?->test?->code,
                'restricted' => (bool) $item?->test?->restricted,
                'break_glass' => $viaBreakGlass,
                'version' => $result->version,
                'amends_version' => $result->amends?->version,
                'amendment_reason' => $result->amendment_reason,
                'priority' => $order?->priority,
                'accession' => $item?->latestSample()?->accession_number,
                'ordered_by' => $order?->orderedBy?->name,
                'ordered_at' => $order?->ordered_at?->format('d/m/Y H:i'),
                'notes' => $result->notes,
                'entered_by' => $result->enteredBy?->name,
                'entered_at' => $result->entered_at?->format('d/m/Y H:i'),
                'validated_by' => $result->validatedBy?->name,
                'validated_at' => $result->validated_at?->format('d/m/Y H:i'),
                'released_by' => $result->releasedBy?->name,
                'released_at' => $result->released_at?->format('d/m/Y H:i'),
            ],
            'patient' => $patient ? [
                'name' => $patient->fullName(),
                'mrn' => $patient->mrn,
                'dob' => $patient->dob?->format('d/m/Y'),
                'sex' => $patient->gender?->name,
                'age' => $patient->ageLabel(),
            ] : null,
            'visit_number' => $order?->encounter?->visit?->visit_number,
            'values' => $result->values->map(fn ($v) => [
                'parameter' => $v->parameter?->name,
                'value' => $v->value,
                'unit' => $v->unit_name,
                'flag' => $v->flag,
                'ref_range_used' => $v->ref_range_used,
            ])->values()->all(),
        ]);
    }
}
