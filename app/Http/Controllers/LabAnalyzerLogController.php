<?php

namespace App\Http\Controllers;

use App\Models\LabAnalyzerMessage;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B6.10 — Analyzer Interface Logs: the read view of the interface.
 *  Rows are written by LabAnalyzerService (the V-13 ingest path);
 *  this page filters the traffic — direction, analyzer, status —
 *  and drills into the raw frame for forensics. */
class LabAnalyzerLogController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'laboratory', pageKey: 'B6.10',
            reason: 'Analyzer log viewed');

        $direction = in_array($request->input('direction'), LabAnalyzerMessage::DIRECTIONS, true)
            ? $request->input('direction') : null;
        $status = in_array($request->input('status'), LabAnalyzerMessage::STATUSES, true)
            ? $request->input('status') : null;
        $analyzer = trim((string) $request->input('analyzer')) ?: null;

        $messages = LabAnalyzerMessage::query()
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($analyzer, fn ($q) => $q->where('analyzer_name', $analyzer))
            ->with(['result:id,lab_order_item_id,version,status'])
            ->orderByDesc('occurred_at')
            ->limit(300)
            ->get()
            ->map(fn (LabAnalyzerMessage $m) => [
                'id' => $m->id,
                'occurred_at' => $m->occurred_at?->format('d/m/Y H:i:s'),
                'analyzer' => $m->analyzer_name,
                'direction' => $m->direction,
                'message_type' => $m->message_type,
                'status' => $m->status,
                'external_ref' => $m->external_ref,
                'summary' => $m->summary,
                'payload' => $m->payload,
                'error_detail' => $m->error_detail,
                'result_id' => $m->lab_result_id,
                'processed_at' => $m->processed_at?->format('d/m/Y H:i:s'),
            ])->all();

        return Inertia::render('Laboratory/AnalyzerLogs', [
            'messages' => $messages,
            'filters' => [
                'direction' => $direction,
                'status' => $status,
                'analyzer' => $analyzer,
            ],
            'analyzerOptions' => LabAnalyzerMessage::query()
                ->select('analyzer_name')->distinct()->orderBy('analyzer_name')
                ->pluck('analyzer_name'),
            'stats' => [
                'today' => LabAnalyzerMessage::query()->whereDate('occurred_at', now()->toDateString())->count(),
                'errors' => LabAnalyzerMessage::query()->where('status', 'error')->count(),
                'unmapped' => LabAnalyzerMessage::query()->where('direction', 'inbound')
                    ->where('status', 'received')->count(),
            ],
        ]);
    }
}
