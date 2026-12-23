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

/** B6.6 — Validation / Approval: the second-signature queue.
 *  Preliminary results wait here for a validator who is NOT the
 *  entrant (SoD — enforced again in the service; roles holding the
 *  B6.6S approve override may validate their own entries). Verified results
 *  list alongside for amendment (C-5): a correction is a new
 *  version with a mandatory reason, never a silent edit. */
class LabValidationController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.6',
            reason: 'Validation queue viewed');

        $user = $request->user();
        $row = function (LabResult $r) use ($user) {
            $restricted = (bool) $r->orderItem?->test?->restricted;
            $canRestricted = ! $restricted
                || RestrictedLab::sees($r->orderItem?->test, $user, $r->orderItem);

            return [
            'id' => $r->id,
            'item_id' => $r->lab_order_item_id,
            'version' => $r->version,
            'status' => $r->status,
            // S-9 — the test identity and per-analyte flags are masked
            // server-side without B6.R + a care relationship.
            'test' => $canRestricted ? $r->orderItem?->test?->name : RestrictedLab::MASKED_NAME,
            'code' => $canRestricted ? $r->orderItem?->test?->code : null,
            'restricted' => $restricted,
            'masked' => $restricted && ! $canRestricted,
            'priority' => $r->orderItem?->order?->priority,
            'visit_number' => $r->orderItem?->order?->encounter?->visit?->visit_number,
            'patient' => ($p = $r->orderItem?->order?->encounter?->visit?->patient) ? [
                'name' => $p->fullName(), 'mrn' => $p->mrn,
                'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
            ] : null,
            'values_count' => $r->values->count(),
            'flagged' => $canRestricted
                ? $r->values->where('flag', '!=', 'normal')->map(
                    fn ($v) => "{$v->parameter?->name} {$v->flag}"
                )->values()->all()
                : $r->values->where('flag', '!=', 'normal')->map(fn () => 'flagged')->values()->all(),
            'critical' => $r->values->contains(fn ($v) => $v->isCritical()),
            'entered_by' => $r->enteredBy?->name,
            'entered_by_id' => $r->entered_by,
            'entered_at' => $r->entered_at?->format('d/m H:i'),
            'amends_id' => $r->amends_id,
            'amendment_reason' => $r->amendment_reason,
            'released_at' => $r->released_at?->format('d/m H:i'),
            ];
        };

        $with = [
            'orderItem.test:id,name,code,restricted',
            'orderItem.order:id,encounter_id,ordered_by,priority',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'orderItem.order.encounter.doctorProfile:id,staff_id',
            'orderItem.order.encounter.doctorProfile.staff:id,user_id',
            'orderItem.samples:id,collected_by,received_by',
            'enteredBy:id,name',
            'values.parameter:id,name',
        ];

        $pending = LabResult::query()
            ->where('status', 'preliminary')
            ->with($with)
            ->orderBy('entered_at')
            ->get()
            ->sortBy(fn ($r) => ($r->orderItem?->order?->priority === 'stat' ? '0' : '1').$r->entered_at?->timestamp)
            ->values()
            ->map($row)->all();

        // The verified lane takes an optional validated-on window; no
        // dates = the latest few, unchanged. The pending queue is live
        // state — a range never filters it.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $verified = LabResult::query()
            ->where('status', 'final')
            ->when($from, fn ($q) => $q->whereDate('validated_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('validated_at', '<=', $to))
            ->with(array_merge($with, ['validatedBy:id,name', 'releasedBy:id,name']))
            ->orderByDesc('validated_at')
            ->limit($from || $to ? 200 : 15)
            ->get()
            ->map($row)->all();

        return Inertia::render('Laboratory/Validation', [
            'pending' => $pending,
            'verified' => $verified,
            'stats' => [
                'pending' => count($pending),
                'mine' => collect($pending)->where('entered_by_id', $request->user()->id)->count(),
                'verified_today' => LabResult::query()->whereNotNull('validated_at')
                    ->whereDate('validated_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Second signature — the service refuses the entrant's own work.
     *  A restricted result also demands the B6.R class permission. */
    public function verify(LabResult $result, Request $request, LabResultService $service): RedirectResponse
    {
        $this->abortIfOffBench($result);
        if ($deny = $this->denyIfRestricted($result, $request->user(), 'approve')) {
            return $deny;
        }

        try {
            $service->verify($result, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            'Validated — '.RestrictedLab::testName($result->orderItem?->test, $request->user(), $result->orderItem)
                ." (v{$result->version}) is final.");
    }

    /** Amend form: the verified result's values, prefilled, + the
     *  mandatory reason (C-5). Restricted detail opens for B6.R, or a
     *  read-only S-10 break-glass. */
    public function amend(LabResult $result, Request $request): Response
    {
        $this->abortIfOffBench($result);
        abort_unless($result->isFinal(), 404);

        $user = $request->user();
        $viaBreakGlass = false;
        if (! RestrictedLab::mayViewDetail($result->orderItem?->test, $user, 'result', $result->id, $result->orderItem)) {
            AuditLogger::denied('B6.6', 'view', $user);
            abort(403);
        }
        $viaBreakGlass = (bool) $result->orderItem?->test?->restricted
            && ! RestrictedLab::sees($result->orderItem?->test, $user, $result->orderItem);

        AuditLogger::record('view', $result, module: 'laboratory', pageKey: 'B6.6',
            reason: 'Amendment form opened — '.RestrictedLab::auditName($result->orderItem?->test)
                ." v{$result->version}".($viaBreakGlass ? ' (break-glass)' : ''));

        $item = $result->orderItem;
        $item->loadMissing([
            'test.parameters.unit:id,name',
            'order:id,encounter_id,ordered_by,priority,clinical_note',
            'order.orderedBy:id,name',
            'order.encounter.visit:id,visit_number,patient_id',
            'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'order.encounter.visit.patient.gender:id,name',
        ]);
        $result->loadMissing(['values.parameter:id,name', 'enteredBy:id,name', 'validatedBy:id,name']);

        $patient = $item->order?->encounter?->visit?->patient;
        $service = app(LabResultService::class);

        return Inertia::render('Laboratory/ResultEntryForm', [
            'item' => [
                'id' => $item->id,
                'status' => $item->status,
                'test' => $item->test?->name,
                'code' => $item->test?->code,
                'priority' => $item->order?->priority,
                'ordered_by' => $item->order?->orderedBy?->name,
                'clinical_note' => $item->order?->clinical_note,
                'visit_number' => $item->order?->encounter?->visit?->visit_number,
                'accession' => $item->latestSample()?->accession_number,
                'patient' => $patient ? [
                    'name' => $patient->fullName(), 'mrn' => $patient->mrn,
                    'dob' => $patient->dob?->format('d/m/Y'),
                    'sex' => $patient->gender?->name, 'age' => $patient->ageLabel(),
                ] : null,
            ],
            'parameters' => $item->test?->parameters->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'code' => $p->code,
                'value_type' => $p->value_type,
                'options' => $p->value_type === 'select' ? $p->optionList() : [],
                'unit' => $p->unit?->name,
                'range' => ($range = $service->resolveRange($p, $item->lab_test_id, $patient)) ? [
                    'label' => $range->label(),
                    'low' => $range->low !== null ? (float) $range->low : null,
                    'high' => $range->high !== null ? (float) $range->high : null,
                    'critical_low' => $range->critical_low !== null ? (float) $range->critical_low : null,
                    'critical_high' => $range->critical_high !== null ? (float) $range->critical_high : null,
                ] : null,
            ])->values()->all() ?? [],
            'amending' => [
                'id' => $result->id,
                'version' => $result->version,
                'entered_by' => $result->enteredBy?->name,
                'validated_by' => $result->validatedBy?->name,
                'released' => $result->isReleased(),
                'values' => $result->values->map(fn ($v) => [
                    'parameter_id' => $v->lab_test_parameter_id,
                    'value' => $v->value,
                    'flag' => $v->flag,
                ])->values()->all(),
            ],
            'read_only' => $viaBreakGlass,
        ]);
    }

    /** Store the amended version — reason mandatory (C-5); restricted
     *  results need B6.R — break-glass never edits (S-10). */
    public function storeAmend(LabResult $result, Request $request, LabResultService $service): RedirectResponse
    {
        $this->abortIfOffBench($result);
        if ($deny = $this->denyIfRestricted($result, $request->user(), 'edit')) {
            return $deny;
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:300'],
            'values' => ['required', 'array', 'min:1', 'max:60'],
            'values.*.parameter_id' => ['required', 'integer'],
            'values.*.value' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $new = $service->amend($result, $data['values'], $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect('/laboratory/validation')->with('success',
            "Amendment v{$new->version} created — it runs the verify → release chain again.");
    }

    /** Tenant + bench re-verify — bindings resolve pre-context (S-7). */
    protected function abortIfOffBench(LabResult $result): void
    {
        abort_unless(LabResult::whereKey($result->id)->exists(), 404);
    }

    /** S-9/S-10 — write actions on a restricted result demand the
     *  full gate (B6.R + care relationship); denials are audited. */
    protected function denyIfRestricted(LabResult $result, \App\Models\User $user, string $cap): ?RedirectResponse
    {
        if (! RestrictedLab::mayWrite($result->orderItem?->test, $user, $result->orderItem)) {
            AuditLogger::denied('B6.6', $cap, $user);

            return back()->withErrors(['result' => 'This restricted result needs the restricted-data permission (B6.R) and a care relationship to this patient.']);
        }

        return null;
    }
}
