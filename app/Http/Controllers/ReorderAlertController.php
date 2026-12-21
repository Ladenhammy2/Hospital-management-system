<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Services\ReorderAlertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B10.12 — reorder alerts worklist + the one-click requisition
 *  action (drafting rides B10.1.create — it IS a requisition). */
class ReorderAlertController extends Controller
{
    public function index(Request $request, ReorderAlertService $svc): Response
    {
        $alerts = $svc->alertsFor($request->user());

        return Inertia::render('Inventory/ReorderAlerts', [
            'alerts' => $alerts,
            'stats' => [
                'critical' => $alerts->where('severity', 'critical')->count(),
                'low' => $alerts->where('severity', 'low')->count(),
                'covered' => $alerts->whereNotNull('in_flight')->count(),
            ],
        ]);
    }

    public function draftRequisition(Request $request, ReorderAlertService $svc): RedirectResponse
    {
        $data = $request->validate([
            'store_id' => ['required', Rule::exists('stores', 'id')
                ->where('company_id', $request->user()->company_id)],
            'drug_ids' => 'required|array|min:1',
            'drug_ids.*' => ['required', Rule::exists('drugs', 'id')
                ->where('company_id', $request->user()->company_id)],
        ]);

        [$req, $skipped] = $svc->draftRequisition(
            Store::findOrFail($data['store_id']), $data['drug_ids'], $request->user());

        $msg = "Requisition {$req->requisition_number} drafted with ".count($req->items).' line(s).';
        if ($skipped) {
            $msg .= ' Skipped: '.implode('; ', $skipped);
        }

        return redirect('/procurement/requisitions')->with('success', $msg);
    }
}
