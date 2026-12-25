<?php

namespace App\Http\Controllers;

use App\Models\DrugInteraction;
use App\Models\GenericName;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.15 — drug interaction pairs, keyed on GENERIC names so every
 *  brand inherits the rule. Rows store canonically (a_id < b_id);
 *  severity minor = soft note, moderate/major gate signing (C-2). */
class DrugInteractionController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'pharmacy', pageKey: 'A8.15',
            reason: 'Drug interactions viewed');

        $rows = DrugInteraction::query()
            ->with(['genericA:id,name', 'genericB:id,name'])
            ->orderBy('generic_a_id')
            ->get()
            ->map(fn (DrugInteraction $r) => [
                'id' => $r->id,
                'generic_a' => $r->genericA?->name,
                'generic_b' => $r->genericB?->name,
                'severity' => $r->severity,
                'description' => $r->description,
            ]);

        return Inertia::render('Masters/DrugInteractions', [
            'rows' => $rows,
            'genericOptions' => GenericName::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'severities' => DrugInteraction::SEVERITIES,
        ]);
    }

    protected function rules(Request $request): array
    {
        $cid = $request->user()->company_id;
        $generic = Rule::exists('generic_names', 'id')->where('company_id', $cid);

        return [
            'generic_a_id' => ['required', 'integer', 'different:generic_b_id', $generic],
            'generic_b_id' => ['required', 'integer', $generic],
            'severity' => ['required', Rule::in(DrugInteraction::SEVERITIES)],
            'description' => ['nullable', 'string', 'max:300'],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        [$a, $b] = DrugInteraction::canonical((int) $data['generic_a_id'], (int) $data['generic_b_id']);

        if (DrugInteraction::where('generic_a_id', $a)->where('generic_b_id', $b)->exists()) {
            return back()->withErrors(['generic_b_id' => 'That pair is already registered.']);
        }

        $r = DrugInteraction::create([
            'generic_a_id' => $a,
            'generic_b_id' => $b,
            'severity' => $data['severity'],
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ]);

        AuditLogger::record('create', $r, new: [
            'pair' => $r->genericA?->name.' × '.$r->genericB?->name,
            'severity' => $r->severity,
        ], module: 'pharmacy', pageKey: 'A8.15');

        return back()->with('success', 'Interaction registered.');
    }

    public function update(Request $request, DrugInteraction $interaction): RedirectResponse
    {
        $data = $request->validate([
            'severity' => ['required', Rule::in(DrugInteraction::SEVERITIES)],
            'description' => ['nullable', 'string', 'max:300'],
        ]);

        $old = ['severity' => $interaction->severity, 'description' => $interaction->description];
        $interaction->forceFill($data)->save();

        AuditLogger::record('update', $interaction, old: $old, new: [
            'severity' => $interaction->severity, 'description' => $interaction->description,
        ], module: 'pharmacy', pageKey: 'A8.15');

        return back()->with('success', 'Interaction updated.');
    }

    /** Config rows — hard delete keeps the audit entry as the trail. */
    public function destroy(DrugInteraction $interaction): RedirectResponse
    {
        $old = ['pair' => $interaction->genericA?->name.' × '.$interaction->genericB?->name,
            'severity' => $interaction->severity];
        $interaction->delete();

        AuditLogger::record('delete', $interaction, old: $old,
            module: 'pharmacy', pageKey: 'A8.15');

        return back()->with('success', 'Interaction removed.');
    }
}
