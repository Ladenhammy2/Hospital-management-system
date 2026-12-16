<?php

namespace App\Http\Controllers;

use App\Models\Specialty;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.3 — Specialties & sub-specialties: a 2-level self-parenting
 *  tree (Specialty → Sub-specialty). Shared CRUD lives in
 *  MasterController; tree behaviour is meta-driven in MasterPage via
 *  meta.tree. Served under /doctors. */
class SpecialtyController extends MasterController
{
    protected function modelClass(): string
    {
        return Specialty::class;
    }

    protected function component(): string
    {
        return 'Specialties';
    }

    protected function routeBase(): string
    {
        return 'doctors.specialties';
    }

    protected function pageKey(): string
    {
        return 'A3.3';
    }

    protected function extraKeys(): array
    {
        return ['level', 'parent_id'];
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $parentExists = Rule::exists('specialties', 'id');
        if ($companyId) {
            $parentExists->where('company_id', $companyId);
        }

        return [
            'level' => ['required', Rule::in(Specialty::LEVELS)],
            'parent_id' => [
                'required_unless:level,specialty',
                'prohibited_if:level,specialty',
                'nullable',
                'integer',
                $parentExists,
                Rule::notIn(array_filter([$ignoreId])),
                fn (string $attribute, $value, Closure $fail) => $this->checkParent($value, $fail),
            ],
        ];
    }

    /** The parent of a sub-specialty must be a top-level specialty —
     *  the tree stays exactly 2 levels deep. */
    private function checkParent($value, Closure $fail): void
    {
        if ($value && request('level') === 'sub_specialty'
            && Specialty::find($value)?->level !== 'specialty') {
            $fail('A sub-specialty must sit directly under a specialty.');
        }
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
        return ['parent' => $model->parent()->first()?->name];
    }

    protected function exportColumns(): array
    {
        return ['parent', 'path'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'parent' => $model->parent?->name,
            'path' => implode(' › ', [...array_column($model->ancestors(), 'name'), $model->name]),
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $level = strtolower(trim((string) ($row['level'] ?? ''))) ?: null;
        $idx = $level ? array_search($level, Specialty::LEVELS, true) : false;

        $parentId = null;
        $parentName = trim((string) ($row['parent'] ?? ''));

        if ($idx > 0 && $parentName !== '') {
            $parent = Specialty::where('name', $parentName)->where('level', 'specialty')->first();

            if (! $parent && Specialty::where('name', $parentName)->exists()) {
                $errors[] = "Parent “{$parentName}” is not a specialty.";
            } elseif (! $parent) {
                $errors[] = "Unknown parent specialty “{$parentName}”.";
            } else {
                $parentId = $parent->id;
            }
        } elseif ($parentName !== '') {
            $parentId = Specialty::where('name', $parentName)->value('id');
        }

        return ['level' => $level, 'parent_id' => $parentId];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Specialty',
            'title' => 'Specialties & Sub-specialties',
            'description' => 'Clinical specialty tree — specialty at the top, sub-specialties beneath. Appointments book doctors by specialty; referrers and doctor profiles link here.',
            'tree' => [
                'levels' => Specialty::LEVELS,
                'parentKey' => 'parent_id',
                'levelField' => 'level',
            ],
            'columns' => [
                ['key' => 'level', 'header' => 'Level', 'type' => 'level'],
            ],
            'fields' => [
                ['name' => 'level', 'label' => 'Level', 'type' => 'select', 'required' => true,
                    'options' => [
                        ['id' => 'specialty', 'name' => 'Specialty'],
                        ['id' => 'sub_specialty', 'name' => 'Sub-specialty'],
                    ],
                    'span' => 'half'],
                ['name' => 'parent_id', 'label' => 'Parent specialty', 'type' => 'cascade',
                    'hint' => 'Required for a sub-specialty', 'span' => 'full'],
            ],
            'importColumns' => 'code, name, level, parent, description, display_order, active, facilities',
        ];
    }
}
