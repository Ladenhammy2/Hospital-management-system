<?php

namespace App\Http\Controllers;

use App\Models\QueueToken;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** A10.2 — queue/token point settings. The configurable universe is
 *  `VisitService::SERVICE_FLOW`'s keys — the lanes with calling
 *  behaviour — so this page only reconfigures: display label, enabled
 *  flag, token prefix letter. (QueueToken::SERVICE_POINTS names a
 *  wider future vocabulary; lanes arrive as their flow ships.)
 *  Config lives in `settings` key `queue.service_points` per company;
 *  absent config = built-in defaults.
 *
 *  Guards: `reception` is structural (every check-in mints its entry
 *  token there) and can't be switched off; a point with live tokens
 *  today can't be disabled mid-queue. */
class QueuePointSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'A10.2',
            reason: 'Queue-point settings viewed');

        $companyId = $request->user()->company_id;
        $config = QueueToken::pointConfig($companyId);

        $live = QueueToken::query()
            ->whereDate('queue_date', now()->toDateString())
            ->whereIn('status', ['waiting', 'called', 'in_service'])
            ->selectRaw('service_point, count(*) as n')
            ->groupBy('service_point')->pluck('n', 'service_point');
        $today = QueueToken::query()
            ->whereDate('queue_date', now()->toDateString())
            ->selectRaw('service_point, count(*) as n')
            ->groupBy('service_point')->pluck('n', 'service_point');

        // Only the lanes SERVICE_FLOW implements are configurable —
        // lab/pharmacy/billing arrive with their own phases.
        $rows = collect(array_keys(VisitService::SERVICE_FLOW))->map(fn (string $p) => [
            'point' => $p,
            'label' => $config[$p]['label'],
            'enabled' => $config[$p]['enabled'],
            'prefix' => $config[$p]['prefix'],
            'structural' => $p === 'reception',
            'live_today' => (int) ($live[$p] ?? 0),
            'total_today' => (int) ($today[$p] ?? 0),
        ]);

        return Inertia::render('Settings/QueuePoints', [
            'rows' => $rows,
            'enabledCount' => $rows->where('enabled', true)->count(),
        ]);
    }

    public function update(Request $request, string $point): RedirectResponse
    {
        abort_unless(array_key_exists($point, VisitService::SERVICE_FLOW), 404);

        $data = $request->validate([
            'label' => ['required', 'string', 'min:2', 'max:40'],
            'enabled' => ['boolean'],
            'prefix' => ['required', 'string', 'alpha', 'size:1'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        $data['prefix'] = strtoupper($data['prefix']);

        $companyId = $request->user()->company_id;
        $current = QueueToken::pointConfig($companyId);

        if ($point === 'reception' && ! $data['enabled']) {
            return back()->withErrors([
                'enabled' => 'Reception is the entry lane — every check-in mints its token there; it can\'t be switched off.',
            ]);
        }

        if (! $data['enabled']) {
            $live = QueueToken::query()
                ->where('service_point', $point)
                ->whereDate('queue_date', now()->toDateString())
                ->whereIn('status', ['waiting', 'called', 'in_service'])
                ->count();
            if ($live > 0) {
                return back()->withErrors([
                    'enabled' => "{$live} token(s) are still live at “{$current[$point]['label']}” today — clear the lane before disabling it.",
                ]);
            }
        }

        $old = $current[$point];
        $current[$point] = $data + $old;

        Setting::set('queue.service_points', $current, $companyId, 'json', 'queue');

        AuditLogger::record('update', null,
            old: [$point => $old],
            new: [$point => $current[$point]],
            module: 'visits', pageKey: 'A10.2',
            reason: "Queue point {$point} reconfigured");

        return back()->with('success', "Lane “{$current[$point]['label']}” updated.");
    }
}
