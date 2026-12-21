<?php

namespace App\Http\Controllers;

use App\Models\AdministrationRoute;

/** A8.7 — Routes of Administration master: how a dose is given
 *  (oral, IM, IV, topical…). Shared CRUD lives in MasterController. */
class AdministrationRouteController extends MasterController
{
    protected function modelClass(): string
    {
        return AdministrationRoute::class;
    }

    protected function component(): string
    {
        return 'AdministrationRoutes';
    }

    protected function routeBase(): string
    {
        return 'masters.administration-routes';
    }

    protected function pageKey(): string
    {
        return 'A8.7';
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
            'singular' => 'Route',
            'title' => 'Routes of Administration',
            'description' => 'How a dose is given — oral, IM, IV, topical.',
            'columns' => [],
            'fields' => [],
            'importColumns' => 'code, name, description, display_order, active, facilities',
        ];
    }
}
