<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\NumberSequence;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared master-record CRUD (spec "Common behaviour of every master
 * page"): list + create/edit + deactivate + soft delete/restore +
 * CSV export + CSV import with row-by-row validation, all audited.
 * Each master subclasses this and declares its extra fields.
 */
abstract class MasterController extends Controller
{
    protected string $module = 'masters';

    abstract protected function modelClass(): string;

    /** Inertia component under Pages/Masters. */
    abstract protected function component(): string;

    /** Route name prefix, e.g. 'masters.titles'. */
    abstract protected function routeBase(): string;

    abstract protected function pageKey(): string;

    /** Extra attribute keys beyond the common master fields. */
    abstract protected function extraKeys(): array;

    /** Page meta (fields, columns, copy) merged into the Inertia props. */
    abstract protected function meta(): array;

    /** Extra rule entries merged after the common set. */
    abstract protected function extraRules(?int $companyId, ?int $ignoreId = null): array;

    /** Validated keys that are NOT model columns (e.g. extra pivots). */
    protected function exceptKeys(): array
    {
        return ['facility_ids'];
    }

    /** Runs after create/update — sync extra relations from $data. */
    protected function afterSave(Model $model, array $data): void
    {
    }

    /** D-10 — prefix for auto-generated codes when the form's Code
     *  field is left blank (e.g. DRU0001). Default: the model's
     *  uppercase initials (DosageForm → DF) or its first 3 letters
     *  (Drug → DRU). Override per master for a custom prefix; the
     *  format lives on the MC-* number_sequences row, reconfigurable
     *  under A1.9. */
    protected function codePrefix(): string
    {
        $name = class_basename($this->modelClass());
        $initials = preg_replace('/[^A-Z]/', '', $name) ?? '';

        return strlen($initials) >= 2
            ? substr($initials, 0, 4)
            : strtoupper(substr($name, 0, 3));
    }

    /** Allocate the next auto code inside the caller's transaction.
     *  Retries on collision — an existing row (incl. soft-deleted,
     *  which still holds its code) skips that number. */
    protected function nextCode(?int $companyId): string
    {
        if (! $companyId) {
            throw ValidationException::withMessages(['code' => 'The code field is required.']);
        }
        $class = $this->modelClass();
        $type = 'MC-'.substr((new $class)->getTable(), 0, 24);

        for ($i = 0; $i < 5; $i++) {
            $candidate = NumberSequence::next($companyId, $type,
                ['prefix' => $this->codePrefix(), 'pad_length' => 4]);

            if (! $class::withTrashed()->where('company_id', $companyId)->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages(['code' => 'Could not allocate a unique code — enter one manually.']);
    }

    /** Extra values captured in the audit diff beyond extraKeys. */
    protected function auditExtras(Model $model): array
    {
        return [];
    }

    /** Extra CSV export column names appended after extraKeys. */
    protected function exportColumns(): array
    {
        return [];
    }

    /** Values for exportColumns() on one row, keyed the same. */
    protected function exportExtras(Model $model): array
    {
        return [];
    }

    /** Extra select lists / options the form needs (e.g. genderOptions). */
    protected function props(): array
    {
        return [];
    }

    /** Extra labels carried on each row for display (e.g. gender name). */
    protected function rowLabels(Model $model): array
    {
        return [];
    }

    public function index(): Response
    {
        $rows = $this->indexQuery(
            $this->modelClass()::withTrashed()
                ->with($this->indexRelations())
                ->withCount($this->indexCounts())
        )
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Model $m) => $this->serializeRow($m));

        return Inertia::render('Masters/'.$this->component(), [
            'meta' => $this->meta() + [
                'pageKey' => $this->pageKey(),
                'codeAuto' => true,
                'codeExample' => $this->codePrefix().'0001',
                'routes' => [
                    'index' => route($this->routeBase()),
                    'store' => route($this->routeBase().'.store'),
                    'update' => route($this->routeBase().'.update', '__ID__'),
                    'status' => route($this->routeBase().'.status', '__ID__'),
                    'destroy' => route($this->routeBase().'.destroy', '__ID__'),
                    'restore' => route($this->routeBase().'.restore', '__ID__'),
                    'export' => route($this->routeBase().'.export'),
                    'import' => route($this->routeBase().'.import'),
                ],
            ],
            'rows' => $rows,
            'branchOptions' => Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ] + $this->props());
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        // Blank = "no explicit order" → the column default; the shared
        // column is NOT NULL, so a null would violate the constraint.
        $data['display_order'] ??= 0;
        $companyId = $request->user()->company_id;

        // D-10 — the code sequence's row lock must live inside the
        // transaction that writes the record.
        $model = DB::transaction(function () use ($data, $companyId) {
            $data['code'] = blank($data['code'] ?? null) ? $this->nextCode($companyId) : $data['code'];
            $model = $this->modelClass()::create(collect($data)->except($this->exceptKeys())->all());
            $model->facilities()->sync($data['facility_ids'] ?? []);
            $this->afterSave($model, $data);

            return $model;
        });

        AuditLogger::record('create', $model, new: $this->audited($model), module: $this->module, pageKey: $this->pageKey());

        return redirect()->route($this->routeBase())->with('success', "{$this->meta()['singular']} {$model->name} created.");
    }

    public function update(Request $request, $master): RedirectResponse
    {
        $model = $this->resolveModel($master);

        $data = $request->validate($this->rules($request, $model));
        $data['display_order'] ??= 0;
        if (blank($data['code'] ?? null)) {
            unset($data['code']); // blank on edit = keep the current code, never renumber.
        }

        $old = $this->audited($model);

        $model->update(collect($data)->except($this->exceptKeys())->all());
        $model->facilities()->sync($data['facility_ids'] ?? []);
        $this->afterSave($model, $data);

        AuditLogger::record('update', $model, old: $old, new: $this->audited($model), module: $this->module, pageKey: $this->pageKey());

        return redirect()->route($this->routeBase())->with('success', "{$this->meta()['singular']} {$model->name} updated.");
    }

    /** Deactivate / reactivate — the in-use alternative to deletion. */
    public function status($master): RedirectResponse
    {
        $model = $this->resolveModel($master);

        $model->forceFill(['active' => ! $model->active])->save();

        AuditLogger::record('update', $model, old: ['active' => ! $model->active], new: ['active' => $model->active], module: $this->module, pageKey: $this->pageKey(), reason: $model->active ? 'Activated' : 'Deactivated');

        return back()->with('success', "{$this->meta()['singular']} {$model->name} ".($model->active ? 'activated.' : 'deactivated.'));
    }

    /** Soft delete — refused while any record references the row. */
    public function destroy($master): RedirectResponse
    {
        $model = $this->resolveModel($master);

        if ($model->isInUse()) {
            AuditLogger::record('denied', $model, module: $this->module, pageKey: $this->pageKey(), reason: 'Delete refused: record is in use');

            return back()->withErrors(['delete' => "“{$model->name}” is in use and can only be deactivated."]);
        }

        $model->facilities()->detach();
        $model->delete();

        AuditLogger::record('delete', $model, old: $this->audited($model), module: $this->module, pageKey: $this->pageKey());

        return redirect()->route($this->routeBase())->with('success', "{$this->meta()['singular']} {$model->name} deleted.");
    }

    public function restore($master): RedirectResponse
    {
        $model = $this->resolveModel($master, withTrashed: true);

        $model->restore();

        AuditLogger::record('update', $model, new: ['deleted_at' => null], module: $this->module, pageKey: $this->pageKey(), reason: 'Restored');

        return back()->with('success', "{$this->meta()['singular']} {$model->name} restored.");
    }

    public function export(): StreamedResponse
    {
        AuditLogger::record('export', null, new: ['master' => $this->modelClass()], module: $this->module, pageKey: $this->pageKey(), reason: $this->meta()['singular'].' master exported');

        $rows = $this->modelClass()::withTrashed()->with($this->indexRelations())->orderBy('display_order')->orderBy('name')->get();
        $extraKeys = $this->extraKeys();
        $exportColumns = $this->exportColumns();

        return response()->streamDownload(function () use ($rows, $extraKeys, $exportColumns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['code', 'name', 'description', 'display_order', 'active', ...$extraKeys, ...$exportColumns, 'facilities', 'deleted_at']);

            foreach ($rows as $m) {
                $extras = $this->exportExtras($m);
                fputcsv($out, [
                    $m->code, $m->name, $m->description, $m->display_order,
                    $m->active ? 1 : 0,
                    ...array_map(fn ($k) => $m->{$k}, $extraKeys),
                    ...array_map(fn ($k) => $extras[$k] ?? null, $exportColumns),
                    $m->facilities->pluck('name')->implode(';'),
                    $m->deleted_at?->toDateTimeString(),
                ]);
            }

            fclose($out);
        }, $this->routeBase().'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * CSV import with row-by-row validation. dry_run=1 returns the
     * report only (the preview step); a commit requires every row
     * valid and inserts them in one transaction.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'dry_run' => ['boolean'],
        ]);

        $rows = $this->parseCsv($request->file('file')->getRealPath());
        $companyId = $request->user()->company_id;
        $report = $this->validateRows($rows, $companyId);

        if ($request->boolean('dry_run')) {
            return response()->json(['rows' => $report]);
        }

        $invalid = collect($report)->where('valid', false);

        if ($invalid->isNotEmpty()) {
            return response()->json([
                'message' => $invalid->count().' row(s) failed validation — nothing was imported.',
                'rows' => $report,
            ], 422);
        }

        $created = DB::transaction(function () use ($report, $companyId) {
            return collect($report)->map(function (array $row) use ($companyId) {
                $row['data']['code'] = blank($row['data']['code'] ?? null)
                    ? $this->nextCode($companyId) : $row['data']['code'];
                $model = $this->modelClass()::create(
                    collect($row['data'])->except($this->exceptKeys())->except('facility_names')->all()
                );
                $model->facilities()->sync($row['facility_ids']);
                $this->afterSave($model, $row['data']);
                AuditLogger::record('create', $model, new: $this->audited($model), module: $this->module, pageKey: $this->pageKey(), reason: 'CSV import');

                return $model->code;
            })->all();
        });

        AuditLogger::record('import', null, new: ['master' => $this->modelClass(), 'codes' => $created], module: $this->module, pageKey: $this->pageKey(), reason: count($created).' row(s) imported');

        return response()->json(['imported' => count($created)]);
    }

    // -----------------------------------------------------------------

    /** Resolve the route {master} id inside the tenant/soft-delete scopes. */
    protected function resolveModel($id, bool $withTrashed = false): Model
    {
        $query = $this->modelClass()::query();

        return ($withTrashed ? $query->withTrashed() : $query)->findOrFail($id);
    }

    /** Common + extra field rules for the current actor's tenant. */
    protected function rules(Request $request, ?Model $model = null): array
    {
        return $this->commonRules($request->user()->company_id, $model?->id)
            + $this->extraRules($request->user()->company_id, $model?->id);
    }

    /** The shared master contract: unique code/name, scope, flags. */
    protected function commonRules(?int $companyId, ?int $ignoreId = null): array
    {
        $table = (new ($this->modelClass()))->getTable();
        $uniqueCode = Rule::unique($table, 'code');
        $uniqueName = Rule::unique($table, 'name');
        $branchExists = Rule::exists('branches', 'id');

        if ($companyId) {
            $uniqueCode->where('company_id', $companyId);
            $uniqueName->where('company_id', $companyId);
            $branchExists->where('company_id', $companyId);
        }

        if ($ignoreId) {
            $uniqueCode->ignore($ignoreId);
            $uniqueName->ignore($ignoreId);
        }

        return [
            // Nullable — a blank code mints from the master's MC-* sequence.
            'code' => ['nullable', 'string', 'alpha_dash', 'max:30', $uniqueCode],
            'name' => ['required', 'string', 'max:100', $uniqueName],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'active' => ['boolean'],
            'facility_ids' => ['array'],
            'facility_ids.*' => ['integer', $branchExists],
        ];
    }

    /** @return array<int, array<string, string>> */
    protected function parseCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($handle) ?: []);
        $rows = [];

        while (($line = fgetcsv($handle)) !== false) {
            $row = array_combine($header, array_pad($line, count($header), null));
            if (implode('', array_map('trim', array_filter($row, 'is_string'))) === '') {
                continue;
            }
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    protected function validateRows(array $rows, ?int $companyId): array
    {
        $seen = [];
        $branches = Branch::query()->pluck('id', 'name');
        $ruleSet = collect($this->commonRules($companyId) + $this->extraRules($companyId))
            ->except('facility_ids', 'facility_ids.*')->all();

        return collect($rows)->values()->map(function (array $row, $i) use (&$seen, $branches, $ruleSet) {
            [$data, $errors] = $this->importData($row);

            $validator = Validator::make($data, $ruleSet);
            $errors = array_merge($errors, $validator->errors()->all());

            if ($data['code'] !== '' && isset($seen[strtolower($data['code'])])) {
                $errors[] = 'Duplicate code inside the file.';
            }
            $seen[strtolower($data['code'])] = true;

            $facilityIds = [];
            $facilityNames = array_filter(array_map('trim', explode(';', (string) ($row['facilities'] ?? ''))));
            foreach ($facilityNames as $name) {
                if (! isset($branches[$name])) {
                    $errors[] = "Unknown facility “{$name}”.";
                } else {
                    $facilityIds[] = $branches[$name];
                }
            }

            return [
                'line' => $i + 2,
                'code' => $data['code'],
                'name' => $data['name'],
                'valid' => $errors === [],
                'errors' => $errors,
                'data' => $data + ['facility_names' => $facilityNames],
                'facility_ids' => $facilityIds,
            ];
        })->all();
    }

    /** Map one CSV row to model attributes + any pre-validation errors. */
    protected function importData(array $row): array
    {
        $errors = [];

        return [[
            'code' => trim((string) ($row['code'] ?? '')),
            'name' => trim((string) ($row['name'] ?? '')),
            'description' => trim((string) ($row['description'] ?? '')) ?: null,
            'display_order' => trim((string) ($row['display_order'] ?? '')) !== '' ? (int) $row['display_order'] : 0,
            'active' => ! in_array(strtolower(trim((string) ($row['active'] ?? '1'))), ['0', 'no', 'false'], true),
            ...$this->importExtras($row, $errors),
        ], $errors];
    }

    /** Extra CSV columns per master; append errors to &$errors when needed. */
    protected function importExtras(array $row, array &$errors): array
    {
        return [];
    }

    /** Relations eager-loaded for the listing (facilities + extras). */
    /** Hook for masters to extend the index query (selectSub, joins)
     *  — e.g. a derived column the columns meta then renders. */
    protected function indexQuery(Builder $query): Builder
    {
        return $query;
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name'];
    }

    /** Relation counts for the listing (e.g. ['children'] on trees). */
    protected function indexCounts(): array
    {
        return [];
    }

    protected function serializeRow(Model $m): array
    {
        return [
            'id' => $m->id,
            'code' => $m->code,
            'name' => $m->name,
            'description' => $m->description,
            'display_order' => $m->display_order,
            'active' => $m->active,
            'facilities' => $m->facilities->pluck('name')->all(),
            'facility_ids' => $m->facilities->pluck('id')->all(),
            'updated_at' => $m->updated_at?->toIso8601String(),
            'deleted_at' => $m->deleted_at?->toIso8601String(),
            ...collect($this->extraKeys())->mapWithKeys(fn ($k) => [$k => $m->{$k}])->all(),
            ...$this->rowLabels($m),
        ];
    }

    protected function audited(Model $model): array
    {
        return $model->only(['code', 'name', 'description', 'display_order', 'active', ...$this->extraKeys()])
            + $this->auditExtras($model)
            + ['facilities' => $model->facilities()->pluck('name')->all()];
    }
}
