<?php

use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Database\Migrations\Migration;

/**
 * Grant the seeded Doctor preset B7.4 view — the ordering clinician
 * reads approved-report attachments back on the chart (the file
 * itself still streams through the scoped B7.4 route). firstOrCreate:
 * an existing row keeps whatever an admin set on the A1.3 matrix.
 */
return new class extends Migration
{
    public function up(): void
    {
        $doctors = Role::withoutCompanyScope(
            fn () => Role::where('name', 'Doctor')->where('is_system', true)->get()
        );

        foreach ($doctors as $role) {
            RolePermission::firstOrCreate(
                ['role_id' => $role->id, 'page_key' => 'B7.4'],
                [
                    'can_view' => true, 'can_create' => false, 'can_edit' => false,
                    'can_void' => false, 'can_approve' => false, 'can_export' => false,
                ]
            );
        }
    }

    public function down(): void
    {
        // Leave grants alone on rollback — an admin may have refined
        // the matrix since this seeded.
    }
};
