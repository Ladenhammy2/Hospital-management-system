<?php

namespace App\Http\Controllers;

use App\Models\ReferralSource;
use Illuminate\Validation\Rule;

/** A4.15 — Referral source master: how the patient came to the
 *  hospital. Shared CRUD lives in MasterController. */
class ReferralSourceController extends MasterController
{
    protected function modelClass(): string
    {
        return ReferralSource::class;
    }

    protected function component(): string
    {
        return 'ReferralSources';
    }

    protected function routeBase(): string
    {
        return 'masters.referral-sources';
    }

    protected function pageKey(): string
    {
        return 'A4.15';
    }

    protected function extraKeys(): array
    {
        return ['source_type', 'requires_referral_document'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'source_type' => ['required', Rule::in(ReferralSource::SOURCE_TYPES)],
            'requires_referral_document' => ['boolean'],
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        return [
            'source_type' => strtolower(trim((string) ($row['source_type'] ?? $row['type'] ?? ''))) ?: null,
            'requires_referral_document' => ! in_array(
                strtolower(trim((string) ($row['requires_referral_document'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Referral source',
            'title' => 'Referral Sources',
            'description' => 'How the patient came to the hospital: self, facility, doctor, NGO, community health worker, police, other.',
            'columns' => [
                ['key' => 'source_type', 'header' => 'Source type'],
                ['key' => 'requires_referral_document', 'header' => 'Needs document', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'source_type', 'label' => 'Source type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'self', 'name' => 'Self'],
                        ['id' => 'facility', 'name' => 'Facility'],
                        ['id' => 'doctor', 'name' => 'Doctor'],
                        ['id' => 'ngo', 'name' => 'NGO'],
                        ['id' => 'chw', 'name' => 'Community health worker'],
                        ['id' => 'police', 'name' => 'Police'],
                        ['id' => 'other', 'name' => 'Other'],
                    ],
                    'span' => 'half'],
                ['name' => 'requires_referral_document', 'label' => 'Requires referral document', 'type' => 'checkbox',
                    'hint' => 'Registration asks for the referral letter', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, source_type, requires_referral_document, description, display_order, active, facilities',
        ];
    }
}
