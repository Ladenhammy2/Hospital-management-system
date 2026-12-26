<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Department;
use App\Models\ImagingModality;
use App\Models\LabSection;
use App\Models\Store;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Administrator default access (A1.1 / I-9 / S-9).
 *
 * The seeded Administrator must never be locked out of data that needs
 * an explicit membership row: facilities (branch_user), departments
 * (department_user), stores (store_user) and imaging modalities
 * (imaging_modality_user). Membership is materialised as real pivot
 * rows — the strict per-write membership checks (I-9, S-9) still run
 * unchanged; there is no bypass. Grants flow in both directions:
 *
 *  - User gains the Administrator role  → grantAll() gives them every
 *    assignable target in their company (called from A1.1 store/update
 *    and the seeder).
 *  - A new assignable target is created → attachAdmins() attaches all
 *    of that company's administrators (model `created` hooks).
 *
 * Demoting an Administrator keeps the already-granted rows (they are
 * real assignments, then editable like anyone's); while the role is
 * held, re-grants keep the admin on every target.
 */
class AdminAccess
{
    /** Target model => the user-side membership relation to fill. */
    protected const RELATIONS = [
        Branch::class => 'facilities',
        Department::class => 'departmentAccess',
        Store::class => 'assignedStores',
        ImagingModality::class => 'assignedModalities',
        LabSection::class => 'assignedLabSections',   // §3.2 phase-2
    ];

    /** The company's administrator users (primary or additional role,
     *  active only — mirrors User::allRoles()). */
    public static function administrators(int $companyId): Collection
    {
        return User::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->get()
            ->filter->isAdministrator()
            ->values();
    }

    /** Grant an administrator membership on every assignable target in
     *  their company — no-op for non-admins. Idempotent. */
    public static function grantAll(User $user): void
    {
        if (! $user->isAdministrator()) {
            return;
        }

        foreach (self::RELATIONS as $model => $relation) {
            $ids = $model::withoutGlobalScopes()
                ->where('company_id', $user->company_id)
                ->whereNull('deleted_at')
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $user->{$relation}()->syncWithoutDetaching($ids);
            }
        }
    }

    /** New-target hook — attach every company administrator. Audited on
     *  the target so the system grant is traceable (U-1). */
    public static function attachAdmins(Model $target): void
    {
        $relation = self::RELATIONS[$target::class] ?? null;
        if (! $relation || ! $target->company_id) {
            return;
        }

        $attached = [];
        foreach (static::administrators($target->company_id) as $admin) {
            $admin->{$relation}()->syncWithoutDetaching($target->id);
            $attached[] = $admin->id;
        }

        if ($attached !== []) {
            AuditLogger::record('update', $target, new: [
                'auto_assigned_admin_ids' => $attached,
            ], module: 'security', pageKey: 'A1.1',
                reason: 'Administrator auto-assignment (default access)');
        }
    }
}
