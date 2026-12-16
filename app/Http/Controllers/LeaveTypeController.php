<?php

namespace App\Http\Controllers;

use App\Models\Gender;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.7 — Leave type master: leave categories with paid flag,
 *  entitlement and approval/document rules feeding scheduling.
 *  Shared CRUD lives in MasterController. Served under /hr so it
 *  sits inside the HRM dropdown. */
class LeaveTypeController extends MasterController
{
    protected function modelClass(): string
    {
        return LeaveType::class;
    }

    protected function component(): string
    {
        return 'LeaveTypes';
    }

    protected function routeBase(): string
    {
        return 'hr.leave-types';
    }

    protected function pageKey(): string
    {
        return 'A3.7';
    }

    protected function extraKeys(): array
    {
        return [
            'is_paid', 'annual_entitlement_days', 'max_consecutive_days',
            'allow_carry_forward', 'requires_approval', 'requires_document',
            'gender_id',
        ];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $genderExists = Rule::exists('genders', 'id');
        if ($companyId) {
            $genderExists->where('company_id', $companyId);
        }

        return [
            'is_paid' => ['boolean'],
            'annual_entitlement_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'max_consecutive_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'allow_carry_forward' => ['boolean'],
            'requires_approval' => ['boolean'],
            'requires_document' => ['boolean'],
            'gender_id' => ['nullable', 'integer', $genderExists],
        ];
    }

    protected function props(): array
    {
        return [
            'genderOptions' => Gender::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'gender:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'gender_name' => $model->gender?->name ?? 'All staff',
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return ['gender' => $model->gender()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['gender'];
    }

    protected function exportExtras(Model $model): array
    {
        return ['gender' => $model->gender?->name];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $genderId = null;
        $genderName = trim((string) ($row['gender'] ?? ''));

        if ($genderName !== '' && strtolower($genderName) !== 'all staff') {
            $gender = Gender::query()->where('name', $genderName)->first();
            if (! $gender) {
                $errors[] = "Unknown gender “{$genderName}”.";
            } else {
                $genderId = $gender->id;
            }
        }

        $bool = fn (string $key, bool $default) => isset($row[$key]) && trim((string) $row[$key]) !== ''
            ? in_array(strtolower(trim((string) $row[$key])), ['1', 'yes', 'true'], true)
            : $default;

        return [
            'is_paid' => $bool('is_paid', true),
            'annual_entitlement_days' => trim((string) ($row['annual_entitlement_days'] ?? '')) !== ''
                ? (int) $row['annual_entitlement_days'] : null,
            'max_consecutive_days' => trim((string) ($row['max_consecutive_days'] ?? '')) !== ''
                ? (int) $row['max_consecutive_days'] : null,
            'allow_carry_forward' => $bool('allow_carry_forward', false),
            'requires_approval' => $bool('requires_approval', true),
            'requires_document' => $bool('requires_document', false),
            'gender_id' => $genderId,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Leave type',
            'title' => 'Leave Types',
            'description' => 'Leave categories — annual, sick, study, maternity — with paid flag, yearly entitlement and the approval/document rules schedules consult when checking conflicts.',
            'columns' => [
                ['key' => 'is_paid', 'header' => 'Paid', 'type' => 'boolean'],
                ['key' => 'annual_entitlement_days', 'header' => 'Days / yr'],
                ['key' => 'max_consecutive_days', 'header' => 'Max run'],
                ['key' => 'gender_name', 'header' => 'Applies to'],
                ['key' => 'requires_approval', 'header' => 'Approval', 'type' => 'boolean'],
                ['key' => 'requires_document', 'header' => 'Doc req.', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'is_paid', 'label' => 'Paid leave', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Uncheck for unpaid leave (e.g. leave without pay)'],
                ['name' => 'annual_entitlement_days', 'label' => 'Entitlement days / year', 'type' => 'number',
                    'span' => 'half',
                    'hint' => 'Leave blank if the balance is not tracked per year'],
                ['name' => 'max_consecutive_days', 'label' => 'Max consecutive days', 'type' => 'number',
                    'span' => 'half',
                    'hint' => 'Leave blank for no single-stretch cap'],
                ['name' => 'allow_carry_forward', 'label' => 'Carry forward', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Unused balance may roll into the next year'],
                ['name' => 'requires_approval', 'label' => 'Requires approval', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Leave under this type needs sign-off before it counts'],
                ['name' => 'requires_document', 'label' => 'Requires document', 'type' => 'checkbox',
                    'span' => 'half',
                    'hint' => 'Supporting attachment needed (e.g. medical certificate)'],
                ['name' => 'gender_id', 'label' => 'Restricted to', 'type' => 'select',
                    'optionsKey' => 'genderOptions', 'span' => 'half',
                    'hint' => 'Optional applicability (e.g. maternity) — blank for all staff'],
            ],
            'importColumns' => 'code, name, is_paid, annual_entitlement_days, max_consecutive_days, allow_carry_forward, requires_approval, requires_document, gender, description, display_order, active, facilities',
        ];
    }
}
