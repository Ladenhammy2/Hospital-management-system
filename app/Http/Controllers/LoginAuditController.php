<?php

namespace App\Http\Controllers;

use App\Models\LoginAudit;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A1.5 — Login Audit / Session Log. Read-only: rows are immutable
 * by the model (no update/delete) — this page only ever lists them.
 * Bounded to the latest entries; the DataTable paginates client-side.
 */
class LoginAuditController extends Controller
{
    protected const LIMIT = 500;

    public function index(Request $request): Response
    {
        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $rows = LoginAudit::query()
            ->with('user:id,name')
            ->when($from, fn ($q) => $q->whereDate('login_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('login_at', '<=', $to))
            ->orderByDesc('login_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (LoginAudit $l) => [
                'id' => $l->id,
                'username' => $l->username_typed,
                'user' => $l->user?->name,
                'login_at' => $l->login_at?->toIso8601String(),
                'logout_at' => $l->logout_at?->toIso8601String(),
                'duration_minutes' => $l->login_at && $l->logout_at
                    ? $l->login_at->diffInMinutes($l->logout_at)
                    : null,
                'ip' => $l->ip,
                'device' => $l->user_agent,
                'result' => $l->result,
            ]);

        return Inertia::render('Audit/LoginAudit', [
            'entries' => $rows,
            'filters' => ['from' => $from, 'to' => $to],
        ]);
    }
}
