<?php

namespace App\Http\Controllers;

use App\Models\CashierCounter;

/** A9.11 — Cashier Counters: the named tills/desks a B9.8 shift opens
 *  at. The open-shift dialog offers this list; the chosen name
 *  snapshots onto `cashier_shifts.counter` (D-8). */
class CashierCounterController extends MasterController
{
    protected function modelClass(): string
    {
        return CashierCounter::class;
    }

    protected function component(): string
    {
        return 'CashierCounters';
    }

    protected function routeBase(): string
    {
        return 'masters.cashier-counters';
    }

    protected function pageKey(): string
    {
        return 'A9.11';
    }

    protected function extraKeys(): array
    {
        return [];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Cashier counter',
            'title' => 'Cashier Counters',
            'description' => 'Named tills and desks — main counter, pharmacy till, reception desk. The shift-open dialog offers this list; a counter a shift cites can only be deactivated.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
