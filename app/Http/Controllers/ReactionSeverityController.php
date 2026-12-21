<?php

namespace App\Http\Controllers;

use App\Models\ReactionSeverity;

/** A5.8 — Reaction severity master: the scale a recorded allergy
 *  is graded on (mild → life-threatening, seeded by
 *  ClinicalCatalogueSeeder; a facility can extend it). Shared CRUD
 *  lives in MasterController. */
class ReactionSeverityController extends MasterController
{
    protected function modelClass(): string
    {
        return ReactionSeverity::class;
    }

    protected function component(): string
    {
        return 'ReactionSeverities';
    }

    protected function routeBase(): string
    {
        return 'masters.reaction-severities';
    }

    protected function pageKey(): string
    {
        return 'A5.8';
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
            'singular' => 'Reaction severity',
            'title' => 'Reaction Severity',
            'description' => 'The scale a recorded allergy is graded on — mild, moderate, severe, life-threatening.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
