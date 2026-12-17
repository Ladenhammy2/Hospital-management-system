<?php

namespace App\Http\Controllers;

use App\Models\DiagnosisCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A5.5 — Diagnosis Catalogue (ICD): the coded vocabulary B5.4
 *  records diagnoses against. `notifiable` marks codes that trigger
 *  the C-7 surveillance flag. Shared CRUD lives in MasterController. */
class DiagnosisCodeController extends MasterController
{
    protected function modelClass(): string
    {
        return DiagnosisCode::class;
    }

    protected function component(): string
    {
        return 'DiagnosisCodes';
    }

    protected function routeBase(): string
    {
        return 'masters.diagnosis-codes';
    }

    protected function pageKey(): string
    {
        return 'A5.5';
    }

    protected function extraKeys(): array
    {
        return ['notifiable'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return ['notifiable' => ['boolean']];
    }

    /** ICD-10 codes carry a dot (J06.9) — widen the shared alpha_dash
     *  for this master only (covers store/update AND CSV import). */
    protected function commonRules(?int $companyId, ?int $ignoreId = null): array
    {
        $rules = parent::commonRules($companyId, $ignoreId);

        $uniqueCode = Rule::unique('diagnosis_codes', 'code');
        if ($companyId) {
            $uniqueCode->where('company_id', $companyId);
        }
        if ($ignoreId) {
            $uniqueCode->ignore($ignoreId);
        }

        $rules['code'] = ['required', 'string', 'regex:/^[A-Za-z0-9.\-]+$/', 'max:30', $uniqueCode];

        return $rules;
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Diagnosis code',
            'title' => 'Diagnosis Catalogue (ICD)',
            'description' => 'ICD-10 codes the consultation records diagnoses against — notifiable codes feed the surveillance workflow.',
            'columns' => [
                ['key' => 'notifiable', 'header' => 'Notifiable', 'type' => 'boolean'],
            ],
            'fields' => [
                ['name' => 'notifiable', 'label' => 'Notifiable disease (surveillance)', 'type' => 'checkbox',
                    'hint' => 'Diagnoses against this code are flagged for the surveillance workflow'],
            ],
            'importColumns' => 'code, name, description, display_order, active, notifiable, facilities',
        ];
    }
}
