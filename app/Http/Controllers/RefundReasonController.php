<?php

namespace App\Http\Controllers;

use App\Models\RefundReason;

/** A9.16 — Refund Reasons: why collected money goes back to the payer
 *  (I-5). Names snapshot onto `refunds.reason` at the B9.7 till. */
class RefundReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return RefundReason::class;
    }

    protected function component(): string
    {
        return 'RefundReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.refund-reasons';
    }

    protected function pageKey(): string
    {
        return 'A9.16';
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
            'singular' => 'Refund reason',
            'title' => 'Refund Reasons',
            'description' => 'Why collected money is returned — overpayment, service not rendered, billed in error. The refund dialog offers this list; whatever is chosen snapshots onto the refund row.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
