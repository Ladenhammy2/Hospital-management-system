<?php

namespace App\Http\Controllers;

use App\Models\QueueToken;
use App\Services\AuditLogger;
use App\Services\VisitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B3.3 — the waiting-room board: a token-numbers-only display for
 *  the facility's queue state. Two hard constraints:
 *
 *  - NO PHI ON THE WALL. The payload carries token labels (T-03,
 *    C-01) and statuses — never patient names, MRNs or visit numbers;
 *    a wall screen is visible to everyone in the room.
 *  - The feed is NOT audited: it polls every few seconds, which
 *    would flood the trail. The page view itself is audited once —
 *    the feed exposes nothing beyond what that audited view already
 *    showed to the same permissioned user.
 *
 *  Tokens are facility-scoped (S-1) — the board only ever shows the
 *  viewer's own branch's queue for today. */
class QueueBoardController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.3',
            reason: 'Queue board viewed');

        return Inertia::render('Visits/Board', $this->payload());
    }

    /** The polled feed — same payload the page rendered with. */
    public function feed(Request $request): JsonResponse
    {
        return response()->json($this->payload());
    }

    /** Today's open tokens grouped per service point. Only labels and
     *  statuses leave the server — a deliberately PHI-free shape. */
    protected function payload(): array
    {
        // A10.2 — disabled lanes leave the board entirely; labels and
        // token prefixes come from the company config.
        $config = QueueToken::pointConfig();
        $enabled = array_keys(array_filter($config, fn ($p) => $p['enabled']));

        $tokens = QueueToken::query()
            ->whereDate('queue_date', now()->toDateString())
            ->whereIn('service_point', $enabled)
            ->whereIn('status', ['waiting', 'called', 'in_service'])
            // B4.2 — up-next mirrors the clinical call order.
            ->orderByVisitPriority()
            ->get(['queue_tokens.id', 'queue_tokens.company_id', 'queue_tokens.service_point',
                'token_number', 'status', 'called_at', 'started_at']);

        $points = [];
        foreach ($enabled as $key) {
            $mine = $tokens->where('service_point', $key);
            $points[] = [
                'key' => $key,
                'label' => $config[$key]['label'],
                // Being seen right now — green tiles, token order.
                'serving' => $mine->where('status', 'in_service')
                    ->sortBy('token_number')->values()
                    ->map(fn (QueueToken $t) => $t->label())->all(),
                // Announced — the attention-grab row, newest call first.
                'called' => $mine->where('status', 'called')
                    ->sortByDesc('called_at')->values()
                    ->map(fn (QueueToken $t) => $t->label())->all(),
                // The waiting line — first six, in the order the desk
                // will actually call them (priority, then token).
                'up_next' => $mine->where('status', 'waiting')
                    ->take(6)->values()
                    ->map(fn (QueueToken $t) => $t->label())->all(),
                'waiting_count' => $mine->where('status', 'waiting')->count(),
            ];
        }

        return [
            'generated_at' => now()->format('H:i:s'),
            'points' => $points,
        ];
    }
}
