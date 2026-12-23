<?php

namespace App\Http\Controllers;

use App\Models\CollectionMethod;
use App\Models\Invoice;
use App\Models\LabOrder;
use App\Models\LabSample;
use App\Models\LabSection;
use App\Models\RejectionReason;
use App\Models\SpecimenContainer;
use App\Services\AuditLogger;
use App\Support\RestrictedLab;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B6.1 — the lab's worklist: what the bench sees. Three lanes —
 *  orders waiting for their draw (the collect dialog groups an
 *  order's pending items by specimen type: one tube per type),
 *  the physical samples in flight (accession, tube, who drew it,
 *  receive/reject actions), and items already in the pipeline
 *  (received → resulted → waiting on B6.5/B6.6).
 *  The section selector narrows by lab section — a UI filter, not
 *  an access rule: S-3's Section dimension is documented
 *  stored-but-unenforced, same honesty as the worklist Mine/All. */
class LabWorklistController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.1',
            reason: 'Lab worklist viewed');

        $user = $request->user();
        $sectionId = (int) $request->input('section') ?: null;
        $sectionFilter = fn ($q) => $q->when($sectionId, fn ($s) => $s
            ->whereHas('test', fn ($t) => $t->where('lab_section_id', $sectionId)));

        // Lane 1 — open orders with items still waiting for a draw,
        // oldest first; stat requisitions float to the top.
        $orders = LabOrder::query()
            ->whereIn('status', ['ordered', 'in_progress'])
            ->whereHas('items', fn ($q) => $sectionFilter($q->where('status', 'ordered')))
            ->with([
                'items' => fn ($q) => $sectionFilter($q->where('status', 'ordered'))
                    ->with('test:id,name,code,lab_section_id,specimen_type_id,default_container_id,turnaround_hours,fasting_required,restricted',
                        'test.section:id,name', 'test.specimenType:id,name', 'test.defaultContainer:id,name,colour'),
                'encounter.visit:id,visit_number,patient_id',
                'encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'encounter.visit.patient.gender:id,name',
                'orderedBy:id,name',
                'encounter.doctorProfile:id,staff_id',
                'encounter.doctorProfile.staff:id,user_id',
            ])
            ->get()
            ->sortBy(fn ($o) => ($o->priority === 'stat' ? '0' : ($o->priority === 'urgent' ? '1' : '2'))
                .$o->ordered_at?->timestamp)
            ->values();

        // Pay-before-collect — the order's bill in one lookup; a
        // patient-papered unpaid bill gates every draw (B9, same
        // rule as the meds bill before dispensing).
        $bills = Invoice::where('source_type', 'lab_order')
            ->whereIn('source_id', $orders->pluck('id')->all())
            ->get()->keyBy('source_id');

        $orderRows = $orders->map(function (LabOrder $o) use ($user, $bills) {
            $p = $o->encounter?->visit?->patient;
            $bill = $bills[$o->id] ?? null;
            $gated = $bill && $bill->status !== 'cancelled'
                && $bill->payer === 'patient' && $bill->status !== 'paid';

            return [
                'id' => $o->id,
                'priority' => $o->priority,
                'ordered_at' => $o->ordered_at?->format('d/m H:i'),
                'waited_min' => max(0, (int) $o->ordered_at?->diffInMinutes(now())),
                'clinical_note' => $o->clinical_note,
                'visit_number' => $o->encounter?->visit?->visit_number,
                'doctor' => $o->orderedBy?->name,
                'payment_gate' => $gated ? [
                    'invoice' => $bill->invoice_number,
                    'status' => $bill->status,
                    'total' => (float) $bill->total,
                ] : null,
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : null,
                // One tube per specimen type — the collect dialog
                // checks one group at a time.
                'specimen_groups' => $o->items->groupBy(fn ($i) => $i->test?->specimen_type_id ?? 0)
                    ->map(fn ($group) => [
                        'specimen' => $group->first()->test?->specimenType?->name ?? 'No specimen set',
                        'container_id' => $group->first()->test?->default_container_id,
                        'container' => $group->first()->test?->defaultContainer?->name,
                        'items' => $group->map(fn ($i) => [
                            'id' => $i->id,
                            // S-9 — masked server-side; the name never
                            // leaves the server without B6.R + a care
                            // relationship to this line.
                            'test' => RestrictedLab::testName($i->test, $user, $i->setRelation('order', $o)),
                            'restricted' => (bool) $i->test?->restricted,
                            'section' => $i->test?->section?->name,
                            'fasting' => (bool) $i->test?->fasting_required,
                            'tat_hours' => $i->test?->turnaround_hours,
                            'overdue' => $i->test?->turnaround_hours !== null
                                && $o->ordered_at?->copy()->addHours($i->test->turnaround_hours)->isPast(),
                        ])->values()->all(),
                    ])->values()->all(),
            ];
        })->all();

        // Lane 2 — the physical tubes: what's drawn or already at the
        // bench, plus today's rejects for awareness.
        $sampleRow = function (LabSample $s) use ($user) {
            $o = $s->order;
            $p = $o?->encounter?->visit?->patient;

            return [
                'id' => $s->id,
                'accession_number' => $s->accession_number,
                'status' => $s->status,
                'specimen' => $s->specimenType?->name,
                'container' => $s->container?->name,
                'container_colour' => $s->container?->colour,
                'method' => $s->collectionMethod?->name,
                'collected_by' => $s->collectedBy?->name,
                'collected_at' => $s->collected_at?->format('d/m H:i'),
                'received_by' => $s->receivedBy?->name,
                'received_at' => $s->received_at?->format('d/m H:i'),
                'tests' => $s->items->map(fn ($i) => RestrictedLab::testName(
                    $i->test, $user, $i->setRelation('order', $o)))
                    ->filter()->values()->all(),
                'visit_number' => $o?->encounter?->visit?->visit_number,
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : null,
                'rejected_by' => $s->rejectedBy?->name,
                'rejected_at' => $s->rejected_at?->format('d/m H:i'),
                'rejection_reason' => $s->rejectionReason?->name,
                'rejection_note' => $s->rejection_note,
            ];
        };

        $bench = LabSample::query()
            ->whereIn('status', ['collected', 'received'])
            // A tube leaves the bench once every covered item is
            // resulted/verified/cancelled — downstream steps (validation,
            // release) live on the B6.5/B6.7 queues, not the bench.
            ->whereHas('items', fn ($q) => $q->whereIn('status', ['ordered', 'collected', 'received']))
            ->with(['items.test:id,name,restricted', 'specimenType:id,name', 'container:id,name,colour',
                'collectionMethod:id,name', 'collectedBy:id,name', 'receivedBy:id,name',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'order.encounter.visit.patient.gender:id,name',
                'order.encounter.doctorProfile:id,staff_id',
                'order.encounter.doctorProfile.staff:id,user_id',
                'items.results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at'])
            ->orderByRaw("CASE status WHEN 'collected' THEN 0 ELSE 1 END")
            ->orderBy('collected_at')
            ->get()
            ->map($sampleRow)->all();

        // The rejects lane defaults to today; a picked range widens
        // it. The order backlog and the bench are live lanes — a
        // range never filters them.
        $from = $request->date('from')?->toDateString() ?? now()->toDateString();
        $to = $request->date('to')?->toDateString() ?? $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rejectedToday = LabSample::query()
            ->where('status', 'rejected')
            ->whereDate('rejected_at', '>=', $from)
            ->whereDate('rejected_at', '<=', $to)
            ->with(['items.test:id,name,restricted', 'specimenType:id,name', 'container:id,name,colour',
                'collectionMethod:id,name', 'collectedBy:id,name', 'rejectedBy:id,name',
                'rejectionReason:id,name',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'order.encounter.visit.patient.gender:id,name',
                'order.encounter.doctorProfile:id,staff_id',
                'order.encounter.doctorProfile.staff:id,user_id',
                'items.results:id,lab_order_item_id,status,entered_by,validated_by,released_by,released_at'])
            ->orderByDesc('rejected_at')
            ->get()
            ->map($sampleRow)->all();

        return Inertia::render('Laboratory/Worklist', [
            'orders' => $orderRows,
            'bench' => $bench,
            'rejectedToday' => $rejectedToday,
            'stats' => [
                'to_collect' => $orders->sum(fn ($o) => $o->items->count()),
                'drawn' => collect($bench)->where('status', 'collected')->count(),
                'received' => collect($bench)->where('status', 'received')->count(),
                'rejected' => count($rejectedToday),
            ],
            'section' => $sectionId,
            'filters' => ['from' => $from, 'to' => $to],
            'sectionOptions' => LabSection::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'methodOptions' => CollectionMethod::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'containerOptions' => SpecimenContainer::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'colour']),
            'rejectionReasonOptions' => RejectionReason::query()->where('active', true)->orderBy('display_order')->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
