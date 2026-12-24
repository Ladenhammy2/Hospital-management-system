<?php

namespace App\Http\Controllers;

use App\Models\GlAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A9.13 — Chart of accounts master: assets, liabilities, equity,
 *  revenue, and expenses. System accounts have immutable codes (M-3). */
class GlAccountController extends MasterController
{
    protected function modelClass(): string
    {
        return GlAccount::class;
    }

    protected function component(): string
    {
        return 'GlAccounts';
    }

    protected function routeBase(): string
    {
        return 'masters.gl-accounts';
    }

    protected function pageKey(): string
    {
        return 'A9.13';
    }

    protected function extraKeys(): array
    {
        return ['type', 'parent_id', 'is_system'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('gl_accounts', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
        }

        return [
            'type' => ['required', 'string', Rule::in(GlAccount::TYPES)],
            'parent_id' => array_filter(['nullable', 'integer', $parentExists,
                $ignoreId ? Rule::notIn([$ignoreId]) : null]),
            'is_system' => ['nullable', 'boolean'],
        ];
    }

    protected function props(): array
    {
        return [
            'typeOptions' => [
                ['id' => 'asset', 'name' => 'Asset (Normal: Debit)'],
                ['id' => 'liability', 'name' => 'Liability (Normal: Credit)'],
                ['id' => 'equity', 'name' => 'Equity (Normal: Credit)'],
                ['id' => 'revenue', 'name' => 'Revenue (Normal: Credit)'],
                ['id' => 'expense', 'name' => 'Expense (Normal: Debit)'],
            ],
            'parentAccountOptions' => GlAccount::query()->where('active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn ($a) => ['id' => $a->id, 'name' => "{$a->code} - {$a->name}"]),
        ];
    }

    protected function indexRelations(): array
    {
        return ['parent:id,code,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'parent_name' => $model->parent ? "{$model->parent->code} - {$model->parent->name}" : null,
            'type_label' => ucfirst($model->type),
            'normal_side' => ucfirst($model->normalSide()),
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'type' => $model->type,
            'parent' => $model->parent?->code,
            'is_system' => $model->is_system,
        ];
    }

    protected function exportColumns(): array
    {
        return ['type', 'parent_code', 'is_system'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'type' => $model->type,
            'parent_code' => $model->parent?->code,
            'is_system' => $model->is_system ? 'yes' : 'no',
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'GL Account',
            'title' => 'Chart of Accounts',
            'description' => 'A9.13 — The General Ledger accounts structure. System accounts anchor automated operational postings.',
            'columns' => [
                ['key' => 'code', 'header' => 'Account Code'],
                ['key' => 'name', 'header' => 'Account Name'],
                ['key' => 'type_label', 'header' => 'Type'],
                ['key' => 'normal_side', 'header' => 'Normal Side'],
                ['key' => 'parent_name', 'header' => 'Parent Account'],
                ['key' => 'is_system', 'header' => 'System', 'render' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'type', 'label' => 'Account Type', 'type' => 'select',
                    'optionsKey' => 'typeOptions', 'span' => 'half', 'required' => true],
                ['name' => 'parent_id', 'label' => 'Parent Account', 'type' => 'select',
                    'optionsKey' => 'parentAccountOptions', 'span' => 'half',
                    'hint' => 'Optional summary grouping account'],
            ],
            'importColumns' => 'code, name, type, parent_code, description, display_order, active',
        ];
    }
}
