<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\VendorCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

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
        return ['vendor_category_id', 'contact_person', 'phone', 'email', 'address'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'vendor_category_id' => ['nullable', 'integer',
                Rule::exists('vendor_categories', 'id')->where('company_id', $companyId)],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function props(): array
    {
        return [
            'vendorCategoryOptions' => VendorCategory::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return array_merge(parent::indexRelations(), ['vendorCategory:id,name']);
    }

    protected function rowLabels(Model $model): array
    {
        return ['vendor_category' => $model->vendorCategory?->name];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Supplier',
            'title' => 'Suppliers / Vendors',
            'description' => 'Who the pharmacy buys stock from — stamped on each batch receipt.',
            'columns' => [
                ['key' => 'vendor_category', 'header' => 'Category'],
                ['key' => 'contact_person', 'header' => 'Contact'],
                ['key' => 'phone', 'header' => 'Phone'],
                ['key' => 'email', 'header' => 'Email'],
            ],
            'fields' => [
                ['name' => 'vendor_category_id', 'label' => 'Vendor category', 'type' => 'select',
                    'optionsKey' => 'vendorCategoryOptions', 'span' => 'half'],
                ['name' => 'contact_person', 'label' => 'Contact person', 'type' => 'text', 'span' => 'half'],
                ['name' => 'phone', 'label' => 'Phone', 'type' => 'text', 'span' => 'half'],
                ['name' => 'email', 'label' => 'Email', 'type' => 'text', 'span' => 'half'],
                ['name' => 'address', 'label' => 'Address', 'type' => 'text', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, description, display_order, active, vendor_category, contact_person, phone, email, address, facilities',
        ];
    }

    /** CSV import resolves the category by name. */
    protected function importExtras(array $row, array &$errors): array
    {
        $name = trim((string) ($row['vendor_category'] ?? ''));
        $catId = null;
        if ($name !== '') {
            $catId = VendorCategory::where('name', $name)->value('id');
            if (! $catId) {
                $errors[] = "Unknown vendor category “{$name}”.";
            }
        }

        return ['vendor_category_id' => $catId];
    }
}
