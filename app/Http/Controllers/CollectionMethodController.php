<?php

namespace App\Http\Controllers;

use App\Models\CollectionMethod;

/** A6.9 — Collection Methods: how the specimen is drawn
 *  (venipuncture, finger-prick, midstream clean-catch…). B6.2 stamps
 *  it on the sample. Zero-extra thin master. */
class CollectionMethodController extends MasterController
{
    protected function modelClass(): string
    {
        return CollectionMethod::class;
    }

    protected function component(): string
    {
        return 'CollectionMethods';
    }

    protected function routeBase(): string
    {
        return 'masters.collection-methods';
    }

    protected function pageKey(): string
    {
        return 'A6.9';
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
            'singular' => 'Collection method',
            'title' => 'Collection Methods',
            'description' => 'How a specimen is obtained — recorded on the sample at collection time.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
