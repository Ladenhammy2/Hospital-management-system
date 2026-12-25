<?php

namespace App\Http\Controllers;

use App\Models\DiscountType;

/** A9.9 — Discount Types & Policies: the named reasons a bill is
 *  discounted (I-5). Names snapshot onto `invoice_discounts.reason`;
 *  the discount itself still rides the Z-4 two-person approval. */
class DiscountTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return DiscountType::class;
    }

    protected function component(): string
    {
        return 'DiscountTypes';
    }

    protected function routeBase(): string
    {
        return 'masters.discount-types';
    }

    protected function pageKey(): string
    {
        return 'A9.9';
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
            'singular' => 'Discount type',
            'title' => 'Discount Types & Policies',
            'description' => 'The named reasons a bill may be discounted — staff, schemes, goodwill, corrections. The discount dialog offers this list; whatever is chosen snapshots onto the discount row and still requires a second approver.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
