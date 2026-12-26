<?php

namespace App\Http\Controllers;

use App\Models\QueueToken;
use App\Models\ServicePoint;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A10.3 — service points: the physical desks/counters a queue lane
 *  is called from (reception desk 1, triage room 2…). A desk serves
 *  one lane (`point` ∈ QueueToken::SERVICE_POINTS) at one facility;
 *  calls stamp `queue_tokens.counter_id`. A desk that has called is
 *  never deleted — deactivate. */
class ServicePointController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'A10.3',
            reason: 'Service points viewed');

        $config = QueueToken::pointConfig($request->user()->company_id);

        $rows = ServicePoint::withTrashed()
            ->with('branch:id,name')
            ->withCount('tokens')
            ->orderBy('point')->orderBy('name')
            ->get()
            ->map(fn (ServicePoint $s) => [
                'id' => $s->id,
                'branch' => $s->branch?->name,
                'branch_id' => $s->branch_id,
                'point' => $s->point,
                'point_label' => $config[$s->point]['label']
                    ?? ucfirst(str_replace('_', ' ', $s->point)),
                'code' => $s->code,
                'name' => $s->name,
                'description' => $s->description,
                'calls' => $s->tokens_count,
                'active' => (bool) $s->active,
                'deleted' => $s->trashed(),
            ]);

        return Inertia::render('Masters/ServicePoints', [
            'rows' => $rows,
            'branchOptions' => $request->user()->company->branches()
                ->where('is_active', true)->orderBy('name')->get(['branches.id', 'branches.name']),
            'pointOptions' => collect(array_keys(VisitService::SERVICE_FLOW))
                ->map(fn ($p) => ['value' => $p, 'label' => $config[$p]['label'] ?? ucfirst($p)])->all(),
        ]);
    }

    protected function rules(Request $request, ?ServicePoint $point = null): array
    {
        $cid = $request->user()->company_id;

        return [
            'branch_id' => ['required', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $cid)],
            'point' => ['required', Rule::in(array_keys(VisitService::SERVICE_FLOW))],
            'code' => ['required', 'string', 'max:30',
                Rule::unique('service_points', 'code')
                    ->where('branch_id', $request->input('branch_id'))
                    ->ignore($point?->id)],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:300'],
        ];
    }

    protected function audited(ServicePoint $s): array
    {
        return [
            'branch' => $s->branch?->name, 'point' => $s->point,
            'code' => $s->code, 'name' => $s->name,
            'active' => (bool) $s->active,
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));

        // branch_id is guarded (the trait auto-fills the actor's own
        // branch) — forceFill honours the form's pick.
        $point = new ServicePoint;
        $point->forceFill([
            'branch_id' => $data['branch_id'],
            'point' => $data['point'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ])->save();

        AuditLogger::record('create', $point, new: $this->audited($point),
            module: 'visits', pageKey: 'A10.3');

        return back()->with('success', "Desk “{$point->name}” added.");
    }

    public function update(Request $request, ServicePoint $servicePoint): RedirectResponse
    {
        $data = $request->validate($this->rules($request, $servicePoint));

        $old = $this->audited($servicePoint);
        $servicePoint->forceFill([
            'branch_id' => $data['branch_id'],
            'point' => $data['point'],
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
        ])->save();

        AuditLogger::record('update', $servicePoint, old: $old, new: $this->audited($servicePoint),
            module: 'visits', pageKey: 'A10.3');

        return back()->with('success', "Desk “{$servicePoint->name}” updated.");
    }

    public function status(ServicePoint $servicePoint): RedirectResponse
    {
        $servicePoint->forceFill(['active' => ! $servicePoint->active])->save();

        AuditLogger::record('update', $servicePoint,
            old: ['active' => ! $servicePoint->active], new: ['active' => $servicePoint->active],
            module: 'visits', pageKey: 'A10.3',
            reason: $servicePoint->active ? 'Activated' : 'Deactivated');

        return back()->with('success', $servicePoint->active ? 'Desk activated.' : 'Desk deactivated.');
    }

    /** D-7 — a desk that has called tokens is never deleted. */
    public function destroy(ServicePoint $servicePoint): RedirectResponse
    {
        if ($servicePoint->isInUse()) {
            AuditLogger::record('denied', $servicePoint, old: $this->audited($servicePoint),
                module: 'visits', pageKey: 'A10.3',
                reason: 'Delete refused — tokens were called from this desk');

            return back()->withErrors(['delete' => "“{$servicePoint->name}” has called tokens — deactivate it instead."]);
        }

        $old = $this->audited($servicePoint);
        $servicePoint->delete();

        AuditLogger::record('delete', $servicePoint, old: $old,
            module: 'visits', pageKey: 'A10.3');

        return back()->with('success', "Desk “{$servicePoint->name}” removed.");
    }
}
