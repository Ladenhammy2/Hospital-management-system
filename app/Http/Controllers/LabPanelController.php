<?php

namespace App\Http\Controllers;

use App\Models\LabOrderItem;
use App\Models\LabSection;
use App\Models\LabTest;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A6.3 — test panels / profiles: a lab_test flagged `is_panel`
 *  orders a SET of component tests (Lipid Profile → TC + LDL + HDL +
 *  TG). Ordering expands the components into `lab_order_items` lines
 *  stamped `panel_test_id`; billing follows the A9.21 rule — the
 *  panel's `price` is the flat bundle tariff, a blank price bills
 *  each component at its own list price (= the sum).
 *  Panels never enter the plain catalogue editor (LabTestController
 *  excludes them): their form is the component map, not parameters/
 *  specimen — a panel is ordered, never collected or resulted. */
class LabPanelController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'A6.3',
            reason: 'Lab panels viewed');

        $rows = LabTest::withTrashed()
            ->where('is_panel', true)
            ->with(['section:id,name', 'components:id,name,code'])
            ->withCount([
                'orderItems as expanded_orders' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->orderBy('display_order')->orderBy('name')
            ->get()
            ->map(fn (LabTest $t) => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'section' => $t->section?->name,
                'lab_section_id' => $t->lab_section_id,
                'price' => $t->price !== null ? (float) $t->price : null,
                'description' => $t->description,
                'consent_required' => (bool) $t->consent_required,
                'restricted' => (bool) $t->restricted,
                'components' => $t->components
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'code' => $c->code])->all(),
                'expanded_orders' => LabOrderItem::where('panel_test_id', $t->id)->count(),
                'active' => (bool) $t->active,
                'deleted' => $t->trashed(),
            ]);

        return Inertia::render('Masters/LabPanels', [
            'rows' => $rows,
            'sectionOptions' => LabSection::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            // Components are plain tests — panels can't nest (the
            // expansion guard in LabOrderService refuses too).
            'componentOptions' => LabTest::query()->where('active', true)
                ->where('is_panel', false)
                ->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn ($t) => ['id' => $t->id, 'name' => "{$t->name} ({$t->code})"])->all(),
        ]);
    }

    protected function rules(Request $request, ?LabTest $panel = null): array
    {
        $cid = $request->user()->company_id;

        return [
            'name' => ['required', 'string', 'max:100',
                Rule::unique('lab_tests', 'name')->where('company_id', $cid)->ignore($panel?->id)],
            'lab_section_id' => ['nullable', 'integer',
                Rule::exists('lab_sections', 'id')->where('company_id', $cid)],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'description' => ['nullable', 'string', 'max:500'],
            'restricted' => ['boolean'],
            'consent_required' => ['boolean'],
            'component_ids' => ['required', 'array', 'min:2', 'max:50'],
            'component_ids.*' => ['integer', 'distinct',
                Rule::exists('lab_tests', 'id')
                    ->where('company_id', $cid)->where('active', true)->where('is_panel', false)],
        ];
    }

    protected function audited(LabTest $t): array
    {
        return [
            'code' => $t->code, 'name' => $t->name,
            'section' => $t->section?->name, 'price' => $t->price,
            'components' => $t->components->pluck('name')->all(),
            'active' => (bool) $t->active,
        ];
    }

    /** The panel keeps its own catalogue code — `PNL` distinguishes
     *  it at a glance in imports and on invoices. */
    protected function nextCode(): string
    {
        $n = LabTest::withTrashed()->where('is_panel', true)
            ->where('code', 'like', 'PNL%')->count();

        return 'PNL'.str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT);
    }

    protected function syncComponents(LabTest $panel, array $ids): void
    {
        $panel->components()->sync(
            collect($ids)->values()->mapWithKeys(fn ($id, $i) => [$id => ['display_order' => $i]])->all()
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        $panel = LabTest::create([
            'code' => $this->nextCode(),
            'name' => trim($data['name']),
            'lab_section_id' => $data['lab_section_id'] ?? null,
            'price' => $data['price'] ?? null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'restricted' => ! empty($data['restricted']),
            'consent_required' => ! empty($data['consent_required']),
            'is_panel' => true,
        ]);
        $this->syncComponents($panel, $data['component_ids']);

        AuditLogger::record('create', $panel, new: $this->audited($panel->fresh('components')),
            module: 'laboratory', pageKey: 'A6.3');

        return back()->with('success', "Panel “{$panel->name}” added — orders expand its ".count($data['component_ids']).' components.');
    }

    public function update(Request $request, LabTest $labPanel): RedirectResponse
    {
        abort_unless($labPanel->is_panel, 404);
        $data = $request->validate($this->rules($request, $labPanel));

        $old = $this->audited($labPanel->loadMissing('components'));
        $labPanel->forceFill([
            'name' => trim($data['name']),
            'lab_section_id' => $data['lab_section_id'] ?? null,
            'price' => $data['price'] ?? null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'restricted' => ! empty($data['restricted']),
            'consent_required' => ! empty($data['consent_required']),
        ])->save();
        $this->syncComponents($labPanel, $data['component_ids']);

        AuditLogger::record('update', $labPanel, old: $old,
            new: $this->audited($labPanel->fresh('components')),
            module: 'laboratory', pageKey: 'A6.3');

        return back()->with('success', "Panel “{$labPanel->name}” updated.");
    }

    public function status(LabTest $labPanel): RedirectResponse
    {
        abort_unless($labPanel->is_panel, 404);
        $labPanel->forceFill(['active' => ! $labPanel->active])->save();

        AuditLogger::record('update', $labPanel,
            old: ['active' => ! $labPanel->active], new: ['active' => $labPanel->active],
            module: 'laboratory', pageKey: 'A6.3',
            reason: $labPanel->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $labPanel->active ? 'Panel activated.' : 'Panel deactivated.');
    }

    /** D-7 — a panel that has expanded order lines is never deleted. */
    public function destroy(LabTest $labPanel): RedirectResponse
    {
        abort_unless($labPanel->is_panel, 404);
        if (LabOrderItem::where('panel_test_id', $labPanel->id)->exists()) {
            AuditLogger::record('denied', $labPanel, old: $this->audited($labPanel->loadMissing('components')),
                module: 'laboratory', pageKey: 'A6.3',
                reason: 'Delete refused — orders expanded from this panel');

            return back()->withErrors(['delete' => "“{$labPanel->name}” has ordered components — deactivate it instead."]);
        }

        $old = $this->audited($labPanel->loadMissing('components'));
        $labPanel->components()->detach();
        $labPanel->delete();

        AuditLogger::record('delete', $labPanel, old: $old,
            module: 'laboratory', pageKey: 'A6.3');

        return back()->with('success', "Panel “{$labPanel->name}” removed.");
    }
}
