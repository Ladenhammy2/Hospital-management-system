<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A1.7 — Audit Trail. Read-only (model is append-only). Viewing is
 * itself audited per U-6; a verify action runs the hash-chain check.
 */
class AuditTrailController extends Controller
{
    protected const LIMIT = 500;

    public function index(): Response
    {
        // U-6 — audit viewing is itself audited.
        AuditLogger::record('read', null, module: 'security', pageKey: 'A1.7', reason: 'Audit trail viewed');

        $rows = AuditEntry::query()
            ->with(['user:id,name', 'branch:id,name'])
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (AuditEntry $e) => [
                'id' => $e->id,
                'at' => $e->created_at?->toIso8601String(),
                'user' => $e->user?->name ?? 'system',
                'facility' => $e->branch?->name,
                'module' => $e->module,
                'page_key' => $e->page_key,
                'action' => $e->action,
                'record' => $e->record_type
                    ? class_basename($e->record_type).($e->record_id ? ' #'.$e->record_id : '')
                    : null,
                'old_values' => $e->old_values,
                'new_values' => $e->new_values,
                'reason' => $e->reason,
                'ip' => $e->ip,
            ]);

        return Inertia::render('Audit/Trail', ['entries' => $rows]);
    }

    /** Run the hash-chain integrity check — broken chain = tampering. */
    public function verify(): RedirectResponse
    {
        $brokenAt = AuditLogger::verifyChain();

        AuditLogger::record('read', null, module: 'security', pageKey: 'A1.7',
            reason: $brokenAt ? "Integrity check FAILED at entry #{$brokenAt}" : 'Integrity check passed');

        return $brokenAt
            ? back()->with('error', "Integrity check failed — chain broken at entry #{$brokenAt}. A security alert has been raised.")
            : back()->with('success', 'Integrity check passed — the audit chain is intact.');
    }
}
