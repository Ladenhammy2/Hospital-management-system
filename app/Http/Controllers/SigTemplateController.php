<?php

namespace App\Http\Controllers;

use App\Models\SigTemplate;

/** A8.10 — Sig Templates master: the instruction phrases the Rx
 *  composer offers ("after food", "at bedtime"). The picked text
 *  snapshots onto prescription_items.sig (D-8). Shared CRUD lives in
 *  MasterController. */
class SigTemplateController extends MasterController
{
    protected function modelClass(): string
    {
        return SigTemplate::class;
    }

    protected function component(): string
    {
        return 'SigTemplates';
    }

    protected function routeBase(): string
    {
        return 'masters.sig-templates';
    }

    protected function pageKey(): string
    {
        return 'A8.10';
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
            'singular' => 'Sig template',
            'title' => 'Dosage Instructions / Sig Templates',
            'description' => 'The instruction phrases the prescription composer offers — picked text snapshots onto the line.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
