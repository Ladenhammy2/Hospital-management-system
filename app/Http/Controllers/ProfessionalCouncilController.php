<?php

namespace App\Http\Controllers;

use App\Models\ProfessionalCouncil;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.10 — Professional councils / registration bodies: the licensing
 *  authorities doctor profiles cite for their registration number.
 *  Shared CRUD lives in MasterController. Served under /doctors. */
class ProfessionalCouncilController extends MasterController
{
    protected function modelClass(): string
    {
        return ProfessionalCouncil::class;
    }

    protected function component(): string
    {
        return 'ProfessionalCouncils';
    }

    protected function routeBase(): string
    {
        return 'doctors.councils';
    }

    protected function pageKey(): string
    {
        return 'A3.10';
    }

    protected function extraKeys(): array
    {
        return ['profession'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'profession' => ['nullable', 'string', Rule::in(ProfessionalCouncil::PROFESSIONS)],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return ['profession_label' => $model->professionLabel()];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Council',
            'title' => 'Professional Councils / Registration Bodies',
            'description' => 'Licensing authorities — medical council, nursing council, pharmacy board — that doctor profiles cite for their registration number.',
            'columns' => [
                ['key' => 'profession_label', 'header' => 'Profession', 'type' => 'level'],
            ],
            'fields' => [
                ['name' => 'profession', 'label' => 'Profession regulated', 'type' => 'select',
                    'options' => [
                        ['id' => 'medical', 'name' => 'Medical'],
                        ['id' => 'nursing', 'name' => 'Nursing'],
                        ['id' => 'pharmacy', 'name' => 'Pharmacy'],
                        ['id' => 'allied_health', 'name' => 'Allied health'],
                        ['id' => 'dental', 'name' => 'Dental'],
                        ['id' => 'other', 'name' => 'Other'],
                    ],
                    'span' => 'half', 'hint' => 'Which cadre this body licenses'],
            ],
            'importColumns' => 'code, name, profession, description, display_order, active, facilities',
        ];
    }
}
