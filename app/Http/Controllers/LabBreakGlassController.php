<?php

namespace App\Http\Controllers;

use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\AuditLogger;
use App\Support\RestrictedLab;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** S-10 — break-glass: emergency read of ONE restricted lab record.
 *  The grant needs a reason, is audited as `BREAK-GLASS`, raises a
 *  security_alerts row for the security officer, and lives in the
 *  session for 15 minutes against exactly this record — every other
 *  restricted record still asks for its own reason. It unlocks the
 *  sensitivity class only: the target page's own permission is still
 *  required, and write endpoints refuse break-glass users outright. */
class LabBreakGlassController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'target' => ['required', Rule::in(['item', 'result'])],
            'id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:300'],
        ]);

        $user = $request->user();
        $target = $data['target'];

        // The class grant never unlocks the PAGE — the actor still
        // needs a lab view cap on the surface the record lives on.
        $pageKey = $target === 'item' ? 'B6.5' : 'B6.6';
        if (! $user->hasPermission($pageKey, 'view')
            && ! ($target === 'result' && $user->hasPermission('B6.7', 'view'))) {
            AuditLogger::denied('B6.R', 'view', $user);
            abort(403);
        }

        // Scope + existence: a foreign or non-restricted record is a
        // plain 404 (S-5 — don't leak what it is).
        $model = $target === 'item'
            ? LabOrderItem::whereKey($data['id'])->first()
            : LabResult::whereKey($data['id'])->first();
        $test = $target === 'item' ? $model?->test : $model?->orderItem?->test;

        if (! $model || ! $test?->restricted) {
            throw ValidationException::withMessages([
                'id' => 'Nothing restricted to open — break-glass only applies to restricted records.',
            ]);
        }

        RestrictedLab::grantBreakGlass($target, (int) $data['id'], trim($data['reason']), $user);

        return back()->with('success',
            'Break-glass opened for '.RestrictedLab::GRANT_TTL_MINUTES
                .' minutes — read-only, fully logged, the security officer is alerted.');
    }
}
