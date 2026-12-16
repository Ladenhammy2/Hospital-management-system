<?php

namespace App\Http\Controllers;

use App\Models\RelationshipType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A4.12 — Relationship type master; inverse_id pairs Parent↔Child.
 *  Shared CRUD lives in MasterController. */
class RelationshipTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return RelationshipType::class;
    }

    protected function component(): string
    {
        return 'RelationshipTypes';
    }

    protected function routeBase(): string
    {
        return 'masters.relationship-types';
    }

    protected function pageKey(): string
    {
        return 'A4.12';
    }

    protected function extraKeys(): array
    {
        return ['inverse_id', 'can_be_nok', 'can_be_guarantor'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $inverseExists = Rule::exists('relationship_types', 'id');
        if ($companyId) {
            $inverseExists->where('company_id', $companyId);
        }

        return [
            'inverse_id' => ['nullable', 'integer', $inverseExists, Rule::notIn(array_filter([$ignoreId]))],
            'can_be_nok' => ['boolean'],
            'can_be_guarantor' => ['boolean'],
        ];
    }

    protected function props(): array
    {
        return [
            'relationshipOptions' => RelationshipType::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'inverse:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return ['inverse' => $model->inverse?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $inverseId = null;
        $inverseName = trim((string) ($row['inverse'] ?? ''));

        if ($inverseName !== '') {
            $inverse = RelationshipType::where('name', $inverseName)->first();
            if (! $inverse) {
                $errors[] = "Unknown inverse relationship “{$inverseName}”.";
            } else {
                $inverseId = $inverse->id;
            }
        }

        $bool = fn (string $key) => ! in_array(
            strtolower(trim((string) ($row[$key] ?? '0'))), ['0', 'no', 'false', ''], true
        );

        return [
            'inverse_id' => $inverseId,
            'can_be_nok' => $bool('can_be_nok'),
            'can_be_guarantor' => $bool('can_be_guarantor'),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Relationship type',
            'title' => 'Relationship Types',
            'description' => 'Patient-to-contact relationships: Spouse, Parent, Child, Sibling, Guardian, Friend — with inverse pairs.',
            'columns' => [
                ['key' => 'inverse', 'header' => 'Inverse'],
                ['key' => 'can_be_nok', 'header' => 'Next of kin', 'type' => 'boolean'],
                ['key' => 'can_be_guarantor', 'header' => 'Guarantor', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'inverse_id', 'label' => 'Inverse relationship', 'type' => 'select',
                    'optionsKey' => 'relationshipOptions', 'hint' => 'e.g. Parent is the inverse of Child', 'span' => 'half'],
                ['name' => 'can_be_nok', 'label' => 'Can be next of kin', 'type' => 'checkbox',
                    'hint' => 'Offered as next-of-kin at registration', 'span' => 'inline'],
                ['name' => 'can_be_guarantor', 'label' => 'Can be guarantor', 'type' => 'checkbox',
                    'hint' => 'Offered as guarantor on billing', 'span' => 'inline'],
            ],
            'importColumns' => 'code, name, inverse, can_be_nok, can_be_guarantor, description, display_order, active, facilities',
        ];
    }
}
