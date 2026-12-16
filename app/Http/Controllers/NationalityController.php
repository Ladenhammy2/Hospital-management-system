<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Nationality;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.8 — Nationality master; country links to a country-level
 *  location, iso_code is the 2–3 letter ISO code. Shared CRUD lives
 *  in MasterController. */
class NationalityController extends MasterController
{
    protected function modelClass(): string
    {
        return Nationality::class;
    }

    protected function component(): string
    {
        return 'Nationalities';
    }

    protected function routeBase(): string
    {
        return 'masters.nationalities';
    }

    protected function pageKey(): string
    {
        return 'A4.8';
    }

    protected function extraKeys(): array
    {
        return ['country_id', 'iso_code'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $countryExists = Rule::exists('locations', 'id')->where('level', 'country');
        if ($companyId) {
            $countryExists->where('company_id', $companyId);
        }

        return [
            'country_id' => ['required', 'integer', $countryExists],
            'iso_code' => ['required', 'string', 'alpha', 'min:2', 'max:3'],
        ];
    }

    protected function props(): array
    {
        return [
            'countryOptions' => Location::query()->where('active', true)->level('country')
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'country:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['country' => $model->country?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $countryId = null;
        $countryName = trim((string) ($row['country'] ?? ''));

        if ($countryName === '') {
            $errors[] = 'The country field is required.';
        } else {
            $country = Location::query()->level('country')->where('name', $countryName)->first();
            if (! $country) {
                $errors[] = "Unknown country “{$countryName}”.";
            } else {
                $countryId = $country->id;
            }
        }

        return [
            'country_id' => $countryId,
            'iso_code' => strtoupper(trim((string) ($row['iso_code'] ?? ''))) ?: null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Nationality',
            'title' => 'Nationality',
            'description' => 'Patient nationalities linked to countries, with ISO country codes for reporting.',
            'columns' => [
                ['key' => 'country', 'header' => 'Country'],
                ['key' => 'iso_code', 'header' => 'ISO'],
            ],
            'fields' => [
                ['name' => 'country_id', 'label' => 'Country', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'countryOptions', 'span' => 'half'],
                ['name' => 'iso_code', 'label' => 'ISO country code', 'type' => 'text', 'required' => true,
                    'placeholder' => 'e.g. SS, KE, UG', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, country, iso_code, description, display_order, active, facilities',
        ];
    }
}
