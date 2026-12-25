<?php

namespace App\Http\Controllers;

use App\Models\DrugContraindication;
use App\Models\GenericName;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A8.16 — generic × condition contraindications: `condition`
 *  substring-matches patient_conditions.name, `code` prefix-matches
 *  patient_conditions.code (ICD). At least one matcher is required.
 *  moderate/major gate signing (C-2); minor leaves a soft note. */
class DrugContraindicationController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'pharmacy', pageKey: 'A8.16',
            reason: 'Drug contraindications viewed');

        $rows = DrugContraindication::query()
            ->with('generic:id,name')
            ->orderBy('generic_name_id')
            ->get()
            ->map(fn (DrugContraindication $r) => [
                'id' => $r->id,
                'generic' => $r->generic?->name,
                'condition' => $r->condition,
                'code' => $r->code,
                'severity' => $r->severity,
                'warning' => $r->warning,
            ]);

        return Inertia::render('Masters/DrugContraindications', [
            'rows' => $rows,
            'genericOptions' => GenericName::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'severities' => DrugContraindication::SEVERITIES,
        ]);
    }

    protected function rules(Request $request): array
    {
        $cid = $request->user()->company_id;

        return [
            'generic_name_id' => ['required', 'integer',
                Rule::exists('generic_names', 'id')->where('company_id', $cid)],
            'condition' => ['nullable', 'string', 'max:100', 'required_without:code'],
            'code' => ['nullable', 'string', 'max:20', 'required_without:condition'],
            'severity' => ['required', Rule::in(DrugContraindication::SEVERITIES)],
            'warning' => ['nullable', 'string', 'max:300'],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        $r = DrugContraindication::create([
            'generic_name_id' => $data['generic_name_id'],
            'condition' => isset($data['condition']) ? trim($data['condition']) : null,
            'code' => isset($data['code']) ? trim($data['code']) : null,
            'severity' => $data['severity'],
            'warning' => isset($data['warning']) ? trim($data['warning']) : null,
        ]);

        AuditLogger::record('create', $r, new: [
            'generic' => $r->generic?->name,
            'condition' => $r->condition, 'code' => $r->code, 'severity' => $r->severity,
        ], module: 'pharmacy', pageKey: 'A8.16');

        return back()->with('success', 'Contraindication registered.');
    }

    /** Config rows — hard delete keeps the audit entry as the trail. */
    public function destroy(DrugContraindication $contraindication): RedirectResponse
    {
        $old = ['generic' => $contraindication->generic?->name,
            'condition' => $contraindication->condition, 'code' => $contraindication->code];
        $contraindication->delete();

        AuditLogger::record('delete', $contraindication, old: $old,
            module: 'pharmacy', pageKey: 'A8.16');

        return back()->with('success', 'Contraindication removed.');
    }
}
