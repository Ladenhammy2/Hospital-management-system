<?php

namespace App\Http\Controllers;

use App\Models\Supplier;

/** A8.14 — Suppliers / Vendors: provenance for pharmacy batch
 *  receipts. Shared with B10 purchase orders later. */
class SupplierController extends MasterController
{
    protected function modelClass(): string
    {
        return Supplier::class;
    }

    protected function component(): string
    {
        return 'Suppliers';
    }

    protected function routeBase(): string
    {
        return 'masters.suppliers';
    }

    protected function pageKey(): string
    {
        return 'A8.14';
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
            'singular' => 'Supplier',
            'title' => 'Suppliers / Vendors',
            'description' => 'Who the pharmacy buys stock from — stamped on each batch receipt.',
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
