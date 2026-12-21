<?php

namespace App\Http\Controllers;

use App\Models\ReferralReason;

/** A5.14 — Referral Reasons: the standardized vocabulary the B5.10
 *  letter links (free-text stays available for detail). */
class ReferralReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return ReferralReason::class;
    }

    protected function component(): string
    {
        return 'ReferralReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.referral-reasons';
    }

    protected function pageKey(): string
    {
        return 'A5.14';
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
            'singular' => 'Referral reason',
            'title' => 'Referral Reasons',
            'description' => 'Standardized reasons for referring a patient — specialist opinion, investigation unavailable, further management.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
