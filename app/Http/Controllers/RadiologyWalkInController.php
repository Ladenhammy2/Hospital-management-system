<?php

namespace App\Http\Controllers;

use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ImagingOrderService;
use App\Services\RadiologyWalkInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B7.6 — the walk-in imaging desk: patients who arrive straight at
 *  radiology with no appointment get their requisition here — the
 *  shell visit + encounter spin up behind the request, the bill posts
 *  with the order, and the study lands in the worklist's to-perform
 *  lane (still pay-gated, same as a consult order). Today's desk
 *  requests list below the form; a still-pending one can be voided
 *  (untouched bill cancels with it — F-3). */
class RadiologyWalkInController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'radiology', pageKey: 'B7.6',
            reason: 'Walk-in imaging desk viewed');

        $orders = ImagingOrder::query()
            ->whereDate('ordered_at', now()->toDateString())
            ->whereHas('encounter', fn ($e) => $e->whereNull('doctor_profile_id')
                ->whereHas('visit', fn ($v) => $v->where('visit_type', 'walk_in')
                    ->where('status', 'completed'))) // shell visits close on creation — a live consult is never `completed`
            ->with([
                'orderedBy:id,name',
                'encounter.visit:id,visit_number,patient_id',
                'encounter.visit.patient:id,mrn,first_name,middle_name,last_name',
                'items.test:id,name,price',
            ])
            ->orderByDesc('ordered_at')
            ->get();

        $bills = Invoice::where('source_type', 'imaging_order')
            ->whereIn('source_id', $orders->pluck('id')->all())
            ->get()->keyBy('source_id');

        $rows = $orders->map(fn (ImagingOrder $o) => [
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
            'studies' => $o->items->map(fn (ImagingOrderItem $i) => [
                'id' => $i->id,
                'name' => $i->test?->name,
                'side' => $i->side,
                'status' => $i->status,
                'price' => $i->test?->price !== null ? (float) $i->test->price : null,
            ])->all(),
            'bill' => ($b = $bills[$o->id] ?? null) ? [
                'invoice' => $b->invoice_number,
                'status' => $b->status,
                'total' => (float) $b->total,
            ] : null,
        ])->all();

        return Inertia::render('Radiology/WalkIn', [
            'orders' => $rows,
            'genders' => \App\Models\Gender::query()->where('active', true)
                ->forBranch($request->user()->branch_id)
                ->orderBy('name')->get(['id', 'name']),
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

        AuditLogger::record('view', null, module: 'radiology', pageKey: 'B7.6',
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

    /** Study picker feed — the same catalogue shape B5.8 ships the
     *  consult composer, audited under the desk key. */
    public function searchTests(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'radiology', pageKey: 'B7.6',
            reason: 'Walk-in study search: '.mb_substr($q, 0, 60));

        $rows = ImagingTest::query()
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->with(['modality:id,name,ionizing', 'bodyRegion:id,name'])
            ->get(['id', 'name', 'code', 'imaging_modality_id', 'body_region_id',
                'uses_contrast', 'duration_minutes', 'price']);

        return response()->json($rows->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'modality' => $t->modality?->name,
            'ionizing' => (bool) $t->modality?->ionizing,
            'region' => $t->bodyRegion?->name,
            'uses_contrast' => $t->uses_contrast,
            'duration' => $t->duration_minutes,
            'price' => $t->price !== null ? (float) $t->price : null,
        ])->all());
    }

    public function store(Request $request, RadiologyWalkInService $service): RedirectResponse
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
            'priority' => ['required', Rule::in(ImagingOrder::PRIORITIES)],
            'clinical_note' => ['nullable', 'string', 'max:500'],
            'tests' => ['required', 'array', 'min:1', 'max:30'],
            'tests.*.imaging_test_id' => ['required', 'integer',
                Rule::exists('imaging_tests', 'id')->where('company_id', $company)->where('active', true)],
            'tests.*.side' => ['nullable', Rule::in(ImagingOrderItem::SIDES)],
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

        $flagged = $order->items->contains(fn ($i) => $i->contrast_flag || $i->pregnancy_flag);
        $warn = $flagged ? ' — safety flags stamped for the radiographer' : '';
        $who = $patient ? 'the patient' : 'the buyer';

        return back()->with('success',
            "Walk-in imaging order #{$order->id} created ({$order->items->count()} study(s))"
            ." — {$who} settles the bill at Payments before the study runs{$warn}.");
    }

    /** Void a still-pending desk request — the encounter-shell check
     *  is consult-side finality, not the desk's (`false`); the
     *  untouched bill cancels with the order, a paid/claimed one
     *  stays for the money path. */
    public function cancel(ImagingOrder $order, Request $request, ImagingOrderService $service, RadiologyWalkInService $walkIn): RedirectResponse
    {
        abort_unless(ImagingOrder::whereKey($order->id)->exists()
            && $walkIn->isDeskRequest($order), 404);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelOrder($order, $request->user(), $data['reason'] ?? null,
                'B7.6', 'radiology', requireOpenEncounter: false);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Walk-in imaging order #{$order->id} cancelled.");
    }
}
