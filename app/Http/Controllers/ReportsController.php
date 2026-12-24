<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Reporting hub — GET /reports. A permission-free catalog shell (same
 *  precedent as My Payslips): the controller filters config/reports.php
 *  to the entries the actor can `view`, and each underlying report route
 *  keeps its own `permission:{key},view` middleware. */
class ReportsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $visible = collect(config('reports.entries'))
            ->filter(fn (array $entry) => $user->hasPermission($entry['key'], 'view'));

        $groups = collect(config('reports.groups'))
            ->map(fn (string $label) => [
                'label' => $label,
                'entries' => $visible->where('group', $label)->values(),
            ])
            ->filter(fn (array $group) => $group['entries']->isNotEmpty())
            ->values();

        return Inertia::render('Reports/Index', ['groups' => $groups]);
    }
}
