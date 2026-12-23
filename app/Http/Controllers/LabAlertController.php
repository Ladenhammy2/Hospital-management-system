<?php

namespace App\Http\Controllers;

use App\Models\LabCriticalAlert;
use App\Services\AuditLogger;
use App\Services\LabAlertService;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.8 — Critical Value Alerts: the queue C-4's flags raise into.
 *  Open alerts sit oldest-first until acknowledged with a note — a
 *  critical value cannot be silently dismissed. Restricted-test
 *  alerts keep their severity but mask the analyte and the value
 *  unless the viewer holds B6.R (S-9/S-12). */
class LabAlertController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.8',
            reason: 'Critical alert queue viewed');

        $user = $request->user();
        $row = function (LabCriticalAlert $a) use ($user) {
            $item = $a->orderItem;
            $o = $item?->order;
            $p = $o?->encounter?->visit?->patient;
            $restricted = (bool) $item?->test?->restricted;
            $canSee = ! $restricted
                || ($item && RestrictedLab::sees($item->test, $user, $item));

            return [
                'id' => $a->id,
                'raised_at' => $a->raised_at?->format('d/m H:i'),
                'waiting_min' => $a->isOpen() ? max(0, (int) $a->raised_at?->diffInMinutes(now())) : null,
                'flag' => $a->flag,
                'occurrences' => $a->occurrences,
                'parameter' => $canSee ? $a->parameter_name : RestrictedLab::MASKED_PARAMETER,
                'value' => $canSee ? $a->result_value : null,
                'unit' => $canSee ? $a->unit_name : null,
                'restricted' => $restricted,
                'test' => $canSee ? $item?->test?->name : RestrictedLab::MASKED_NAME,
                'priority' => $o?->priority,
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'accession' => $item?->latestSample()?->accession_number,
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : null,
                'acknowledged_by' => $a->acknowledgedBy?->name,
                'acknowledged_at' => $a->acknowledged_at?->format('d/m H:i'),
                'ack_note' => $a->ack_note,
            ];
        };

        $with = [
            'orderItem.test:id,name,restricted',
            'orderItem.order:id,encounter_id,ordered_by,priority',
            'orderItem.order.encounter.visit:id,visit_number,patient_id',
            'orderItem.order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
            'orderItem.order.encounter.visit.patient.gender:id,name',
            'orderItem.order.encounter.doctorProfile:id,staff_id',
            'orderItem.order.encounter.doctorProfile.staff:id,user_id',
            'orderItem.samples:id,accession_number,collected_by,received_by',
            'orderItem.results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at',
            'acknowledgedBy:id,name',
        ];

        $open = LabCriticalAlert::query()
            ->whereNull('acknowledged_at')
            ->with($with)
            ->orderBy('raised_at')
            ->get()
            ->map($row)->all();

        // The acknowledged lane takes an optional ack window; no
        // dates = the latest few, unchanged. Open alerts are live
        // state — a range never filters them.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $acknowledged = LabCriticalAlert::query()
            ->whereNotNull('acknowledged_at')
            ->when($from, fn ($q) => $q->whereDate('acknowledged_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('acknowledged_at', '<=', $to))
            ->with($with)
            ->orderByDesc('acknowledged_at')
            ->limit($from || $to ? 200 : 20)
            ->get()
            ->map($row)->all();

        return Inertia::render('Laboratory/Alerts', [
            'open' => $open,
            'acknowledged' => $acknowledged,
            'stats' => [
                'open' => count($open),
                'oldest_min' => collect($open)->max('waiting_min') ?? 0,
                'ack_today' => LabCriticalAlert::query()->whereNotNull('acknowledged_at')
                    ->whereDate('acknowledged_at', now()->toDateString())->count(),
            ],
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** Close the alert — the note is the proof a human saw it (C-4). */
    public function acknowledge(LabCriticalAlert $alert, Request $request, LabAlertService $service): RedirectResponse
    {
        abort_unless(LabCriticalAlert::whereKey($alert->id)->exists(), 404);

        $data = $request->validate([
            'note' => ['required', 'string', 'max:300'],
        ]);

        try {
            $service->acknowledge($alert, $data['note'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Critical value acknowledged — the ward can be told.');
    }
}
