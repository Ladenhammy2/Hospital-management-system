<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ProcedureOrder;
use App\Models\ProcedureOrderItem;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ProcedureOrderService;
use App\Services\ProcedureWalkInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.7 — the walk-in procedure desk: patients who arrive straight at
 *  the procedure room with no consult get their requisition here —
 *  the shell visit + encounter spin up behind the request, the bill
 *  posts with the order, and the item lands in the room worklist's
 *  to-schedule lane (still pay-gated, same as a consult order).
 *  Today's desk requests list below the form; a still-pending one can
 *  be voided (untouched bill cancels with it — F-3). */
class ProcedureWalkInController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'procedures', pageKey: 'B4.7',
            reason: 'Walk-in procedure desk viewed');

        $orders = ProcedureOrder::query()
            ->whereDate('ordered_at', now()->toDateString())
            ->whereHas('encounter', fn ($e) => $e->whereNull('doctor_profile_id')
                ->whereHas('visit', fn ($v) => $v->where('visit_type', 'walk_in')
                    ->where('status', 'completed'))) // shell visits close on creation — a live consult is never `completed`
            ->with([
                'orderedBy:id,name',
                'encounter.visit:id,visit_number,patient_id',
                'encounter.visit.patient:id,mrn,first_name,middle_name,last_name',
                'items.procedure:id,name,code,category,theatre_required,consent_required,price',
            ])
            ->orderByDesc('ordered_at')
            ->get();

        $bills = Invoice::where('source_type', 'procedure_order')
            ->whereIn('source_id', $orders->pluck('id')->all())
            ->get()->keyBy('source_id');

        $rows = $orders->map(fn (ProcedureOrder $o) => [
            'id' => $o->id,
            'status' => $o->status,
            'priority' => $o->priority,
            'clinical_note' => $o->clinical_note,
            'ordered_at' => $o->ordered_at?->format('d/m H:i'),
            'ordered_by' => $o->orderedBy?->name,
            'visit_number' => $o->encounter?->visit?->visit_number,
            'patient' => $o->encounter?->visit?->patient ? [
                'name' => $o->encounter->visit->patient->fullName(),
                'mrn' => $o->encounter->visit->patient->mrn,
            ] : ($o->buyer_name ? [
                'name' => $o->buyer_name, 'mrn' => null, 'walkin' => true,
            ] : null),
            'procedures' => $o->items->map(fn (ProcedureOrderItem $i) => [
                'id' => $i->id,
                'name' => $i->procedure?->name,
                'site' => $i->site,
                'anesthesia' => $i->anesthesia,
                'status' => $i->status,
                'theatre' => (bool) $i->procedure?->theatre_required,
                'consent_required' => (bool) $i->procedure?->consent_required,
                'price' => $i->procedure?->price !== null ? (float) $i->procedure->price : null,
            ])->all(),
            'bill' => ($b = $bills[$o->id] ?? null) ? [
                'invoice' => $b->invoice_number,
                'status' => $b->status,
                'total' => (float) $b->total,
            ] : null,
        ])->all();

        return Inertia::render('Procedures/WalkIn', [
            'orders' => $rows,
            'genders' => \App\Models\Gender::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->orderBy('name')->get(['id', 'name']),
            'anesthesiaOptions' => \App\Models\ProcedureOrderItem::ANESTHESIA,
        ]);
    }

    /** Patient picker feed — this facility's register only; flags a
     *  patient already holding an open visit so the desk sees the
     *  block before submitting. */
    public function searchPatients(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = strlen($q) >= 2
            ? Patient::query()
                ->where('branch_id', $request->user()->branch_id)
                ->whereNull('merged_into_id')
                ->where(fn ($w) => $w
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%"))
                ->orderByDesc('registered_at')
                ->limit(10)
                ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone'])
            : collect();

        $open = Visit::withoutGlobalScopes()
            ->whereIn('open_key', $rows->pluck('id')->all())
            ->pluck('open_key')
            ->map(fn ($k) => (int) $k)
            ->all();

        AuditLogger::record('view', null, module: 'procedures', pageKey: 'B4.7',
            reason: 'Walk-in patient search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows->map(fn (Patient $p) => [
            'id' => $p->id,
            'mrn' => $p->mrn,
            'first_name' => $p->first_name,
            'last_name' => $p->last_name,
            'name' => $p->fullName(),
            'date_of_birth' => $p->dob?->toDateString(),
            'phone' => $p->phone,
            'has_open_visit' => in_array($p->id, $open, true),
        ])->all()]);
    }

    /** Procedure picker feed — the same catalogue shape B5.9 ships the
     *  consult composer, audited under the desk key. */
    public function searchProcedures(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'procedures', pageKey: 'B4.7',
            reason: 'Walk-in procedure search: '.mb_substr($q, 0, 60));

        $rows = Procedure::query()
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('category', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'code', 'category', 'theatre_required',
                'consent_required', 'duration_minutes', 'price']);

        return response()->json($rows->map(fn (Procedure $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'category' => $t->category,
            'theatre_required' => (bool) $t->theatre_required,
            'consent_required' => (bool) $t->consent_required,
            'duration' => $t->duration_minutes,
            'price' => $t->price !== null ? (float) $t->price : null,
        ])->all());
    }

    public function store(Request $request, ProcedureWalkInService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $branch = $request->user()->branch_id;
        $data = $request->validate([
            'buyer_type' => ['required', Rule::in(['patient', 'walkin'])],
            'patient_id' => ['required_if:buyer_type,patient', 'nullable', 'integer',
                Rule::exists('patients', 'id')
                    ->where('company_id', $company)
                    ->where('branch_id', $branch)
                    ->whereNull('merged_into_id')
                    ->whereNull('deleted_at')],
            'buyer_first_name' => ['required_if:buyer_type,walkin', 'nullable', 'string', 'max:60'],
            'buyer_middle_name' => ['nullable', 'string', 'max:60'],
            'buyer_last_name' => ['required_if:buyer_type,walkin', 'nullable', 'string', 'max:60'],
            'buyer_age' => ['nullable', 'integer', 'min:0', 'max:150'],
            'buyer_gender_id' => ['required_if:buyer_type,walkin', 'nullable', 'integer',
                Rule::exists('genders', 'id')->where('company_id', $company)],
            'priority' => ['required', Rule::in(ProcedureOrder::PRIORITIES)],
            'clinical_note' => ['nullable', 'string', 'max:500'],
            'procedures' => ['required', 'array', 'min:1', 'max:30'],
            'procedures.*.procedure_id' => ['required', 'integer',
                Rule::exists('procedures', 'id')->where('company_id', $company)->where('active', true)],
            'procedures.*.site' => ['nullable', 'string', 'max:100'],
            'procedures.*.anesthesia' => ['nullable', Rule::in(ProcedureOrderItem::ANESTHESIA)],
        ]);

        $patient = $data['buyer_type'] === 'patient' ? Patient::findOrFail($data['patient_id']) : null;
        $buyer = $data['buyer_type'] === 'walkin' ? [
            'first_name' => $data['buyer_first_name'],
            'middle_name' => $data['buyer_middle_name'] ?? null,
            'last_name' => $data['buyer_last_name'],
            'age' => $data['buyer_age'] ?? null,
            'gender_id' => $data['buyer_gender_id'],
        ] : [];

        try {
            $order = $service->createRequest($patient, $buyer, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $flagged = $order->items->contains(fn ($i) => $i->procedure?->theatre_required
            || $i->procedure?->consent_required);
        $warn = $flagged ? ' — theatre/consent flags stamped for the room' : '';
        $who = $patient ? 'the patient' : 'the buyer';

        return back()->with('success',
            "Walk-in procedure order #{$order->id} created ({$order->items->count()} procedure(s))"
            ." — {$who} settles the bill at Payments before the room runs it{$warn}.");
    }

    /** Void a still-pending desk request — the encounter-shell check
     *  is consult-side finality, not the desk's (`false`); the
     *  untouched bill cancels with the order, a paid/claimed one
     *  stays for the money path. */
    public function cancel(ProcedureOrder $order, Request $request, ProcedureOrderService $service, ProcedureWalkInService $walkIn): RedirectResponse
    {
        abort_unless(ProcedureOrder::whereKey($order->id)->exists()
            && $walkIn->isDeskRequest($order), 404);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelOrder($order, $request->user(), $data['reason'] ?? null,
                'B4.7', 'procedures', requireOpenEncounter: false);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Walk-in procedure order #{$order->id} cancelled.");
    }
}
