<?php

namespace App\Http\Controllers;

use App\Models\ExpenseCategory;
use App\Models\GlAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A9.15 — Expense categories master: classifies operational expenses and
 *  maps each to an expense GL account (feeds B12.4). */
class ExpenseCategoryController extends MasterController
{
    protected function modelClass(): string
    {
        return ExpenseCategory::class;
    }

    protected function component(): string
    {
        return 'ExpenseCategories';
    }

    protected function routeBase(): string
    {
        return 'masters.expense-categories';
    }

    protected function pageKey(): string
    {
        return 'A9.15';
    }

    protected function extraKeys(): array
    {
        return ['gl_account_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $accExists = Rule::exists('gl_accounts', 'id')->where('type', 'expense');
        if ($companyId) {
            $accExists->where('company_id', $companyId);
        }

        return [
            'gl_account_id' => ['nullable', 'integer', $accExists],
        ];
    }

    protected function props(): array
    {
        return [
            'expenseGlAccountOptions' => GlAccount::query()
                ->where('active', true)
                ->where('type', 'expense')
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn ($a) => ['id' => $a->id, 'name' => "{$a->code} - {$a->name}"]),
        ];
    }

    protected function indexRelations(): array
    {
        return ['glAccount:id,code,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'gl_account_name' => $model->glAccount ? "{$model->glAccount->code} - {$model->glAccount->name}" : null,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'gl_account' => $model->glAccount?->code,
        ];
    }

    protected function exportColumns(): array
    {
        return ['gl_account_code'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'gl_account_code' => $model->glAccount?->code,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Expense category',
            'title' => 'Expense Categories',
            'description' => 'A9.15 — Classification for petty cash, vendor expenses, and operating overheads. Each category routes expenses to its corresponding GL expense account.',
            'columns' => [
                ['key' => 'code', 'header' => 'Category Code'],
                ['key' => 'name', 'header' => 'Category Name'],
                ['key' => 'gl_account_name', 'header' => 'GL Expense Account'],
            ],
            'fields' => [
                ['name' => 'gl_account_id', 'label' => 'GL Expense Account', 'type' => 'select',
                    'optionsKey' => 'expenseGlAccountOptions', 'span' => 'full',
                    'hint' => 'Expense postings in this category debit this account'],
            ],
            'importColumns' => 'code, name, gl_account_code, description, display_order, active',
        ];
    }
}
