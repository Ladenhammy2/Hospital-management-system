<?php

namespace App\Http\Controllers;

use App\Models\BodyRegion;

/** A7.3 — Body Parts / Regions (chest, abdomen, spine, joints…).
 *  Zero-extra thin master. */
class BodyRegionController extends MasterController
{
    protected function modelClass(): string
    {
        return BodyRegion::class;
    }

    protected function component(): string
    {
        return 'BodyRegions';
    }

    protected function routeBase(): string
    {
        return 'masters.body-regions';
    }

    protected function pageKey(): string
    {
        return 'A7.3';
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
            'singular' => 'Body region',
            'title' => 'Body Parts / Regions',
            'description' => 'Anatomical regions imaging studies target — chest, abdomen, spine, joints.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
