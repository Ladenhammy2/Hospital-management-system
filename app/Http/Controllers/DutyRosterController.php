<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DutyRoster;
use App\Models\ShiftDefinition;
use App\Services\AuditLogger;
use App\Services\DutyRosterService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** B13.3 — Duty roster pages. Rules live in DutyRosterService (K-4);
 *  route-bound rosters resolve through the company + branch scopes,
 *  so a foreign roster id is a 404 (S-7). */
class DutyRosterController extends Controller
{
    public function __construct(private readonly DutyRosterService $service) {}

    /** GET /hr/roster */
    public function index(Request $request): Response
    {
        $month = $request->query('month');
        $month = is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) ? $month : null;
        $status = in_array($request->query('status'), DutyRoster::STATUSES, true) ? $request->query('status') : null;
        $departmentId = $request->integer('department_id') ?: null;

        $rosters = DutyRoster::query()
            ->with(['department:id,name', 'publishedBy:id,name', 'createdBy:id,name'])
            ->withCount('shifts')
            ->when($month, fn ($q) => $q->where('period_month', $month))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderByDesc('period_month')->orderBy('title')
            ->limit(300)
            ->get()
            ->map(fn (DutyRoster $r) => [
                'id' => $r->id,
                'title' => $r->title,
                'department' => $r->department?->name,
                'period_month' => $r->period_month,
                'status' => $r->status,
                'shifts_count' => $r->shifts_count,
                'published_by' => $r->publishedBy?->name,
                'published_at' => $r->published_at?->toIso8601String(),
                'created_by' => $r->createdBy?->name,
            ]);

        return Inertia::render('HR/Roster/Index', [
            'rosters' => $rosters,
            'filters' => ['month' => $month, 'status' => $status, 'department_id' => $departmentId],
            'departments' => $this->departments(),
            'defaultMonth' => now()->format('Y-m'),
            'stats' => [
                'draft' => $rosters->where('status', 'draft')->count(),
                'published' => $rosters->where('status', 'published')->count(),
                'archived' => $rosters->where('status', 'archived')->count(),
            ],
        ]);
    }

    /** POST /hr/roster */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'department_id' => 'required|integer',
            'period_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'title' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:1000',
        ]);

        $roster = $this->service->createRoster(
            (int) $data['department_id'], $data['period_month'],
            $data['title'] ?? null, $data['notes'] ?? null, $request->user()
        );

        return redirect()->route('hr.roster.show', $roster)->with('success', "Roster “{$roster->title}” created.");
    }

    /** GET /hr/roster/{roster} — the scheduling grid. */
    public function show(DutyRoster $roster): Response
    {
        $roster->load(['department:id,name', 'publishedBy:id,name', 'createdBy:id,name']);

        return Inertia::render('HR/Roster/Show', [
            'roster' => [
                'id' => $roster->id,
                'title' => $roster->title,
                'department' => $roster->department?->name,
                'period_month' => $roster->period_month,
                'status' => $roster->status,
                'notes' => $roster->notes,
                'published_by' => $roster->publishedBy?->name,
                'published_at' => $roster->published_at?->toIso8601String(),
                'created_by' => $roster->createdBy?->name,
            ],
            'matrix' => $this->service->matrix($roster),
            'shiftDefinitions' => ShiftDefinition::query()->forBranch($roster->branch_id)->where('active', true)
                ->orderBy('start_time')->get(['id', 'code', 'name', 'start_time', 'end_time', 'colour']),
        ]);
    }

    /** POST /hr/roster/{roster}/shifts — batch cell save. */
    public function assign(Request $request, DutyRoster $roster): RedirectResponse
    {
        $data = $request->validate([
            'entries' => 'required|array|min:1|max:1000',
            'entries.*.staff_id' => 'required|integer',
            'entries.*.date' => 'required|date_format:Y-m-d',
            'entries.*.shift_definition_id' => 'nullable|integer',
            'entries.*.notes' => 'nullable|string|max:255',
        ]);

        $result = $this->service->assignShifts($roster, $data['entries'], $request->user());

        $msg = "Saved {$result['saved']} shift(s)".($result['cleared'] ? ", cleared {$result['cleared']}" : '').'.';

        return back()->with('success', $msg)->with('warning', $result['warnings'] ? implode(' ', $result['warnings']) : null);
    }

    /** POST /hr/roster/{roster}/publish */
    public function publish(Request $request, DutyRoster $roster): RedirectResponse
    {
        $this->service->publish($roster, $request->user());

        return back()->with('success', 'Roster published — it now feeds attendance.');
    }

    /** POST /hr/roster/{roster}/reopen */
    public function reopen(Request $request, DutyRoster $roster): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->service->reopen($roster, $data['reason'], $request->user());

        return back()->with('success', 'Roster reopened as a draft.');
    }

    /** POST /hr/roster/{roster}/archive */
    public function archive(Request $request, DutyRoster $roster): RedirectResponse
    {
        $this->service->archive($roster, $request->user());

        return back()->with('success', 'Roster archived.');
    }

    /** DELETE /hr/roster/{roster} — discard a draft. */
    public function destroy(Request $request, DutyRoster $roster): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $this->service->discard($roster, $data['reason'], $request->user());

        return redirect()->route('hr.roster.index')->with('success', 'Draft roster discarded.');
    }

    /** GET /hr/roster/{roster}/export — the grid as CSV (audited, S-16). */
    public function export(Request $request, DutyRoster $roster): StreamedResponse
    {
        $matrix = $this->service->matrix($roster);

        AuditLogger::record('export', $roster, new: ['period' => $roster->period_month],
            module: 'hr', pageKey: 'B13.3', reason: "Roster CSV exported ({$roster->title})", user: $request->user());

        $filename = 'roster_'.$roster->period_month.'_'.$roster->id.'.csv';

        return response()->streamDownload(function () use ($matrix) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['Staff code', 'Staff', 'Designation'],
                array_map(fn ($d) => $d['date'], $matrix['days']), ['Shifts']));
            foreach ($matrix['staff'] as $s) {
                $row = [$s['code'], $s['name'], $s['designation']];
                foreach ($matrix['days'] as $d) {
                    $cell = $matrix['cells'][$s['id']][$d['date']] ?? null;
                    $leave = $matrix['leave'][$s['id']][$d['date']] ?? null;
                    $row[] = $cell['code'] ?? ($leave ? 'LEAVE' : '');
                }
                $row[] = $s['shift_count'];
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-cache, no-store, must-revalidate']);
    }

    protected function departments()
    {
        return Department::query()->forBranch(TenantContext::branchId())->where('active', true)
            ->orderBy('name')->get(['id', 'name']);
    }
}
