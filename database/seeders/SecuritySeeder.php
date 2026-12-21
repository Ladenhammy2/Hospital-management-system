<?php

namespace Database\Seeders;

use App\Models\PasswordHistory;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Seeds the security baseline: roles with a starter permission matrix
 * (A1.3), security settings (A1.6), and links the admin account.
 */
class SecuritySeeder extends Seeder
{
    public function run(): void
    {
        $allPages = collect(config('permissions.sections'))
            ->flatMap(fn (array $section) => array_keys($section['pages']))
            ->all();

        $admin = Role::withoutCompanyScope(fn () => Role::updateOrCreate(
            ['company_id' => $this->companyId(), 'name' => 'Administrator'],
            [
                'is_system' => true,
                'data_scope' => Role::SCOPE_ALL,
                'landing_page' => '/dashboard',
                'requires_mfa' => true,
                'description' => 'Full access to every page and setting.',
                'active' => true,
            ]
        ));

        // Administrator: every capability on every page.
        foreach ($allPages as $key) {
            RolePermission::updateOrCreate(
                ['role_id' => $admin->id, 'page_key' => $key],
                [
                    'can_view' => true, 'can_create' => true, 'can_edit' => true,
                    'can_void' => true, 'can_approve' => true, 'can_export' => true,
                ]
            );
        }

        // Starter matrix — admins refine this on the A1.3 page.
        $presets = [
            'Doctor' => [Role::SCOPE_DEPARTMENT, false, [
                'app.dashboard', 'B1.2', 'B1.3', 'B3.4', 'B3.5', 'B4.1', 'B4.2', 'B4.5',
                'B5.1', 'B5.2', 'B5.3', 'B5.4', 'B5.5', 'B5.6', 'B5.7', 'B5.8', 'B5.9',
                'B5.10', 'B5.11', 'B5.12', 'B5.13', 'B5.15', 'B6.7', 'B7.4', 'B7.5',
            ], ['B3.4', 'B4.1', 'B4.2', 'B4.5', 'B6.7', 'B7.4', 'B7.5']],
            'Nurse' => [Role::SCOPE_DEPARTMENT, false, [
                'app.dashboard', 'B1.2', 'B1.3', 'B3.4', 'B4.1', 'B4.2', 'B4.3',
                'B4.4', 'B4.5', 'B5.15',
            ], []],
            'Receptionist' => [Role::SCOPE_FACILITY, false, [
                'app.dashboard', 'B1.1', 'B1.2', 'B1.3', 'B1.5', 'B1.6', 'B1.7', 'B1.8',
                'B2.1', 'B2.3', 'B2.4', 'B2.6', 'B3.1', 'B3.2', 'B3.5', 'B3.6', 'B9.10',
            ], ['B9.10']],
            'Cashier' => [Role::SCOPE_FACILITY, true, [
                'app.dashboard', 'B1.2', 'B9.1', 'B9.2', 'B9.3', 'B9.5', 'B9.7',
                'B9.8', 'B9.9', 'B9.10', 'B9.11',
            ], []],
            'Pharmacist' => [Role::SCOPE_FACILITY, false, [
                'app.dashboard', 'B1.2', 'B1.3', 'B8.1', 'B8.2', 'B8.3', 'B8.4',
                'B8.5', 'B8.6', 'B8.7', 'B8.8', 'B10.8', 'B10.12',
            ], ['B8.6', 'B8.7', 'B10.12']],
            'Lab Technologist' => [Role::SCOPE_FACILITY, false, [
                'app.dashboard', 'B1.2', 'B6.1', 'B6.2', 'B6.3', 'B6.4', 'B6.5',
                'B6.6', 'B6.7', 'B6.8', 'B6.9', 'B6.10', 'B6.11', 'B6.12',
            ], ['B6.10', 'B6.12']],
            'Store Keeper' => [Role::SCOPE_FACILITY, false, [
                'app.dashboard', 'B10.1', 'B10.2', 'B10.3', 'B10.4', 'B10.5', 'B10.6',
                'B10.7', 'B10.8', 'B10.9', 'B10.10', 'B10.11', 'B10.12', 'B10.13',
            ], ['B10.5', 'B10.6', 'B10.12', 'B10.13']],
        ];

        foreach ($presets as $name => [$scope, $requiresMfa, $fullPages, $viewOnly]) {
            $role = Role::withoutCompanyScope(fn () => Role::updateOrCreate(
                ['company_id' => $this->companyId(), 'name' => $name],
                [
                    'is_system' => true,
                    'data_scope' => $scope,
                    'requires_mfa' => $requiresMfa,
                    'landing_page' => '/dashboard',
                    'description' => $name.' role.',
                    'active' => true,
                ]
            ));

            foreach ($fullPages as $key) {
                RolePermission::updateOrCreate(
                    ['role_id' => $role->id, 'page_key' => $key],
                    [
                        'can_view' => true,
                        'can_create' => ! in_array($key, $viewOnly, true),
                        'can_edit' => ! in_array($key, $viewOnly, true),
                        'can_void' => false,
                        'can_approve' => false,
                        'can_export' => false,
                    ]
                );
            }
        }

        // A1.6 defaults surfaced as editable settings.
        foreach ([
            'security.password_min_length' => '8',
            'security.password_require_uppercase' => '1',
            'security.password_require_lowercase' => '1',
            'security.password_require_number' => '1',
            'security.password_require_symbol' => '1',
            'security.password_check_breached' => '0',
            'security.password_expiry_days' => '0',
            'security.password_history' => '5',
            'security.max_failed_attempts' => '5',
            'security.lockout_minutes' => '15',
            'security.session_idle_minutes' => '30',
            'security.session_absolute_minutes' => '720',
            'security.single_session' => '0',
        ] as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key, 'company_id' => null],
                ['value' => $value, 'type' => 'string', 'module' => 'security']
            );
            Setting::forget($key);
        }

        // Link the admin account to the Administrator role + main branch access.
        $adminUser = User::withoutCompanyScope(fn () => User::where('email', 'hamisimzamo309@gmail.com')->first());

        if ($adminUser) {
            $adminUser->forceFill([
                'username' => $adminUser->username ?? 'sysadmin',
                'primary_role_id' => $admin->id,
                'default_branch_id' => $adminUser->branch_id,
                'email_verified_at' => $adminUser->email_verified_at ?? now(),
                'status' => User::STATUS_ACTIVE,
                'must_change_password' => false,
                'password_changed_at' => $adminUser->password_changed_at ?? now(),
            ])->save();

            if ($adminUser->branch_id) {
                $adminUser->facilities()->syncWithoutDetaching([$adminUser->branch_id]);
            }

            // Administrators hold every assignable target by default
            // (stores/departments/facilities/modalities — AdminAccess).
            \App\Support\AdminAccess::grantAll($adminUser);

            PasswordHistory::firstOrCreate(
                ['user_id' => $adminUser->id, 'password' => $adminUser->password]
            );
        }
    }

    protected function companyId(): int
    {
        return \App\Models\Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true])->id;
    }
}
