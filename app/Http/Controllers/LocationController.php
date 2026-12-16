<?php

namespace App\Http\Controllers;

use App\Models\Location;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A4.11 — Location hierarchy: Country → State → County → Payam →
 *  Boma → Village in one self-referencing tree. Shared CRUD lives in
 *  MasterController; the tree behaviour (crumbs, cascade, path) is
 *  meta-driven in MasterPage via meta.tree. */
class LocationController extends MasterController
{
    protected function modelClass(): string
    {
        return Location::class;
    }

    protected function component(): string
    {
        return 'Locations';
    }

    protected function routeBase(): string
    {
        return 'masters.locations';
    }

    protected function pageKey(): string
    {
        return 'A4.11';
    }

    protected function extraKeys(): array
    {
        return ['level', 'parent_id', 'moh_code', 'postal_code', 'latitude', 'longitude'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('locations', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
        }

        return [
            'level' => ['required', Rule::in(Location::LEVELS)],
            'parent_id' => [
                'required_unless:level,country',
                'prohibited_if:level,country',
                'nullable',
                'integer',
                $parentExists,
                Rule::notIn(array_filter([$ignoreId])),
                fn (string $attribute, $value, Closure $fail) => $this->checkParent($value, $ignoreId, $fail),
            ],
            'moh_code' => ['nullable', 'string', 'max:30'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /** Parent must sit exactly one level above, and moving a location
     *  under its own descendant is refused (no cycles). Skipped during
     *  CSV import — importExtras checks the row's own level instead. */
    private function checkParent($value, ?int $ignoreId, Closure $fail): void
    {
        if (! $value) {
            return;
        }

        $level = request('level');
        $idx = array_search($level, Location::LEVELS, true);

        if ($idx !== false && $idx > 0) {
            $expected = Location::LEVELS[$idx - 1];
            $parent = Location::find($value);

            if ($parent && $parent->level !== $expected) {
                $fail("The parent of a {$level} must be a {$expected}.");
            }
        }

        if ($ignoreId) {
            $cur = Location::find($value);
            while ($cur) {
                if ($cur->id === $ignoreId) {
                    $fail('A location cannot be moved under its own descendant.');
                    break;
                }
                $cur = $cur->parent;
            }
        }
    }

    /** Children lookup for cascading pickers (patient address reuses it). */
    public function options(Request $request): JsonResponse
    {
        $query = Location::query()->where('active', true);

        if ($request->filled('parent')) {
            $query->where('parent_id', $request->integer('parent'));
        } elseif ($request->filled('level')) {
            $query->level((string) $request->query('level'));
        } else {
            $query->whereNull('parent_id');
        }

        return response()->json(
            $query->orderBy('display_order')->orderBy('name')
                ->get(['id', 'name', 'level', 'code'])
        );
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'parent:id,name'];
    }

    protected function indexCounts(): array
    {
        return ['children'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'ancestors' => $model->ancestors(),
            'children_count' => $model->children_count ?? 0,
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return ['parent' => $model->parent?->name];
    }

    protected function exportColumns(): array
    {
        return ['parent', 'path'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'parent' => $model->parent?->name,
            'path' => implode(' > ', [...array_column($model->ancestors(), 'name'), $model->name]),
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $level = strtolower(trim((string) ($row['level'] ?? ''))) ?: null;
        $idx = $level ? array_search($level, Location::LEVELS, true) : false;

        // Parent resolves by name — first the level above (unambiguous
        // gazetteer style), then any level so the mismatch can be flagged.
        $parentId = null;
        $parentName = trim((string) ($row['parent'] ?? ''));

        if ($idx > 0 && $parentName !== '') {
            $expected = Location::LEVELS[$idx - 1];
            $parent = Location::where('name', $parentName)->where('level', $expected)->first();

            if (! $parent && Location::where('name', $parentName)->exists()) {
                $errors[] = "Parent “{$parentName}” is not a {$expected}.";
            } elseif (! $parent) {
                $errors[] = "Unknown parent “{$parentName}”.";
            } else {
                $parentId = $parent->id;
            }
        } elseif ($parentName !== '') {
            // Parent given but the row is a country — prohibited rule flags it.
            $parentId = Location::where('name', $parentName)->value('id');
        }

        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;

        return [
            'level' => $level,
            'parent_id' => $parentId,
            'moh_code' => $text('moh_code'),
            'postal_code' => $text('postal_code'),
            'latitude' => $text('latitude'),
            'longitude' => $text('longitude'),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Location',
            'title' => 'Location Hierarchy',
            'description' => 'Address structure: Country → State → County → Payam → Boma → Village. Patients pick addresses by cascading dropdowns.',
            'tree' => [
                'levels' => Location::LEVELS,
                'parentKey' => 'parent_id',
                'levelField' => 'level',
            ],
            'columns' => [
                ['key' => 'level', 'header' => 'Level', 'type' => 'level'],
                ['key' => 'moh_code', 'header' => 'MoH Code'],
            ],
            'fields' => [
                ['name' => 'level', 'label' => 'Level', 'type' => 'select', 'required' => true,
                    'options' => collect(Location::LEVELS)
                        ->map(fn ($l) => ['id' => $l, 'name' => ucfirst($l)])->all(),
                    'span' => 'half'],
                ['name' => 'parent_id', 'label' => 'Parent', 'type' => 'cascade',
                    'hint' => 'Pick the chain down to the parent', 'span' => 'full'],
                ['name' => 'moh_code', 'label' => 'MoH / DHIS2 code', 'type' => 'text',
                    'hint' => 'National gazetteer code', 'span' => 'half'],
                ['name' => 'postal_code', 'label' => 'Postal code', 'type' => 'text', 'span' => 'half'],
                ['name' => 'latitude', 'label' => 'Latitude', 'type' => 'text', 'span' => 'half'],
                ['name' => 'longitude', 'label' => 'Longitude', 'type' => 'text', 'span' => 'half'],
            ],
            'importColumns' => 'code, name, level, parent, moh_code, postal_code, latitude, longitude, description, display_order, active, facilities',
        ];
    }
}
