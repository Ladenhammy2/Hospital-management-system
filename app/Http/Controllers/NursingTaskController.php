<?php

namespace App\Http\Controllers;

use App\Models\NursingTask;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\NursingTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B4.5 — the nursing task board: the day's to-do list across all
 *  live visits at this facility. Pending work sorts by due time
 *  (overdue first by nature of ASC); done/skipped show today's
 *  completions. Add-task picks from the facility's open visits. */
class NursingTaskController extends Controller
{
    public function index(): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'B4.5',
            reason: 'Nursing task board viewed');

        $tasks = NursingTask::query()
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q2) => $q2->whereIn('status', ['done', 'skipped'])
                    ->whereDate('done_at', now()->toDateString())))
            ->with([
                'visit:id,visit_number,patient_id,status,priority',
                'visit.patient:id,mrn,first_name,middle_name,last_name',
                'doneBy:id,name',
            ])
            // pending first, overdue-by-due earliest, then FIFO.
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END, due_at')
            ->orderByDesc('id')
            ->get();

        $row = fn (NursingTask $t) => [
            'id' => $t->id,
            'task' => $t->task,
            'status' => $t->status,
            'due_at' => $t->due_at?->toIso8601String(),
            'is_overdue' => $t->isOverdue(),
            'completion_note' => $t->completion_note,
            'done_by' => $t->doneBy?->name,
            'done_at' => $t->done_at?->toIso8601String(),
            'visit_id' => $t->visit?->id,
            'visit_number' => $t->visit?->visit_number,
            'visit_status' => $t->visit?->status,
            'visit_priority' => $t->visit?->priority,
            'patient' => $t->visit?->patient ? [
                'id' => $t->visit->patient->id,
                'name' => $t->visit->patient->fullName(),
                'mrn' => $t->visit->patient->mrn,
            ] : null,
        ];

        $pending = $tasks->where('status', 'pending')->map($row)->values()->all();
        $resolved = $tasks->where('status', '!=', 'pending')->map($row)->values()->all();

        return Inertia::render('Visits/NursingTasks', [
            'pending' => $pending,
            'resolved' => $resolved,
            'stats' => [
                'pending' => count($pending),
                'overdue' => collect($pending)->where('is_overdue', true)->count(),
                'done_today' => collect($resolved)->where('status', 'done')->count(),
                'skipped_today' => collect($resolved)->where('status', 'skipped')->count(),
            ],
        ]);
    }

    public function store(Request $request, NursingTaskService $service): RedirectResponse
    {
        $data = $request->validate([
            'visit_id' => ['required', 'integer',
                Rule::exists('visits', 'id')
                    ->where('company_id', $request->user()->company_id)
                    ->whereNull('deleted_at')],
            'task' => ['required', 'string', 'max:300'],
            'due_at' => ['nullable', 'date'],
        ]);

        $visit = Visit::findOrFail($data['visit_id']);

        try {
            $service->add($visit, $request->user(), $data['task'], $data['due_at'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Task added for {$visit->visit_number}.");
    }

    public function complete(NursingTask $task, Request $request, NursingTaskService $service): RedirectResponse
    {
        return $this->act($task, $request, $service, 'done');
    }

    public function skip(NursingTask $task, Request $request, NursingTaskService $service): RedirectResponse
    {
        return $this->act($task, $request, $service, 'skipped');
    }

    /** The add-task picker's feed — this facility's open visits,
     *  searchable by patient name or MRN. */
    public function openVisits(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        AuditLogger::record('view', null, module: 'visits', pageKey: 'B4.5',
            reason: 'Task open-visit feed searched: '.mb_substr($q, 0, 60));

        $visits = Visit::query()
            ->whereIn('status', Visit::OPEN)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(fn ($w) => $w->where('visit_number', 'like', "%{$q}%")
                    ->orWhereHas('patient', fn ($p) => $p
                        ->where('mrn', 'like', "%{$q}%")
                        ->orWhere('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")));
            })
            ->with('patient:id,mrn,first_name,middle_name,last_name')
            ->latest('id')
            ->limit(8)
            ->get()
            ->map(fn (Visit $v) => [
                'id' => $v->id,
                'label' => ($v->patient?->fullName() ?? '—')
                    .' — '.($v->patient?->mrn ?? '—')
                    .' · '.$v->visit_number
                    .' ('.str_replace('_', ' ', $v->status).')',
            ]);

        return response()->json($visits->values());
    }

    protected function act(NursingTask $task, Request $request, NursingTaskService $service, string $to): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $service->transition($task, $to, $request->user(), $data['note'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', "Task {$to} — {$task->task}");
    }
}
