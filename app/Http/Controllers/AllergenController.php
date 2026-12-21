<?php

namespace App\Http\Controllers;

use App\Models\Allergen;
use Illuminate\Validation\Rule;

/** A5.7 — Allergy types and allergens master: the substances the
 *  B5.5 list records reactions to. `category` matters clinically —
 *  drug allergies are the class the C-2 prescription check fires
 *  on. Shared CRUD lives in MasterController. */
class AllergenController extends MasterController
{
    protected function modelClass(): string
    {
        return Allergen::class;
    }

    protected function component(): string
    {
        return 'Allergens';
    }

    protected function routeBase(): string
    {
        return 'masters.allergens';
    }

    protected function pageKey(): string
    {
        return 'A5.7';
    }

    protected function extraKeys(): array
    {
        return ['category'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'category' => ['required', Rule::in(Allergen::CATEGORIES)],
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Allergen',
            'title' => 'Allergy Types and Allergens',
            'description' => 'Substances patients can react to — drug allergies drive the prescription safety check.',
            'columns' => [
                ['key' => 'category', 'header' => 'Category'],
            ],
            'fields' => [
                ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'drug', 'name' => 'Drug'],
                        ['id' => 'food', 'name' => 'Food'],
                        ['id' => 'environment', 'name' => 'Environmental'],
                        ['id' => 'contact', 'name' => 'Contact'],
                        ['id' => 'other', 'name' => 'Other'],
                    ], 'span' => 'half',
                    'hint' => 'Drug allergies feed the prescription safety check'],
            ],
            'importColumns' => 'code, name, description, display_order, active, category, facilities',
        ];
    }
}
