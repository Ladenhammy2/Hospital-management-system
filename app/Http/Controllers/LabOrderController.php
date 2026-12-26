<?php

namespace App\Http\Controllers;

use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\LabOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B5.7 — lab order entry: the test feed + requisition writes. The
 *  order list rides inside the B5.2 chart payload like prescriptions. */
class LabOrderController extends Controller
{
    /** Test picker feed — active, this facility's, with section +
     *  specimen so the order preview shows where it routes and what
     *  phlebotomy draws. */
    public function searchTests(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.7',
            reason: 'Lab catalogue search: '.mb_substr($q, 0, 60));

        $rows = LabTest::query()
            ->where('active', true)
            ->forBranch($request->user()->branch_id)
            ->where(fn ($s) => $s->where('name', 'like', "%{$q}%")
                ->orWhere('code', 'like', "%{$q}%")
                ->orWhere('description', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit(15)
            ->with(['section:id,name', 'specimenType:id,name', 'components:id'])
            ->get(['id', 'name', 'code', 'lab_section_id', 'specimen_type_id', 'fasting_required', 'restricted', 'consent_required', 'is_panel', 'price']);

        return response()->json($rows->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'code' => $t->code,
            'section' => $t->section?->name,
            'specimen' => $t->specimenType?->name,
            'fasting' => $t->fasting_required,
            'restricted' => (bool) $t->restricted,
            'consent_required' => (bool) $t->consent_required,
            // A6.3 — the picker hints a profile expands at order time.
            'is_panel' => (bool) $t->is_panel,
            'components' => $t->is_panel ? $t->components->count() : 0,
            // The list price the F-3 charge seeds from — shown in the
            // composer like the Rx picker's A8.24 preview.
            'price' => $t->price !== null ? (float) $t->price : null,
        ])->all());
    }

    public function store(Visit $visit, Request $request, LabOrderService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $company = $request->user()->company_id;
        $data = $request->validate([
            'priority' => ['required', Rule::in(LabOrder::PRIORITIES)],
            'clinical_note' => ['nullable', 'string', 'max:500'],
            'tests' => ['required', 'array', 'min:1', 'max:30'],
            'tests.*.lab_test_id' => ['required', 'integer',
                Rule::exists('lab_tests', 'id')->where('company_id', $company)->where('active', true)],
            'tests.*.diagnosis_id' => ['nullable', 'integer',
                Rule::exists('diagnoses', 'id')->where('company_id', $company)],
            'tests.*.consent_obtained' => ['nullable', 'boolean'],
            'tests.*.consent_note' => ['nullable', 'string', 'max:300'],
        ]);

        $encounter = $visit->currentEncounter();
        if (! $encounter?->isOpen()) {
            return back()->withErrors(['tests' => 'No open encounter — start the consultation first.']);
        }

        try {
            $order = $service->create($encounter, $request->user(), $data);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $stat = $order->priority === 'stat' ? ' — STAT, the bench is alerted' : '';

        return back()->with('success', "Lab order #{$order->id} sent ({$order->items->count()} test(s)){$stat}.");
    }

    public function cancelItem(Visit $visit, LabOrderItem $item, Request $request, LabOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $item->order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelItem($item, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Test removed from the order.');
    }

    public function cancel(Visit $visit, LabOrder $order, Request $request, LabOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelOrder($order, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Lab order cancelled — the lab will not process it.');
    }

    /** Parentage + tenant re-verify — bindings resolve
     *  pre-tenant-context (S-7/Z-1). */
    protected function abortIfOffVisit(Visit $visit, ?LabOrder $order): void
    {
        abort_unless(
            $order
            && $order->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && LabOrder::whereKey($order->id)->exists(),
            404
        );
    }
}
