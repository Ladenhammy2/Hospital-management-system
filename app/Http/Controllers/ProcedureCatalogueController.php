<?php

namespace App\Http\Controllers;

use App\Models\Procedure;
use Illuminate\Validation\Rule;

/** A5.6 — Procedure Catalogue: what B5.9 procedure orders pick from.
 *  Category groups the list; the theatre/consent flags route the
 *  fulfilment work; `price` seeds the F-3 charge. */
class ProcedureCatalogueController extends MasterController
{
    protected function modelClass(): string
    {
        return Procedure::class;
    }

    protected function component(): string
    {
        return 'ProcedureCatalogue';
    }

    protected function routeBase(): string
    {
        return 'masters.procedure-catalogue';
    }

    protected function pageKey(): string
    {
        return 'A5.6';
    }

    protected function extraKeys(): array
    {
        return ['category', 'theatre_required', 'consent_required', 'duration_minutes', 'price'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'category' => ['nullable', Rule::in(Procedure::CATEGORIES)],
            'theatre_required' => ['boolean'],
            'consent_required' => ['boolean'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    protected function rowLabels(\Illuminate\Database\Eloquent\Model $model): array
    {
        return [
            'duration' => $model->duration_minutes ? "{$model->duration_minutes} min" : null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Procedure',
            'title' => 'Procedure Catalogue',
            'description' => 'Procedures orderable from the consultation — theatre and consent flags route the fulfilment work.',
            'columns' => [
                ['key' => 'category', 'header' => 'Category'],
                ['key' => 'theatre_required', 'header' => 'Theatre', 'type' => 'boolean'],
                ['key' => 'consent_required', 'header' => 'Consent', 'type' => 'boolean'],
                ['key' => 'duration', 'header' => 'Duration'],
                ['key' => 'price', 'header' => 'Price', 'type' => 'money'],
            ],
            'fields' => [
                ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'span' => 'half',
                    'options' => collect(Procedure::CATEGORIES)
                        ->map(fn ($c) => ['id' => $c, 'name' => ucwords(str_replace('_', ' ', $c))])->all()],
                ['name' => 'duration_minutes', 'label' => 'Duration (minutes)', 'type' => 'number', 'span' => 'half'],
                ['name' => 'price', 'label' => 'List price', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Seeds the invoice line when the order bills'],
                ['name' => 'theatre_required', 'label' => 'Requires theatre', 'type' => 'checkbox'],
                ['name' => 'consent_required', 'label' => 'Requires consent', 'type' => 'checkbox',
                    'hint' => 'Consent documentation before the procedure starts'],
            ],
            'importColumns' => 'code, name, description, category, theatre_required, consent_required, duration_minutes, price, display_order, active, facilities',
        ];
    }
}
