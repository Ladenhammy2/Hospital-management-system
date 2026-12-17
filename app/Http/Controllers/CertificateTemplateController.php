<?php

namespace App\Http\Controllers;

use App\Models\CertificateTemplate;
use Illuminate\Validation\Rule;

/** A5.17 — Medical Certificate Templates: the boilerplate B5.11
 *  certificates are drafted from. The issued document copies the
 *  text out, so editing a template never rewrites issued paperwork. */
class CertificateTemplateController extends MasterController
{
    protected function modelClass(): string
    {
        return CertificateTemplate::class;
    }

    protected function component(): string
    {
        return 'CertificateTemplates';
    }

    protected function routeBase(): string
    {
        return 'masters.certificate-templates';
    }

    protected function pageKey(): string
    {
        return 'A5.17';
    }

    protected function extraKeys(): array
    {
        return ['cert_type', 'body_template', 'default_days'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        return [
            'cert_type' => ['required', Rule::in(CertificateTemplate::TYPES)],
            'body_template' => ['nullable', 'string', 'max:4000'],
            'default_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }

    protected function rowLabels(\Illuminate\Database\Eloquent\Model $model): array
    {
        return [
            'cert_type' => ucwords(str_replace('_', ' ', $model->cert_type)),
            'default_days' => $model->default_days ? "{$model->default_days} d" : null,
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Certificate template',
            'title' => 'Certificate Templates',
            'description' => 'Boilerplate for medical certificates — sick notes, fitness-to-work, attendance. The issued certificate keeps its own copy.',
            'columns' => [
                ['key' => 'cert_type', 'header' => 'Type'],
                ['key' => 'default_days', 'header' => 'Default rest'],
            ],
            'fields' => [
                ['name' => 'cert_type', 'label' => 'Certificate type', 'type' => 'select', 'span' => 'half',
                    'options' => collect(CertificateTemplate::TYPES)
                        ->map(fn ($t) => ['id' => $t, 'name' => ucwords(str_replace('_', ' ', $t))])->all()],
                ['name' => 'default_days', 'label' => 'Default rest days', 'type' => 'number', 'span' => 'half',
                    'hint' => 'Prefills the rest period on sick notes'],
                ['name' => 'body_template', 'label' => 'Body text', 'type' => 'textarea', 'rows' => 6,
                    'hint' => 'The issuer may edit it per certificate'],
            ],
            'importColumns' => 'code, name, description, cert_type, body_template, default_days, display_order, active, facilities',
        ];
    }
}
