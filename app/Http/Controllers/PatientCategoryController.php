<?php

namespace App\Http\Controllers;

use App\Models\PatientCategory;
use App\Models\PriceList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.14 — Patient category master: pricing and policy group
 *  (price list, payer type, discount, sponsor/approval flags, banner
 *  colour). Shared CRUD lives in MasterController. */
class PatientCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return PatientCategory::class;
    }

    protected function component(): string
    {
        return 'PatientCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.patient-categories';
    }

    protected function pageKey(): string
    {
        return 'A4.14';
    }

    protected function extraKeys(): array
    {
        return [
            'default_price_list_id', 'payer_type', 'default_discount_pct',
            'margin_percent', 'requires_sponsor', 'requires_approval', 'colour_tag',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $listExists = Rule::exists('price_lists', 'id');
        if ($companyId) {
            $listExists->where('company_id', $companyId);
        }

        return [
            'default_price_list_id' => ['nullable', 'integer', $listExists],
            'payer_type' => ['required', Rule::in(PatientCategory::PAYER_TYPES)],
            'default_discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'margin_percent' => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
            'requires_sponsor' => ['boolean'],
            'requires_approval' => ['boolean'],
            'colour_tag' => ['nullable', Rule::in(PatientCategory::COLOURS)],
        ];
    }

    protected function props(): array
    {
        return [
            'priceListOptions' => PriceList::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'priceList:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['price_list' => $model->priceList?->name];
    }

    protected function auditExtras(Model $model): array
    {
        // Fresh query — the cached relation is stale right after the
        // FK changed in the same update() call.
        return ['price_list' => $model->priceList()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['price_list'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['price_list' => $model->priceList?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $listId = null;
        $listName = trim((string) ($row['price_list'] ?? ''));

        if ($listName !== '') {
            $list = PriceList::query()->where('name', $listName)->first();
            if (! $list) {
                $errors[] = "Unknown price list “{$listName}”.";
            } else {
                $listId = $list->id;
            }
        }

        $discount = trim((string) ($row['default_discount_pct'] ?? ''));
        $margin = trim((string) ($row['margin_percent'] ?? ''));

        return [
            'default_price_list_id' => $listId,
            'payer_type' => strtolower(trim((string) ($row['payer_type'] ?? ''))) ?: null,
            'default_discount_pct' => $discount === '' ? 0 : $discount,
            'margin_percent' => $margin === '' ? null : $margin,
            'requires_sponsor' => ! in_array(
                strtolower(trim((string) ($row['requires_sponsor'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
            'requires_approval' => ! in_array(
                strtolower(trim((string) ($row['requires_approval'] ?? '0'))),
                ['0', 'no', 'false', ''], true
            ),
            'colour_tag' => strtolower(trim((string) ($row['colour_tag'] ?? ''))) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Patient category',
            'title' => 'Patient Categories',
            'description' => 'The group a patient belongs to for pricing and policy: price list, payer type, discount, sponsor and approval flags, banner colour.',
            'columns' => [
                ['key' => 'price_list', 'header' => 'Price list'],
                ['key' => 'payer_type', 'header' => 'Payer', 'type' => 'level'],
                ['key' => 'default_discount_pct', 'header' => 'Discount %'],
                ['key' => 'margin_percent', 'header' => 'Margin %'],
                ['key' => 'requires_sponsor', 'header' => 'Sponsor', 'type' => 'boolean'],
                ['key' => 'requires_approval', 'header' => 'Approval', 'type' => 'boolean'],
                ['key' => 'colour_tag', 'header' => 'Banner', 'type' => 'colour'],
            ],
            'fields' => [
                ['name' => 'payer_type', 'label' => 'Payer type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'self', 'name' => 'Self'],
                        ['id' => 'employer', 'name' => 'Employer'],
                        ['id' => 'insurer', 'name' => 'Insurer'],
                        ['id' => 'government', 'name' => 'Government'],
                        ['id' => 'charity', 'name' => 'Charity'],
                    ],
                    'span' => 'half'],
                ['name' => 'default_price_list_id', 'label' => 'Default price list', 'type' => 'select',
                    'optionsKey' => 'priceListOptions', 'span' => 'half',
                    'hint' => 'Bills for this category price from this list'],
                ['name' => 'default_discount_pct', 'label' => 'Default discount %', 'type' => 'number',
                    'placeholder' => '0 – 100', 'span' => 'half'],
                ['name' => 'margin_percent', 'label' => 'Drug margin %', 'type' => 'number', 'step' => 'any',
                    'placeholder' => 'e.g. 15', 'span' => 'half',
                    'hint' => 'Markup tier for A8.24 drug pricing — overrides a product\'s own margin when pricing for this category'],
                ['name' => 'colour_tag', 'label' => 'Banner colour', 'type' => 'select',
                    'options' => [
                        ['id' => 'gray', 'name' => 'Gray'],
                        ['id' => 'blue', 'name' => 'Blue'],
                        ['id' => 'green', 'name' => 'Green'],
                        ['id' => 'amber', 'name' => 'Amber'],
                        ['id' => 'red', 'name' => 'Red'],
                        ['id' => 'purple', 'name' => 'Purple'],
                    ],
                    'span' => 'half',
                    'hint' => 'Colour strip on the patient banner'],
                ['name' => 'requires_sponsor', 'label' => 'Requires sponsor', 'type' => 'checkbox',
                    'hint' => 'Registration must attach a sponsor or insurer', 'span' => 'inline'],
                ['name' => 'requires_approval', 'label' => 'Requires approval', 'type' => 'checkbox',
                    'hint' => 'Changing a patient into this category needs sign-off', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, price_list, payer_type, default_discount_pct, margin_percent, requires_sponsor, requires_approval, colour_tag, description, display_order, active, facilities',
        ];
    }
}
