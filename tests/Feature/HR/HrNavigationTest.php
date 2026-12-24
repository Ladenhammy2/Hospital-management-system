<?php

namespace Tests\Feature\HR;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 8 — every sidebar HRM link must resolve to a working GET page
 *  for a user holding the matching view capability, and must refuse
 *  users without it (deny-by-default). */
class HrNavigationTest extends TestCase
{
    use RefreshDatabase;

    /** Sidebar HRM children → required view cap (null = visible to all). */
    private const LINKS = [
        '/hr/staff' => 'A3.1',
        '/hr/roster' => 'B13.3',
        '/hr/attendance' => 'B13.1',
        '/hr/leaves' => 'B13.2',
        '/hr/payroll' => 'B13.4',
        '/hr/my-payslips' => null,
        '/hr/designations' => 'A3.2',
        '/hr/shift-definitions' => 'A3.6',
        '/hr/leave-types' => 'A3.7',
        '/hr/holidays' => 'A3.8',
        '/hr/qualification-types' => 'A3.9',
    ];

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);

        return $user;
    }

    protected function grantAll(User $user): void
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test HR Admin '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach (['A3.1', 'A3.2', 'A3.6', 'A3.7', 'A3.8', 'A3.9', 'B13.1', 'B13.2', 'B13.3', 'B13.4'] as $key) {
            RolePermission::create([
                'role_id' => $role->id, 'page_key' => $key,
                'can_view' => true, 'can_create' => true, 'can_edit' => true,
                'can_void' => true, 'can_approve' => true, 'can_export' => true,
            ]);
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();
    }

    public function test_every_sidebar_hrm_link_returns_a_page(): void
    {
        $user = $this->makeUser();
        $this->grantAll($user);

        foreach (self::LINKS as $uri => $key) {
            TenantContext::set($user->company_id, $user->branch_id);
            $this->actingAs($user)->get($uri)->assertOk("{$uri} (cap ".($key ?? 'none').") must render");
        }
    }

    public function test_capped_pages_deny_users_without_the_cap(): void
    {
        $user = $this->makeUser();
        // No role at all — deny by default.
        foreach (self::LINKS as $uri => $key) {
            if ($key === null) {
                continue; // My Payslips is intentionally open to any staff user.
            }
            TenantContext::set($user->company_id, $user->branch_id);
            $this->actingAs($user)->get($uri)->assertForbidden("{$uri} must require {$key}.view");
        }

        // Self-service still works for the same unprivileged user.
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->get('/hr/my-payslips')->assertOk();
    }
}
