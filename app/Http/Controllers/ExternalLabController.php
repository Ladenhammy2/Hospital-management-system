<?php

namespace App\Http\Controllers;

use App\Models\ExternalLab;

/** A6.18 — external / referral labs: the laboratories the B6.11
 *  send-out flow targets. Picking one links the referral (aggregable
 *  tracking) and snapshots its name into `referred_to`; the free-text
 *  field stays as the one-off fallback. A lab already cited by a
 *  referral is never deleted — deactivate (D-7).
 *  Shared CRUD lives in MasterController. */
class ExternalLabController extends MasterController
{
    protected function modelClass(): string
    {
        return ExternalLab::class;
    }

    protected function component(): string
    {
        return 'ExternalLabs';
    }

    protected function routeBase(): string
    {
        return 'masters.external-labs';
    }

    protected function pageKey(): string
    {
        return 'A6.18';
    }

    protected function extraKeys(): array
    {
        return ['contact_person', 'phone', 'email', 'address'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'External lab',
            'title' => 'External / Referral Labs',
            'description' => 'Laboratories the send-out flow (B6.11) refers to — picking one links the referral and snapshots its name.',
            'columns' => [
                ['key' => 'contact_person', 'header' => 'Contact'],
                ['key' => 'phone', 'header' => 'Phone'],
                ['key' => 'email', 'header' => 'Email'],
            ],
            'fields' => [
                ['name' => 'contact_person', 'label' => 'Contact person', 'type' => 'text', 'span' => 'half'],
                ['name' => 'phone', 'label' => 'Phone', 'type' => 'text', 'span' => 'half'],
                ['name' => 'email', 'label' => 'Email', 'type' => 'text', 'span' => 'half'],
                ['name' => 'address', 'label' => 'Address', 'type' => 'text', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, description, display_order, active, contact_person, phone, email, address, facilities',
        ];
    }
}
