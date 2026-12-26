<?php

namespace App\Http\Controllers;

use App\Models\ContrastAgent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A7.5 — contrast agents: the vocabulary the contrast safety
 *  pipeline speaks. `agent_type` is the allergy matcher's class;
 *  a study carries a default pick (`imaging_tests.contrast_agent_id`)
 *  and the pre-perform checklist records the administered agent +
 *  dose. An agent cited by a study or checklist is never deleted.
 *  Shared CRUD lives in MasterController. */
class ContrastAgentController extends MasterController
{
    protected function modelClass(): string
    {
        return ContrastAgent::class;
    }

    protected function component(): string
    {
        return 'ContrastAgents';
    }

    protected function routeBase(): string
    {
        return 'masters.contrast-agents';
    }

    protected function pageKey(): string
    {
        return 'A7.5';
    }

    protected function extraKeys(): array
    {
        return ['agent_type', 'concentration', 'default_dose'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'agent_type' => ['required', Rule::in(ContrastAgent::TYPES)],
            'concentration' => ['nullable', 'string', 'max:60'],
            'default_dose' => ['nullable', 'string', 'max:60'],
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return ['agent_type' => ucfirst($model->agent_type ?? '')];
    }

    protected function props(): array
    {
        return [
            'typeOptions' => collect(ContrastAgent::TYPES)
                ->map(fn ($t) => ['value' => $t, 'label' => ucfirst($t)])->all(),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Contrast agent',
            'title' => 'Contrast Agents',
            'description' => 'The injectable vocabulary — class drives allergy matching; studies carry a default pick; the checklist records agent + dose.',
            'columns' => [
                ['key' => 'agent_type', 'header' => 'Class'],
                ['key' => 'concentration', 'header' => 'Concentration'],
                ['key' => 'default_dose', 'header' => 'Default dose'],
            ],
            'fields' => [
                ['name' => 'agent_type', 'label' => 'Agent class', 'type' => 'select',
                    'optionsKey' => 'typeOptions', 'span' => 'half',
                    'hint' => 'The allergy matcher flags patients allergic to this class'],
                ['name' => 'concentration', 'label' => 'Concentration', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. 350 mgI/mL'],
                ['name' => 'default_dose', 'label' => 'Default dose', 'type' => 'text', 'span' => 'half',
                    'hint' => 'e.g. 100 mL IV — prefills the checklist'],
            ],
            'importColumns' => 'code, name, description, display_order, active, agent_type, concentration, default_dose, facilities',
        ];
    }
}
