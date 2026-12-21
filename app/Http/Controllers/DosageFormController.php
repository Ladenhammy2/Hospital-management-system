<?php

namespace App\Http\Controllers;

use App\Models\DosageForm;

/** A8.6 — Dosage Forms master: the physical forms a drug comes in
 *  (tablet, capsule, syrup, injection…). Shared CRUD lives in
 *  MasterController. */
class DosageFormController extends MasterController
{
    protected function modelClass(): string
    {
        return DosageForm::class;
    }

    protected function component(): string
    {
        return 'DosageForms';
    }

    protected function routeBase(): string
    {
        return 'masters.dosage-forms';
    }

    protected function pageKey(): string
    {
        return 'A8.6';
    }

    protected function extraKeys(): array
    {
        return [];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Dosage form',
            'title' => 'Dosage Forms',
            'description' => 'Physical forms medicines come in — tablet, capsule, syrup, injection.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
