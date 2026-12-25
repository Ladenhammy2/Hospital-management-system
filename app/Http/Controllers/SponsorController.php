<?php

namespace App\Http\Controllers;

use App\Models\PriceList;
use App\Models\Sponsor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** B1.8 — sponsor/insurer registry: the organisations that pay for
 *  care. Standard master CRUD via MasterController; patient links live
 *  on the patient-side page (PatientSponsorController). */
class SponsorController extends MasterController
{
    protected function modelClass(): string
    {
        return Sponsor::class;
    }

    protected function component(): string
    {
        return 'Sponsors';
    }

    protected function routeBase(): string
    {
        return 'masters.sponsors';
    }

    protected function pageKey(): string
    {
        return 'B1.8';
    }

    protected function extraKeys(): array
    {
        return [
            'sponsor_type', 'contact_person', 'contact_phone',
            'contact_email', 'default_price_list_id', 'requires_preauth', 'copay_pct',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $listExists = Rule::exists('price_lists', 'id');
        if ($companyId) {
            $listExists->where('company_id', $companyId);
        }

        return [
            'sponsor_type' => ['required', Rule::in(Sponsor::TYPES)],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'default_price_list_id' => ['nullable', 'integer', $listExists],
            'requires_preauth' => ['boolean'],
            'copay_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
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

    protected function indexCounts(): array
    {
        return ['patientLinks'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'price_list' => $model->priceList?->name,
            'linked_patients' => $model->patient_links_count ?? 0,
        ];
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

        return [
            'sponsor_type' => strtolower(trim((string) ($row['sponsor_type'] ?? ''))) ?: null,
            'contact_person' => trim((string) ($row['contact_person'] ?? '')) ?: null,
            'contact_phone' => trim((string) ($row['contact_phone'] ?? '')) ?: null,
            'contact_email' => trim((string) ($row['contact_email'] ?? '')) ?: null,
            'default_price_list_id' => $listId,
            'requires_preauth' => ! in_array(
                strtolower(trim((string) ($row['requires_preauth'] ?? '0'))),
                ['0', 'no', 'false', ''], true),
            'copay_pct' => trim((string) ($row['copay_pct'] ?? '')) !== ''
                ? trim((string) $row['copay_pct']) : null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Sponsor',
            'title' => 'Sponsors & Insurers',
            'description' => 'Organisations that pay for care — insurers, employers, government schemes, charities. Patients link to them under their patient record.',
            'columns' => [
                ['key' => 'sponsor_type', 'header' => 'Type', 'type' => 'level'],
                ['key' => 'requires_preauth', 'header' => 'Pre-auth', 'type' => 'boolean'],
                ['key' => 'copay_pct', 'header' => 'Co-pay %'],
                ['key' => 'price_list', 'header' => 'Price list'],
                ['key' => 'contact_person', 'header' => 'Contact'],
                ['key' => 'linked_patients', 'header' => 'Patients'],
            ],
            'fields' => [
                ['name' => 'sponsor_type', 'label' => 'Type', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'insurer', 'name' => 'Insurer'],
                        ['id' => 'employer', 'name' => 'Employer'],
                        ['id' => 'government', 'name' => 'Government'],
                        ['id' => 'charity', 'name' => 'Charity'],
                    ],
                    'span' => 'half'],
                ['name' => 'default_price_list_id', 'label' => 'Default price list', 'type' => 'select',
                    'optionsKey' => 'priceListOptions', 'span' => 'half',
                    'hint' => 'Bills for covered patients price from this list'],
                ['name' => 'contact_person', 'label' => 'Contact person', 'span' => 'half'],
                ['name' => 'contact_phone', 'label' => 'Contact phone', 'span' => 'half'],
                ['name' => 'contact_email', 'label' => 'Contact email', 'type' => 'email', 'span' => 'half'],
                ['name' => 'copay_pct', 'label' => 'Default co-pay %', 'type' => 'number', 'step' => 'any',
                    'placeholder' => '0 – 100', 'span' => 'half',
                    'hint' => 'A9.20 — the share members pay out of pocket; a coverage link may override it'],
                ['name' => 'requires_preauth', 'label' => 'Claims need pre-authorization', 'type' => 'checkbox',
                    'hint' => 'When armed, claim submission refuses without a covering approved pre-auth (B11.1)'],
            ],
            'importColumns' => 'code, name, sponsor_type, requires_preauth, copay_pct, contact_person, contact_phone, contact_email, price_list, description, display_order, active, facilities',
        ];
    }
}
