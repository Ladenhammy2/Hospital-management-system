<?php

namespace App\Http\Controllers;

use App\Models\ImagingOrderItem;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B7.1 — the radiology desk's worklist: study lines flowing
 *  ordered → scheduled → performed → reported → approved. Four
 *  working lanes (to-perform, booked, awaiting report, awaiting
 *  approval) plus today's approved for awareness; STAT lines float
 *  to the top of every lane, then oldest first.
 *  Consultation-originated `ordered` lines are already "booked" by
 *  the visit's appointment — the desk performs them directly (the
 *  walk-in lane is a separate page); `scheduled` rows keep the
 *  book/drop verbs for genuine slot management.
 *  The modality selector narrows by imaging modality — a UI filter,
 *  not an access rule: the S-9 modality dimension is documented
 *  stored-but-unenforced (same honesty as the lab section filter). */
class RadiologyWorklistController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'radiology', pageKey: 'B7.1',
            reason: 'Radiology worklist viewed');

        $modalityId = (int) $request->input('modality') ?: null;
        $from = $request->input('from');   // booked-lane slot date range (optional)
        $to = $request->input('to');

        $query = ImagingOrderItem::query()
            ->whereIn('status', ['ordered', 'scheduled', 'performed', 'reported', 'approved'])
            ->with([
                'order:id,encounter_id,ordered_by,ordered_at,status,priority,clinical_note,buyer_name,buyer_age,buyer_gender_id',
                'order.buyerGender:id,name',
                'order.orderedBy:id,name',
                'order.encounter:id,visit_id,doctor_profile_id',
                'order.encounter.doctorProfile:id,staff_id',
                'order.encounter.doctorProfile.staff:id,user_id',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'order.encounter.visit.patient.gender:id,name',
                'test:id,name,code,imaging_modality_id,body_region_id,uses_contrast,contrast_agent_id,duration_minutes',
                'test.modality:id,name,ionizing',
                'test.bodyRegion:id,name',
                'test.contrastAgent:id,name,default_dose',
                'diagnosis:id,diagnosis_code_id,other_diagnosis',
                'diagnosis.code:id,code,name',
                'scheduledBy:id,name', 'performedBy:id,name',
                'room:id,name,imaging_modality_id',
                'contrastChecklist.agent:id,name',
                'reports' => fn ($q) => $q->orderByDesc('version')
                    ->with('reportedBy:id,name'),
            ])
            ->when($modalityId, fn ($q) => $q->whereHas('test', fn ($t) => $t->where('imaging_modality_id', $modalityId)))
            ->when($from || $to, fn ($q) => $q->where(fn ($s) => $s->where('status', '!=', 'scheduled')
                ->orWhere(fn ($d) => $d
                    ->when($from, fn ($x) => $x->whereDate('scheduled_for', '>=', $from))
                    ->when($to, fn ($x) => $x->whereDate('scheduled_for', '<=', $to)))))
            ->get()
            ->sortBy(fn ($i) => ($i->order?->priority === 'stat' ? '0'
                : ($i->order?->priority === 'urgent' ? '1' : '2'))
                .$i->order?->ordered_at?->timestamp)
            ->values();

        // Pay-before-imaging — each order's bill in one lookup; a
        // patient-papered unpaid bill gates booking and performing
        // (B9, same rule as the lab collect gate).
        $bills = \App\Models\Invoice::where('source_type', 'imaging_order')
            ->whereIn('source_id', $query->pluck('imaging_order_id')->unique()->all())
            ->get()->keyBy('source_id');

        $row = function (ImagingOrderItem $i) use ($bills) {
            $o = $i->order;
            $p = $o?->encounter?->visit?->patient;
            $report = $i->currentReport();
            $bill = $bills[$o?->id] ?? null;
            $gated = $bill && $bill->status !== 'cancelled'
                && $bill->payer === 'patient' && $bill->status !== 'paid';

            return [
                'id' => $i->id,
                'status' => $i->status,
                'order_id' => $o?->id,
                'priority' => $o?->priority,
                'clinical_note' => $o?->clinical_note,
                'study' => $i->test?->name,
                'code' => $i->test?->code,
                'modality' => $i->test?->modality?->name,
                'modality_id' => $i->test?->imaging_modality_id,
                'region' => $i->test?->bodyRegion?->name,
                'side' => $i->side,
                'uses_contrast' => (bool) $i->test?->uses_contrast,
                'contrast_flag' => (bool) $i->contrast_flag,
                'pregnancy_flag' => (bool) $i->pregnancy_flag,
                'indication' => $i->diagnosis?->label(),
                'duration_min' => $i->test?->duration_minutes,
                // B7.6 — an anonymous walk-in has no file: the order's
                // captured buyer fields stand in (flagged `walkin`).
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : ($o?->buyer_name ? [
                    'name' => $o->buyer_name, 'mrn' => null,
                    'sex' => $o->buyerGender?->name,
                    'age' => $o->buyer_age !== null ? "{$o->buyer_age}y" : null,
                    'walkin' => true,
                ] : null),
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'ordered_by' => $o?->orderedBy?->name,
                'ordered_at' => $o?->ordered_at?->format('d/m H:i'),
                'waited_min' => max(0, (int) $o?->ordered_at?->diffInMinutes(now())),
                'payment_gate' => $gated ? [
                    'invoice' => $bill->invoice_number,
                    'status' => $bill->status,
                    'total' => (float) $bill->total,
                ] : null,
                'scheduled_for' => $i->scheduled_for?->format('d/m H:i'),
                'scheduled_by' => $i->scheduledBy?->name,
                'room' => $i->room?->name,
                'room_id' => $i->imaging_room_id,
                'checklist' => $i->test?->uses_contrast ? [
                    'allergy' => (bool) $i->contrastChecklist?->allergy_checked,
                    'renal' => (bool) $i->contrastChecklist?->renal_function_checked,
                    'consent' => (bool) $i->contrastChecklist?->consent_obtained,
                    'complete' => (bool) $i->contrastChecklist?->isComplete(),
                    'notes' => $i->contrastChecklist?->notes,
                    // A7.5 — the recorded agent + dose; the study's
                    // catalogue default prefills a fresh checklist.
                    'agent_id' => $i->contrastChecklist?->contrast_agent_id,
                    'agent' => $i->contrastChecklist?->agent?->name,
                    'dose' => $i->contrastChecklist?->dose,
                    'default_agent_id' => $i->test?->contrast_agent_id,
                    'default_agent' => $i->test?->contrastAgent?->name,
                    'default_dose' => $i->test?->contrastAgent?->default_dose,
                ] : null,
                'pacs_url' => $i->pacs_url,
                'pacs_study_uid' => $i->pacs_study_uid,
                'performed_by' => $i->performedBy?->name,
                'performed_at' => $i->performed_at?->format('d/m H:i'),
                'perform_note' => $i->perform_note,
                'report' => $report ? [
                    'id' => $report->id,
                    'version' => $report->version,
                    'status' => $report->status,
                    'reported_by' => $report->reportedBy?->name,
                    'reported_at' => $report->reported_at?->format('d/m H:i'),
                    'approved' => $report->isApproved(),
                    'rejected_reason' => $report->rejected_reason,
                ] : null,
            ];
        };

        $lanes = [
            'unscheduled' => $query->where('status', 'ordered')->map($row)->values()->all(),
            'booked' => $query->where('status', 'scheduled')->map($row)->values()->all(),
            'awaiting_report' => $query->where('status', 'performed')->map($row)->values()->all(),
            'awaiting_approval' => $query->where('status', 'reported')->map($row)->values()->all(),
            'approved_today' => $query->where('status', 'approved')
                ->filter(fn ($i) => $i->currentReport()?->approved_at?->isToday())
                ->map($row)->values()->all(),
        ];

        return Inertia::render('Radiology/Worklist', [
            'lanes' => $lanes,
            'stats' => [
                'unscheduled' => count($lanes['unscheduled']),
                'booked' => count($lanes['booked']),
                'awaiting_report' => count($lanes['awaiting_report']),
                'awaiting_approval' => count($lanes['awaiting_approval']),
                'approved_today' => count($lanes['approved_today']),
            ],
            'filters' => ['modality' => $modalityId, 'from' => $from, 'to' => $to],
            'modalityOptions' => \App\Models\ImagingModality::query()
                ->where('active', true)->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name']),
            // Phase-2 — the bookable rooms feed the schedule dialog.
            'roomOptions' => \App\Models\ImagingRoom::forBranch($request->user()->branch_id)
                ->where('active', true)->with('modality:id,name')
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'imaging_modality_id'])
                ->map(fn ($r) => [
                    'id' => $r->id, 'name' => $r->name,
                    'modality_id' => $r->imaging_modality_id,
                    'modality' => $r->modality?->name,
                ]),
            // A7.5 — the registered agents the checklist records.
            'agentOptions' => \App\Models\ContrastAgent::query()
                ->where('active', true)->forBranch($request->user()->branch_id)
                ->orderBy('name')->get(['id', 'name', 'agent_type', 'default_dose']),
        ]);
    }
}
