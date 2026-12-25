<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Support\TenantContext;
use Illuminate\Support\Collection;

/** B14.12 — Audit consolidation: the aggregated reporting layer over
 *  `audit_entries`. A1.7 (/audit-trail) stays the raw browser + hash-
 *  chain verify; this report pivots activity — by action, module×action,
 *  per user, per record — and surfaces the two security registers:
 *  denied attempts (RBAC rule 6) and exports (S-16).
 *
 *  Tenant scoping is EXPLICIT — AuditEntry is append-only and carries
 *  no BelongsToCompany/Branch traits; the facility sees only its own
 *  rows (company_id + branch_id from TenantContext). */
class AuditReportService
{
    private const REGISTER_LIMIT = 200;

    /** Actions counted as record-level changes. */
    private const MUTATIONS = ['create', 'update', 'void', 'delete'];

    public function report(string $from, string $to): array
    {
        $bounds = [$from.' 00:00:00', $to.' 23:59:59'];

        $entries = AuditEntry::query()
            ->where('company_id', TenantContext::companyId())
            ->where('branch_id', TenantContext::branchId())
            ->whereBetween('created_at', $bounds)
            ->with('user:id,name')
            ->get(['id', 'user_id', 'module', 'page_key', 'action', 'record_type', 'record_id', 'reason', 'ip', 'created_at']);

        $byAction = $entries->groupBy('action')
            ->map(fn ($g, $a) => ['action' => $a, 'count' => $g->count()])
            ->sortByDesc('count')->values()->all();

        // Module × action matrix — dynamic action columns.
        $actionCols = $entries->pluck('action')->unique()->sort()->values()->all();
        $matrix = $entries->groupBy(fn ($e) => $e->module ?? '—')
            ->map(function (Collection $g, $module) use ($actionCols) {
                $counts = $g->groupBy('action')->map->count()->all();

                return [
                    'module' => $module,
                    'counts' => collect($actionCols)->mapWithKeys(fn ($a) => [$a => $counts[$a] ?? 0])->all(),
                    'total' => $g->count(),
                ];
            })->sortByDesc('total')->values()->all();

        $denied = $entries->where('action', 'denied')->sortByDesc('created_at')
            ->take(self::REGISTER_LIMIT)->map(fn ($e) => $this->row($e))->values()->all();
        $exports = $entries->where('action', 'export')->sortByDesc('created_at')
            ->take(self::REGISTER_LIMIT)->map(fn ($e) => $this->row($e))->values()->all();

        $byUser = $entries->groupBy(fn ($e) => $e->user_id ?? 0)
            ->map(fn (Collection $g) => [
                'user' => $g->first()->user?->name ?? 'system',
                'entries' => $g->count(),
                'actions' => $g->groupBy('action')->map->count()->sortDesc()->keys()->take(3)->implode(', '),
                'modules' => $g->pluck('module')->unique()->count(),
                'last_at' => $g->max('created_at')?->toDateTimeString(),
            ])->sortByDesc('entries')->values()->all();

        $hotspots = $entries->whereNotNull('record_type')
            ->groupBy('record_type')
            ->map(fn (Collection $g, $type) => [
                'record' => class_basename($type),
                'entries' => $g->count(),
                'records' => $g->pluck('record_id')->filter()->unique()->count(),
            ])->sortByDesc('entries')->take(15)->values()->all();

        $byDay = $entries->groupBy(fn ($e) => $e->created_at?->toDateString())
            ->map(fn (Collection $g, $d) => ['date' => $d, 'entries' => $g->count()])
            ->sortBy('date')->values()->all();

        return [
            'summary' => [
                'entries' => $entries->count(),
                'users' => $entries->pluck('user_id')->filter()->unique()->count(),
                'denied' => $entries->where('action', 'denied')->count(),
                'exports' => $entries->where('action', 'export')->count(),
                'mutations' => $entries->whereIn('action', self::MUTATIONS)->count(),
                'page_keys' => $entries->pluck('page_key')->filter()->unique()->count(),
            ],
            'actionCols' => $actionCols,
            'byAction' => $byAction,
            'matrix' => $matrix,
            'denied' => $denied,
            'exports' => $exports,
            'byUser' => $byUser,
            'hotspots' => $hotspots,
            'byDay' => $byDay,
        ];
    }

    private function row(AuditEntry $e): array
    {
        return [
            'at' => $e->created_at?->toDateTimeString(),
            'user' => $e->user?->name ?? 'system',
            'module' => $e->module,
            'page_key' => $e->page_key,
            'record' => $e->record_type
                ? class_basename($e->record_type).($e->record_id ? ' #'.$e->record_id : '')
                : null,
            'reason' => $e->reason,
            'ip' => $e->ip,
        ];
    }

    public function exportRows(array $r): array
    {
        $s = $r['summary'];
        $rows = [
            ['--- SUMMARY ---'],
            ['Entries', 'Users', 'Denied', 'Exports', 'Mutations', 'Page keys'],
            [$s['entries'], $s['users'], $s['denied'], $s['exports'], $s['mutations'], $s['page_keys']],
            [],
            ['--- BY ACTION ---'], ['Action', 'Count'],
        ];
        foreach ($r['byAction'] as $a) {
            $rows[] = [$a['action'], $a['count']];
        }
        $rows[] = [];
        $rows[] = ['--- MODULE x ACTION ---'];
        $rows[] = array_merge(['Module'], $r['actionCols'], ['Total']);
        foreach ($r['matrix'] as $m) {
            $rows[] = array_merge([$m['module']],
                array_map(fn ($a) => $m['counts'][$a], $r['actionCols']), [$m['total']]);
        }
        $rows[] = [];
        $rows[] = ['--- DENIED ATTEMPTS ---'];
        $rows[] = ['At', 'User', 'Module', 'Page', 'Record', 'Reason', 'IP'];
        foreach ($r['denied'] as $d) {
            $rows[] = [$d['at'], $d['user'], $d['module'], $d['page_key'], $d['record'], $d['reason'], $d['ip']];
        }
        $rows[] = [];
        $rows[] = ['--- EXPORTS ---'];
        $rows[] = ['At', 'User', 'Module', 'Page', 'Record', 'Reason', 'IP'];
        foreach ($r['exports'] as $d) {
            $rows[] = [$d['at'], $d['user'], $d['module'], $d['page_key'], $d['record'], $d['reason'], $d['ip']];
        }
        $rows[] = [];
        $rows[] = ['--- BY USER ---'];
        $rows[] = ['User', 'Entries', 'Top actions', 'Modules', 'Last activity'];
        foreach ($r['byUser'] as $u) {
            $rows[] = [$u['user'], $u['entries'], $u['actions'], $u['modules'], $u['last_at']];
        }
        $rows[] = [];
        $rows[] = ['--- RECORD HOTSPOTS ---'];
        $rows[] = ['Record', 'Entries', 'Distinct records'];
        foreach ($r['hotspots'] as $h) {
            $rows[] = [$h['record'], $h['entries'], $h['records']];
        }

        return $rows;
    }
}
