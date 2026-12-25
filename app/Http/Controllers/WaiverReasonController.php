<?php

namespace App\Http\Controllers;

use App\Models\WaiverReason;

/** A9.10 — Waiver / Exemption Reasons: why a charge is written down to
 *  zero (I-5). `requires_approval` marks reasons that must always ride
 *  the Z-4 approval — every waiver is two-person-approved today, so the
 *  flag documents policy; it never creates a bypass. */
class WaiverReasonController extends MasterController
{
    protected function modelClass(): string
    {
        return WaiverReason::class;
    }

    protected function component(): string
    {
        return 'WaiverReasons';
    }

    protected function routeBase(): string
    {
        return 'masters.waiver-reasons';
    }

    protected function pageKey(): string
    {
        return 'A9.10';
    }

    protected function extraKeys(): array
    {
        return ['requires_approval'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'requires_approval' => ['boolean'],
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'requires_approval' => ! in_array(
                strtolower(trim((string) ($row['requires_approval'] ?? '1'))),
                ['0', 'no', 'false'], true
            ),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Waiver reason',
            'title' => 'Waiver / Exemption Reasons',
            'description' => 'Why a charge is waived entirely — hardship, staff exemption, clinical write-off. Chosen reasons snapshot onto the waiver row; "requires approval" documents which reasons must always carry a second approver (all waivers already do).',
            'columns' => [
                ['key' => 'requires_approval', 'header' => 'Needs approval', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'requires_approval', 'label' => 'Always requires a second approver', 'type' => 'checkbox',
                    'default' => true,
                    'hint' => 'Every waiver already requires approval today — this flag documents policy for any future fast path', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, description, display_order, active, requires_approval, facilities',
        ];
    }
}
