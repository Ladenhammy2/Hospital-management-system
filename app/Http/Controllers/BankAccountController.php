<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\GlAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A9.12 — Bank accounts master: company bank accounts mapped to asset
 *  GL accounts (feeds B12.3 supplier payments and B12.4 expense entries). */
class BankAccountController extends MasterController
{
    protected function modelClass(): string
    {
        return BankAccount::class;
    }

    protected function component(): string
    {
        return 'BankAccounts';
    }

    protected function routeBase(): string
    {
        return 'masters.bank-accounts';
    }

    protected function pageKey(): string
    {
        return 'A9.12';
    }

    protected function extraKeys(): array
    {
        return ['bank_name', 'account_number', 'branch_name', 'currency', 'gl_account_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $accExists = Rule::exists('gl_accounts', 'id')->where('type', 'asset');
        if ($companyId) {
            $accExists->where('company_id', $companyId);
        }

        return [
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'branch_name' => ['nullable', 'string', 'max:100'],
            'currency' => ['required', 'string', 'max:3'],
            'gl_account_id' => ['nullable', 'integer', $accExists],
        ];
    }

    protected function props(): array
    {
        return [
            'assetGlAccountOptions' => GlAccount::query()
                ->where('active', true)
                ->where('type', 'asset')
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
            'bank_name' => $model->bank_name,
            'account_number' => $model->account_number,
            'currency' => $model->currency,
            'gl_account' => $model->glAccount?->code,
        ];
    }

    protected function exportColumns(): array
    {
        return ['bank_name', 'account_number', 'branch_name', 'currency', 'gl_account_code'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'bank_name' => $model->bank_name,
            'account_number' => $model->account_number,
            'branch_name' => $model->branch_name,
            'currency' => $model->currency,
            'gl_account_code' => $model->glAccount?->code,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Bank account',
            'title' => 'Bank Accounts',
            'description' => 'A9.12 — Operating and reserve bank accounts. Direct bank receipts, supplier disbursements, and operational expenses reference these accounts.',
            'columns' => [
                ['key' => 'code', 'header' => 'Code'],
                ['key' => 'name', 'header' => 'Account Name'],
                ['key' => 'bank_name', 'header' => 'Bank'],
                ['key' => 'account_number', 'header' => 'Account Number'],
                ['key' => 'currency', 'header' => 'Currency'],
                ['key' => 'gl_account_name', 'header' => 'GL Asset Account'],
            ],
            'fields' => [
                ['name' => 'bank_name', 'label' => 'Bank Institution Name', 'type' => 'text',
                    'placeholder' => 'e.g. KCB Bank, Equity Bank', 'span' => 'half', 'required' => true],
                ['name' => 'account_number', 'label' => 'Bank Account Number', 'type' => 'text',
                    'placeholder' => 'e.g. 1234567890', 'span' => 'half', 'required' => true],
                ['name' => 'branch_name', 'label' => 'Bank Branch Name', 'type' => 'text',
                    'placeholder' => 'e.g. Nairobi Main Branch', 'span' => 'half'],
                ['name' => 'currency', 'label' => 'Currency', 'type' => 'text',
                    'defaultValue' => 'KES', 'span' => 'half', 'required' => true],
                ['name' => 'gl_account_id', 'label' => 'GL Asset Account', 'type' => 'select',
                    'optionsKey' => 'assetGlAccountOptions', 'span' => 'full',
                    'hint' => 'Ledger asset account representing this bank balance'],
            ],
            'importColumns' => 'code, name, bank_name, account_number, branch_name, currency, gl_account_code, description, display_order, active',
        ];
    }
}
