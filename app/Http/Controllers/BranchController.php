<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StreamsCsv;
use App\Models\Branch;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A1.12 — Branches / Facilities / Sites. Company-scoped admin: every
 *  tenant record hangs off a branch, so the guards are strict —
 *  exactly one is_main per company, never deactivate the last active
 *  branch or one that is any user's home/default branch or hosts open
 *  clinical/till work, and a used branch deactivates instead of
 *  deleting (D-7). `Branch::created` auto-attaches admins via
 *  AdminAccess (A1.1). */
class BranchController extends Controller
{
    use StreamsCsv;

    protected const AUDITED_KEYS = ['name', 'code', 'email', 'phone', 'address', 'is_main', 'is_active'];

    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A1.12',
            reason: 'Branches viewed');

        $rows = Branch::query()
            ->withCount([
                'users',
                'users as active_users_count' => fn ($q) => $q->where('users.status', 'active'),
            ])
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get()
            ->map(fn (Branch $b) => [
                'id' => $b->id,
                'name' => $b->name,
                'code' => $b->code,
                'email' => $b->email,
                'phone' => $b->phone,
                'address' => $b->address,
                'is_main' => $b->is_main,
                'is_active' => $b->is_active,
                'users_count' => $b->users_count,
                'active_users_count' => $b->active_users_count,
                'assigned_users_count' => $b->assignedUsers()->count(),
                'deleted_at' => $b->deleted_at?->toIso8601String(),
            ]);

        return Inertia::render('Branches/Index', [
            'rows' => $rows->all(),
            'trashed' => Branch::onlyTrashed()->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $data = $request->validate($this->rules($companyId));

        $branch = DB::transaction(function () use ($data, $companyId) {
            $branch = Branch::create([
                ...$data,
                'company_id' => $companyId,
                // First branch in a company is always the main one.
                'is_main' => ($data['is_main'] ?? false)
                    || ! Branch::where('company_id', $companyId)->where('is_main', true)->exists(),
                'is_active' => $data['is_active'] ?? true,
            ]);
            $this->applyMainInvariant($branch);

            return $branch;
        });

        AuditLogger::record('create', $branch, new: $branch->only(self::AUDITED_KEYS),
            module: 'security', pageKey: 'A1.12');

        return back()->with('success', "Branch {$branch->name} created.");
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $data = $request->validate($this->rules($request->user()->company_id, $branch->id));

        // Removing main from the only main branch would leave the
        // company without one — promote another first.
        if (($branch->is_main ?? false) && ! ($data['is_main'] ?? false)
            && ! Branch::where('company_id', $branch->company_id)
                ->where('is_main', true)->whereKeyNot($branch->id)->exists()) {
            return back()->withErrors(['is_main' => 'This is the only main branch — promote another branch to main first.']);
        }

        $old = $branch->only(self::AUDITED_KEYS);

        DB::transaction(function () use ($branch, $data) {
            $branch->update($data);
            $this->applyMainInvariant($branch);
        });

        AuditLogger::record('update', $branch, old: $old,
            new: $branch->only(self::AUDITED_KEYS),
            module: 'security', pageKey: 'A1.12');

        return back()->with('success', "Branch {$branch->name} updated.");
    }

    /** Deactivate / reactivate — refuses while the branch still
     *  anchors users or hosts open clinical / till work. */
    public function status(Branch $branch): RedirectResponse
    {
        if ($branch->is_active) {
            if ($reason = $this->deactivationBlocker($branch)) {
                AuditLogger::record('denied', $branch, module: 'security', pageKey: 'A1.12',
                    reason: "Deactivate refused: {$reason}");

                return back()->withErrors(['status' => "“{$branch->name}” cannot be deactivated: {$reason}."]);
            }
            $branch->forceFill(['is_active' => false])->save();
        } else {
            $branch->forceFill(['is_active' => true])->save();
        }

        AuditLogger::record('update', $branch,
            old: ['is_active' => ! $branch->is_active], new: ['is_active' => $branch->is_active],
            module: 'security', pageKey: 'A1.12',
            reason: $branch->is_active ? 'Activated' : 'Deactivated');

        return back()->with('success', "Branch {$branch->name} ".($branch->is_active ? 'activated.' : 'deactivated.'));
    }

    /** Soft delete — refused while anything references the branch. */
    public function destroy(Branch $branch): RedirectResponse
    {
        if ($reason = $this->usageBlocker($branch)) {
            AuditLogger::record('denied', $branch, module: 'security', pageKey: 'A1.12',
                reason: "Delete refused: {$reason}");

            return back()->withErrors(['delete' => "“{$branch->name}” is in use and can only be deactivated ({$reason})."]);
        }

        $old = $branch->only(self::AUDITED_KEYS);
        $branch->assignedUsers()->detach();
        $branch->delete();

        AuditLogger::record('delete', $branch, old: $old, module: 'security', pageKey: 'A1.12');

        return back()->with('success', "Branch {$branch->name} deleted.");
    }

    public function restore(int $branch): RedirectResponse
    {
        $model = Branch::onlyTrashed()->findOrFail($branch);
        $model->restore();

        AuditLogger::record('update', $model, new: ['deleted_at' => null],
            module: 'security', pageKey: 'A1.12', reason: 'Restored');

        return back()->with('success', "Branch {$model->name} restored.");
    }

    public function export(Request $request): StreamedResponse
    {
        AuditLogger::record('export', null, new: ['rows' => Branch::count()],
            module: 'security', pageKey: 'A1.12', reason: 'Branches exported');

        $rows = Branch::withTrashed()->orderBy('name')->get();

        return $this->streamCsv('branches.csv', [
            ['code', 'name', 'email', 'phone', 'address', 'is_main', 'is_active', 'deleted_at'],
            ...$rows->map(fn (Branch $b) => [
                $b->code, $b->name, $b->email, $b->phone, $b->address,
                $b->is_main ? 1 : 0, $b->is_active ? 1 : 0,
                $b->deleted_at?->toDateTimeString(),
            ]),
        ]);
    }

    // -----------------------------------------------------------------

    protected function rules(?int $companyId, ?int $ignoreId = null): array
    {
        $uniqueName = Rule::unique('branches', 'name')->where('company_id', $companyId);
        $uniqueCode = Rule::unique('branches', 'code')->where('company_id', $companyId);
        if ($ignoreId) {
            $uniqueName->ignore($ignoreId);
            $uniqueCode->ignore($ignoreId);
        }

        return [
            'name' => ['required', 'string', 'max:100', $uniqueName],
            'code' => ['required', 'string', 'alpha_dash', 'max:30', $uniqueCode],
            'email' => ['nullable', 'email', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_main' => ['boolean'],
            'is_active' => ['boolean'],
        ];
    }

    /** Exactly one main per company — set main on this branch, clear
     *  the rest, inside the caller's transaction. */
    protected function applyMainInvariant(Branch $branch): void
    {
        if (! $branch->is_main) {
            return;
        }
        Branch::where('company_id', $branch->company_id)
            ->where('is_main', true)->whereKeyNot($branch->id)
            ->update(['is_main' => false]);
    }

    /** Why this branch may not be deactivated, or null. */
    protected function deactivationBlocker(Branch $branch): ?string
    {
        if (! Branch::where('company_id', $branch->company_id)
            ->where('is_active', true)->whereKeyNot($branch->id)->exists()) {
            return 'it is the last active branch';
        }
        if ($branch->users()->exists() || $branch->defaultUsers()->exists()) {
            return 'users still call it their home branch — reassign them first';
        }
        if ($branch->openEncounters()->exists()) {
            return 'it has open clinical encounters';
        }
        if ($branch->openShifts()->exists()) {
            return 'it has open cashier shifts';
        }

        return null;
    }

    /** Why this branch may not be deleted at all, or null. */
    protected function usageBlocker(Branch $branch): ?string
    {
        if ($reason = $this->deactivationBlocker($branch)) {
            return $reason;
        }
        if ($branch->assignedUsers()->exists()) {
            return 'users are assigned to it';
        }
        if ($branch->visits()->exists()) {
            return 'it has visit history';
        }
        if ($branch->children()->exists()) {
            return 'departments or facilities are linked to it';
        }

        return null;
    }
}
