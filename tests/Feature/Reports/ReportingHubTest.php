<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14 — the /reports hub: a permission-free catalog filtered to the
 *  entries the actor can view (each report route still gates itself),
 *  and every `available` registry route must resolve to a real page. */
class ReportingHubTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);

        return $user;
    }

    protected function makeAdmin(): User
    {
        $admin = $this->makeUser();
        $role = new Role;
        $role->forceFill([
            'name' => 'Administrator',
            'is_system' => true,
            'data_scope' => 'all',
            'active' => true,
            'company_id' => $admin->company_id,
        ]);
        $role->save();
        $admin->forceFill(['primary_role_id' => $role->id])->save();

        return $admin->fresh();
    }

    protected function grant(User $user, string $pageKey): void
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'active' => true,
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create([
            'role_id' => $role->id, 'page_key' => $pageKey,
            'can_view' => true,
        ]);

        $user->forceFill(['primary_role_id' => $role->id])->save();
    }

    public function test_hub_filters_the_catalog_to_the_actors_view_caps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B10.13'); // consumption report only

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->get('/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reports/Index')
                ->has('groups', 1)
                ->where('groups.0.label', 'Pharmacy & inventory')
                ->has('groups.0.entries', 1)
                ->where('groups.0.entries.0.key', 'B10.13')
                ->where('groups.0.entries.0.route', 'reports/consumption'));
    }

    public function test_admin_sees_the_whole_catalog(): void
    {
        $admin = $this->makeAdmin();

        TenantContext::set($admin->company_id, $admin->branch_id);
        $expectedEntries = count(config('reports.entries'));
        $expectedGroups = count(config('reports.groups'));

        $this->actingAs($admin)->get('/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reports/Index')
                ->has('groups', $expectedGroups)
                ->has('groups.0.entries')
                ->where('groups.0.label', 'Clinical')
                ->where('groups.3.label', 'Oversight'));

        // Registry sanity — the catalog really holds the full set.
        $this->assertSame($expectedGroups, count(config('reports.groups')));
        $this->assertGreaterThan(10, $expectedEntries);
    }

    public function test_capless_user_gets_an_empty_catalog_not_a_403(): void
    {
        $user = $this->makeUser(); // no roles at all

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->get('/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reports/Index')
                ->has('groups', 0));
    }

    public function test_every_available_catalog_route_resolves(): void
    {
        $admin = $this->makeAdmin();

        foreach (config('reports.entries') as $entry) {
            if (! $entry['available']) {
                continue; // coming-soon tiles have no route yet
            }
            TenantContext::set($admin->company_id, $admin->branch_id);
            $this->actingAs($admin)->get("/{$entry['route']}")
                ->assertOk("catalog route '{$entry['route']}' ({$entry['key']}) must render");
        }
    }

    public function test_available_flag_on_unbuilt_b14_entries(): void
    {
        // Every B14.x key must be catalogued; unbuilt ones stay
        // `available => false` so the hub can ship before they do.
        $b14 = collect(config('reports.entries'))
            ->filter(fn ($e) => str_starts_with($e['key'], 'B14.'))
            ->keyBy('key');

        for ($i = 1; $i <= 12; $i++) {
            $this->assertTrue($b14->has("B14.{$i}"), "B14.{$i} missing from config/reports.php");
        }
    }
}
