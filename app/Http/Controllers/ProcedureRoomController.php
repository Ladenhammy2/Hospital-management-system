<?php

namespace App\Http\Controllers;

use App\Models\ProcedureOrderItem;
use App\Models\Room;
use App\Services\AuditLogger;
use App\Services\ProcedureRoomService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.6 — the procedure room's worklist and desk verbs: order lines
 *  flowing ordered → scheduled → in_progress → done. Three working
 *  lanes (unscheduled, booked, in-progress) plus today's done for
 *  awareness; STAT lines float to the top of every lane, then oldest
 *  first. Consultation-originated `ordered` lines can start directly
 *  (an unbooked start stamps an implicit slot — same as the imaging
 *  desk's unbooked perform); `scheduled` rows keep book/drop verbs
 *  for genuine slot management.
 *  Pay-before-room (B5.9↔B9): a patient-papered unpaid bill gates
 *  schedule AND start — sponsor-papered settles by claim; the row
 *  carries the AWAITING PAYMENT chip while it holds.
 *  Bindings resolve pre-tenant-context — re-verified on every verb
 *  (S-7/Z-1). */
class ProcedureRoomController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'procedures', pageKey: 'B4.6',
            reason: 'Procedure room worklist viewed');

        $roomId = (int) $request->input('room') ?: null;
        $from = $request->input('from');   // booked-lane slot date range (optional)
        $to = $request->input('to');

        $query = ProcedureOrderItem::query()
            ->whereIn('status', ['ordered', 'scheduled', 'in_progress', 'done', 'documented', 'approved'])
            ->with([
                'order:id,encounter_id,ordered_by,ordered_at,status,priority,requested_for,clinical_note,buyer_name,buyer_age,buyer_gender_id',
                'order.orderedBy:id,name',
                'order.buyerGender:id,name',
                'order.encounter:id,visit_id',
                'order.encounter.visit:id,visit_number,patient_id',
                'order.encounter.visit.patient:id,mrn,first_name,middle_name,last_name,dob,gender_id',
                'order.encounter.visit.patient.gender:id,name',
                'procedure:id,name,code,category,theatre_required,consent_required,duration_minutes',
                'procedure.consumables' => fn ($q) => $q->where('active', true)
                    ->orderBy('sort_order')->orderBy('id')
                    ->with('drug:id,name,strength,dosage_form_id'),
                'diagnosis:id,diagnosis_code_id,other_diagnosis',
                'diagnosis.code:id,code,name',
                'scheduledBy:id,name', 'startedBy:id,name', 'performedBy:id,name', 'consentBy:id,name',
                'room:id,name,room_type',
                'records:id,procedure_order_item_id,doc_type,version,status,approved_at',
                'usages:id,procedure_order_item_id,drug_id,qty_used,stock_short',
                'usages.drug:id,name,strength,dosage_form_id',
                'consentDocuments:id,procedure_order_item_id',
            ])
            ->when($roomId, fn ($q) => $q->where('room_id', $roomId))
            ->when($from || $to, fn ($q) => $q->where(fn ($s) => $s->where('status', '!=', 'scheduled')
                ->orWhere(fn ($d) => $d
                    ->when($from, fn ($x) => $x->whereDate('scheduled_for', '>=', $from))
                    ->when($to, fn ($x) => $x->whereDate('scheduled_for', '<=', $to)))))
            ->get()
            ->sortBy(fn ($i) => ($i->order?->priority === 'stat' ? '0'
                : ($i->order?->priority === 'urgent' ? '1' : '2'))
                .$i->order?->ordered_at?->timestamp)
            ->values();

        // Pay-before-room — each order's bill in one lookup; a
        // patient-papered unpaid bill gates booking and starting
        // (B9, same rule as the imaging desk's).
        $bills = \App\Models\Invoice::where('source_type', 'procedure_order')
            ->whereIn('source_id', $query->pluck('procedure_order_id')->unique()->all())
            ->get()->keyBy('source_id');

        $row = function (ProcedureOrderItem $i) use ($bills) {
            $o = $i->order;
            $p = $o?->encounter?->visit?->patient;
            $bill = $bills[$o?->id] ?? null;
            $gated = $bill && $bill->status !== 'cancelled'
                && $bill->payer === 'patient' && $bill->status !== 'paid';

            return [
                'id' => $i->id,
                'status' => $i->status,
                'order_id' => $o?->id,
                'priority' => $o?->priority,
                'requested_for' => $o?->requested_for?->toDateString(),
                'overdue' => (bool) ($o?->requested_for?->isPast() && in_array($i->status, ['ordered', 'scheduled'], true)),
                'clinical_note' => $o?->clinical_note,
                'procedure' => $i->procedure?->name,
                'code' => $i->procedure?->code,
                'category' => $i->procedure?->category,
                'theatre' => (bool) $i->procedure?->theatre_required,
                'consent_required' => (bool) $i->procedure?->consent_required,
                'consent_obtained' => (bool) $i->consent_obtained,
                'consent_note' => $i->consent_note,
                'consent_by' => $i->consentBy?->name,
                'consent_docs' => $i->consentDocuments->count(),
                'site' => $i->site,
                'anesthesia' => $i->anesthesia,
                'indication' => $i->diagnosis?->label(),
                'duration_min' => $i->procedure?->duration_minutes,
                // C-1 — every procedure action identifies the patient:
                // name, age, sex, MRN ride the row.
                'patient' => $p ? [
                    'name' => $p->fullName(), 'mrn' => $p->mrn,
                    'sex' => $p->gender?->name, 'age' => $p->ageLabel(),
                ] : ($o?->buyer_name ? [
                    // B4.7 — no patients row; the captured buyer
                    // fields stand in (flagged `walkin`).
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
                'room_id' => $i->room_id,
                'started_by' => $i->startedBy?->name,
                'started_at' => $i->started_at?->format('d/m H:i'),
                'performed_by' => $i->performedBy?->name,
                'performed_at' => $i->performed_at?->format('d/m H:i'),
                'perform_note' => $i->perform_note,
                // B4.8 — the current op-note record (latest version);
                // the row uses it for Record / Print actions.
                'record' => ($r = $i->records->where('doc_type', 'op_note')->sortByDesc('version')->first())
                    ? ['id' => $r->id, 'status' => $r->status, 'approved' => (bool) $r->approved_at]
                    : null,
                // B4.10 — kit prefill for the complete dialog + the
                // posted usage receipt (short rows flag a badge).
                'kit' => $i->procedure?->consumables->map(fn ($c) => [
                    'drug_id' => $c->drug_id,
                    'drug' => $c->drug?->label(),
                    'default_qty' => (float) $c->default_qty,
                    'unit' => $c->unit_label,
                    'required' => (bool) $c->required,
                ])->all() ?? [],
                'usages' => $i->usages->map(fn ($u) => [
                    'drug_id' => $u->drug_id,
                    'drug' => $u->drug?->label(),
                    'qty_used' => (float) $u->qty_used,
                    'stock_short' => (bool) $u->stock_short,
                ])->all(),
            ];
        };

        $lanes = [
            'unscheduled' => $query->where('status', 'ordered')->map($row)->values()->all(),
            'booked' => $query->where('status', 'scheduled')->map($row)->values()->all(),
            'in_progress' => $query->where('status', 'in_progress')->map($row)->values()->all(),
            // B4.8 — submitted records awaiting the second signature.
            'awaiting_signoff' => $query->where('status', 'documented')->map($row)->values()->all(),
            // Done today — clinically finished lines (done = performed
            // and closed; approved = every required document signed).
            'done_today' => $query->whereIn('status', ['done', 'approved'])
                ->filter(fn ($i) => $i->performed_at?->isToday())
                ->map($row)->values()->all(),
        ];

        return Inertia::render('Procedures/Worklist', [
            'lanes' => $lanes,
            'stats' => [
                'unscheduled' => count($lanes['unscheduled']),
                'booked' => count($lanes['booked']),
                'in_progress' => count($lanes['in_progress']),
                'awaiting_signoff' => count($lanes['awaiting_signoff']),
                'done_today' => count($lanes['done_today']),
            ],
            // B4.10 — the ad-hoc line picker on the complete dialog.
            'consumableOptions' => \App\Models\Drug::forBranch($request->user()->branch_id)
                ->where('is_consumable', true)->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id'])
                ->map(fn ($d) => ['value' => $d->id, 'label' => $d->label()])->all(),
            'filters' => ['room' => $roomId, 'from' => $from, 'to' => $to],
            // A2.4 rooms — the desk books procedure/treatment rooms;
            // theatre cases also take theatre rooms (the picker
            // filters per item — same rule as the service's).
            'roomOptions' => Room::query()->where('active', true)
                ->whereIn('room_type', ['procedure', 'treatment', 'theatre'])
                ->forBranch($request->user()->branch_id)
                ->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'room_type']),
        ]);
    }

    /** Book (or re-book) the line's slot, optionally on a room. */
    public function schedule(ProcedureOrderItem $item, Request $request, ProcedureRoomService $service): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'scheduled_for' => ['required', 'string', 'max:60'],
            'room_id' => ['nullable', 'integer',
                Rule::exists('rooms', 'id')->where('company_id', $request->user()->company_id)],
            'consent_obtained' => ['boolean'],
            'consent_note' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $service->schedule($item, $data['scheduled_for'], $request->user(),
                isset($data['room_id']) ? (int) $data['room_id'] : null, $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Slot booked for {$item->procedure?->name}.");
    }

    /** Drop a booked slot — back to the unscheduled lane. */
    public function unschedule(ProcedureOrderItem $item, Request $request, ProcedureRoomService $service): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->unschedule($item, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Slot dropped — the procedure is back on the unscheduled lane.');
    }

    /** Take the patient in — booked line or straight off the order. */
    public function start(ProcedureOrderItem $item, Request $request, ProcedureRoomService $service): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'consent_obtained' => ['boolean'],
            'consent_note' => ['nullable', 'string', 'max:300'],
        ]);

        try {
            $service->start($item, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Started {$item->procedure?->name}.");
    }

    /** Finish — stamp the performer + the outcome note; B4.10 materials
     *  lines deduct consumables in the same tx (usage legs, FEFO). */
    public function complete(ProcedureOrderItem $item, Request $request, ProcedureRoomService $service): RedirectResponse
    {
        abort_unless(ProcedureOrderItem::whereKey($item->id)->exists(), 404);
        $data = $request->validate([
            'perform_note' => ['nullable', 'string', 'max:500'],
            'materials' => ['nullable', 'array', 'max:30'],
            'materials.*.drug_id' => ['required', 'integer'],
            'materials.*.qty_used' => ['required', 'numeric', 'min:0', 'max:99999'],
            'materials.*.batch_id' => ['nullable', 'integer'],
            'materials.*.pick_reason' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $service->complete($item, $data['perform_note'] ?? null, $request->user(),
                materials: $data['materials'] ?? []);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Completed {$item->procedure?->name} — the outcome is on the chart.");
    }
}
