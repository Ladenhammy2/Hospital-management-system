<?php

namespace App\Http\Controllers;

use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\ImagingOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** B5.8 — imaging order entry: the study feed + requisition writes.
 *  The order list rides inside the B5.2 chart payload like labs. */
class ImagingOrderController extends Controller
{
    /** Study picker feed — active, this facility's, with modality +
     *  region + the contrast flag so the picker can pre-warn on
     *  iodinated studies for allergic patients. */
    public function searchTests(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        AuditLogger::record('view', null, module: 'consultations', pageKey: 'B5.8',
            reason: 'Imaging catalogue search: '.mb_substr($q, 0, 60));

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
            // The catalogue list price the imaging charge seeds from —
            // same flat-column contract as lab_tests.price (F-3).
            'price' => $t->price !== null ? (float) $t->price : null,
        ])->all());
    }

    public function store(Visit $visit, Request $request, ImagingOrderService $service): RedirectResponse
    {
        // Bindings resolve pre-tenant-context — re-verify (S-7).
        abort_unless(Visit::whereKey($visit->id)->exists(), 404);

        $company = $request->user()->company_id;
        $data = $request->validate([
            'priority' => ['required', Rule::in(ImagingOrder::PRIORITIES)],
            'clinical_note' => ['nullable', 'string', 'max:500'],
            'tests' => ['required', 'array', 'min:1', 'max:30'],
            'tests.*.imaging_test_id' => ['required', 'integer',
                Rule::exists('imaging_tests', 'id')->where('company_id', $company)->where('active', true)],
            'tests.*.side' => ['nullable', Rule::in(ImagingOrderItem::SIDES)],
            'tests.*.diagnosis_id' => ['nullable', 'integer',
                Rule::exists('diagnoses', 'id')->where('company_id', $company)],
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

        $flagged = $order->items->contains(fn ($i) => $i->contrast_flag || $i->pregnancy_flag);
        $stat = $order->priority === 'stat' ? ' — STAT, the radiology desk is alerted' : '';
        $warn = $flagged ? ' — safety flags stamped for the radiographer' : '';

        return back()->with('success', "Imaging order #{$order->id} sent ({$order->items->count()} study(s)){$stat}{$warn}.");
    }

    public function cancelItem(Visit $visit, ImagingOrderItem $item, Request $request, ImagingOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $item->order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelItem($item, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Study removed from the order.');
    }

    public function cancel(Visit $visit, ImagingOrder $order, Request $request, ImagingOrderService $service): RedirectResponse
    {
        $this->abortIfOffVisit($visit, $order);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $service->cancelOrder($order, $request->user(), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Imaging order cancelled — radiology will not schedule it.');
    }

    /** Parentage + tenant re-verify — bindings resolve
     *  pre-tenant-context (S-7/Z-1). */
    protected function abortIfOffVisit(Visit $visit, ?ImagingOrder $order): void
    {
        abort_unless(
            $order
            && $order->encounter?->visit_id === $visit->id
            && Visit::whereKey($visit->id)->exists()
            && ImagingOrder::whereKey($order->id)->exists(),
            404
        );
    }
}
