<?php

namespace App\Http\Controllers;

use App\Models\LabQcRecord;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Services\AuditLogger;
use App\Services\LabQcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B6.9 — QC Records: the control-run log. Each row is a level +
 *  expected band + observed value and its verdict; wrong entries are
 *  voided with a reason, never edited (D-7). */
class LabQcController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.9',
            reason: 'QC log viewed');

        // Optional performed-on window; no dates = the latest 200.
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();
        if ($from && $to && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        $rows = LabQcRecord::query()
            ->when($from, fn ($q) => $q->whereDate('performed_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('performed_at', '<=', $to))
            ->with(['test:id,name,code', 'parameter:id,name,code', 'analyzer:id,name', 'performedBy:id,name', 'voidedBy:id,name'])
            ->orderByDesc('performed_at')
            ->limit(200)
            ->get()
            ->map(fn (LabQcRecord $r) => [
                'id' => $r->id,
                'performed_at' => $r->performed_at?->format('d/m/Y H:i'),
                'test' => $r->test?->name,
                'parameter' => $r->parameter?->name,
                'level' => $r->control_level,
                'expected' => $r->expected_low !== null || $r->expected_high !== null
                    ? trim(($r->expected_low ?? '').' – '.($r->expected_high ?? '')) : null,
                'observed' => $r->observed_value,
                'passed' => (bool) $r->passed,
                // A6.10 — the registry name wins; the free-text
                // `instrument_name` stays the fallback for legacy rows.
                'instrument' => $r->analyzer?->name ?? $r->instrument_name,
                'performed_by' => $r->performedBy?->name,
                'notes' => $r->notes,
                'status' => $r->status,
                'voided_by' => $r->voidedBy?->name,
                'voided_reason' => $r->voided_reason,
            ])->all();

        $thisWeek = LabQcRecord::query()
            ->where('status', 'recorded')
            ->where('performed_at', '>=', now()->subDays(7));

        return Inertia::render('Laboratory/Qc', [
            'records' => $rows,
            'stats' => [
                'today' => LabQcRecord::query()->where('status', 'recorded')
                    ->whereDate('performed_at', now()->toDateString())->count(),
                'open_fails' => LabQcRecord::query()->where('status', 'recorded')
                    ->where('passed', false)->count(),
                'pass_rate_week' => ($total = (clone $thisWeek)->count()) > 0
                    ? round((clone $thisWeek)->where('passed', true)->count() * 100 / $total) : null,
            ],
            'filters' => ['from' => $from, 'to' => $to],
            'testOptions' => LabTest::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'parameterOptions' => LabTestParameter::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code']),
            'analyzerOptions' => \App\Models\LabAnalyzer::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, LabQcService $service): RedirectResponse
    {
        $company = $request->user()->company_id;
        $data = $request->validate([
            'lab_test_id' => ['nullable', 'integer',
                Rule::exists('lab_tests', 'id')->where('company_id', $company)->where('active', true)],
            'lab_test_parameter_id' => ['nullable', 'integer',
                Rule::exists('lab_test_parameters', 'id')->where('company_id', $company)->where('active', true)],
            'control_level' => ['required', 'string', 'max:60'],
            'expected_low' => ['nullable', 'numeric'],
            'expected_high' => ['nullable', 'numeric'],
            'observed_value' => ['required', 'string', 'max:100'],
            'passed' => ['nullable', 'boolean'],
            'analyzer_id' => ['nullable', 'integer',
                Rule::exists('lab_analyzers', 'id')->where('company_id', $company)->where('active', true)],
            'instrument_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $record = $service->record($data, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success',
            "QC recorded — {$record->control_level} ".($record->passed ? 'passed' : 'FAILED').'.');
    }

    public function void(LabQcRecord $record, Request $request, LabQcService $service): RedirectResponse
    {
        abort_unless(LabQcRecord::whereKey($record->id)->exists(), 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        try {
            $service->void($record, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'QC record voided.');
    }
}
