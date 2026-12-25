<?php

namespace App\Http\Controllers;

use App\Models\Drug;
use App\Models\DrugUomConversion;
use App\Models\UnitOfMeasure;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.12 — drug UoM conversions: pack/outer units mapped onto each
 *  drug's `base_uom_id` stock-keeping unit (1 box = 30 tabs).
 *  `units_of_measure` itself stays on the shared A6.6 master — this
 *  page administers only the drug↔pack factor rows. Stock-ops math
 *  resolves through `Drug::toBaseQty`. */
class DrugUomConversionController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'pharmacy', pageKey: 'A8.12',
            reason: 'UoM conversions viewed');

        $rows = DrugUomConversion::query()
            ->with(['drug:id,name,strength,base_uom_id', 'drug.baseUom:id,name', 'uom:id,name'])
            ->orderBy('drug_id')
            ->get()
            ->map(fn (DrugUomConversion $c) => [
                'id' => $c->id,
                'drug_id' => $c->drug_id,
                'drug' => $c->drug?->label(),
                'uom_id' => $c->uom_id,
                'uom' => $c->uom?->name,
                'base_uom' => $c->drug?->baseUom?->name,
                'factor' => (float) $c->factor,
            ]);

        return Inertia::render('Masters/UomConversions', [
            'rows' => $rows,
            // Only drugs with a base unit can carry conversions — a
            // conversion against a null base is meaningless math.
            'drugOptions' => Drug::query()->where('active', true)
                ->whereNotNull('base_uom_id')->with('baseUom:id,name')
                ->orderBy('name')->get(['id', 'name', 'strength', 'dosage_form_id', 'base_uom_id'])
                ->map(fn ($d) => ['id' => $d->id, 'name' => $d->label(), 'base_uom' => $d->baseUom?->name]),
            'uomOptions' => UnitOfMeasure::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    protected function rules(Request $request): array
    {
        $cid = $request->user()->company_id;

        return [
            'drug_id' => ['required', 'integer',
                Rule::exists('drugs', 'id')->where('company_id', $cid)],
            'uom_id' => ['required', 'integer',
                Rule::exists('units_of_measure', 'id')->where('company_id', $cid),
                Rule::unique('drug_uom_conversions', 'uom_id')
                    ->where('company_id', $cid)->where('drug_id', $request->input('drug_id'))],
            'factor' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $drug = Drug::findOrFail($data['drug_id']);

        if ($drug->base_uom_id === null) {
            return back()->withErrors(['drug_id' => 'Set a stock-keeping unit on the drug before adding pack conversions.']);
        }
        if ((int) $data['uom_id'] === $drug->base_uom_id) {
            return back()->withErrors(['uom_id' => 'That is the base unit — conversions only map other units onto it.']);
        }

        $c = DrugUomConversion::create([
            'drug_id' => $drug->id,
            'uom_id' => $data['uom_id'],
            'factor' => $data['factor'],
        ]);

        AuditLogger::record('create', $c,
            new: ['drug' => $drug->label(), 'uom' => $c->uom?->name, 'factor' => (float) $c->factor],
            module: 'pharmacy', pageKey: 'A8.12');

        return back()->with('success', 'Conversion added.');
    }

    /** Hard delete is fine here — conversions are pure config rows
     *  (no deleted_at); the removed row lives on in the audit entry. */
    public function destroy(DrugUomConversion $conversion): RedirectResponse
    {
        $old = ['drug' => $conversion->drug?->label(), 'uom' => $conversion->uom?->name,
            'factor' => (float) $conversion->factor];
        $conversion->delete();

        AuditLogger::record('delete', $conversion, old: $old,
            module: 'pharmacy', pageKey: 'A8.12');

        return back()->with('success', 'Conversion removed.');
    }
}
