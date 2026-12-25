<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\CashierCounter;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\PatientCategory;
use App\Models\PriceList;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceCategory;
use App\Models\ServiceItem;
use App\Models\Sponsor;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A9.3 price lists + A9.2 service categories + A9.11 cashier counters:
 *  three thin masters — the category select on A9.1's item form and
 *  the counter select on the B9.8 shift-open dialog are the consumers. */
class A9MastersTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();
        $user->refresh();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'MAIN',
            'name' => 'Main row',
            'description' => 'A master row',
            'display_order' => 1,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    // ---------------- gating ----------------

    public function test_guests_are_redirected_for_all_three(): void
    {
        $this->get('/masters/price-lists')->assertRedirect('/login');
        $this->get('/masters/service-categories')->assertRedirect('/login');
        $this->get('/masters/cashier-counters')->assertRedirect('/login');
    }

    public function test_each_page_denies_without_its_own_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/masters/price-lists')->assertForbidden();
        $this->actingAs($user)->get('/masters/service-categories')->assertForbidden();
        $this->actingAs($user)->get('/masters/cashier-counters')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.3']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.2']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A9.11']);
    }

    // ---------------- A9.3 price lists ----------------

    public function test_price_list_crud_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.3' => ['view', 'create', 'edit']]);

        $this->actingAs($user)->post('/masters/price-lists',
            $this->payload(['name' => 'Corporate tariff']))->assertSessionHasNoErrors();

        $list = PriceList::where('name', 'Corporate tariff')->firstOrFail();
        $this->assertSame($user->company_id, $list->company_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.3']);

        $this->actingAs($user)->put("/masters/price-lists/{$list->id}",
            $this->payload(['name' => 'Corporate tariff B']))->assertSessionHasNoErrors();
        $this->assertSame('Corporate tariff B', $list->fresh()->name);
    }

    public function test_price_list_in_use_via_category_or_sponsor_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.3' => ['view', 'void']]);

        // Referenced by a patient category → blocked.
        $viaCategory = PriceList::factory()->create(['company_id' => $user->company_id]);
        PatientCategory::factory()->create([
            'company_id' => $user->company_id,
            'default_price_list_id' => $viaCategory->id,
        ]);
        $this->actingAs($user)->delete("/masters/price-lists/{$viaCategory->id}")
            ->assertSessionHasErrors('delete');

        // Referenced by a sponsor → also blocked.
        $viaSponsor = PriceList::factory()->create(['company_id' => $user->company_id]);
        Sponsor::factory()->create([
            'company_id' => $user->company_id,
            'default_price_list_id' => $viaSponsor->id,
        ]);
        $this->actingAs($user)->delete("/masters/price-lists/{$viaSponsor->id}")
            ->assertSessionHasErrors('delete');

        // Unreferenced → deletable.
        $free = PriceList::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)->delete("/masters/price-lists/{$free->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('price_lists', ['id' => $free->id]);
    }

    // ---------------- A9.2 service categories ----------------

    public function test_service_item_takes_a_category_and_list_shows_it(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.2' => ['view', 'create'], 'A9.1' => ['view', 'create', 'edit']]);
        $category = ServiceCategory::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/masters/service-items', $this->payload([
            'code' => 'CONS-GEN', 'name' => 'General consultation',
            'service_category_id' => $category->id,
        ]))->assertSessionHasNoErrors();

        $item = ServiceItem::where('code', 'CONS-GEN')->firstOrFail();
        $this->assertSame($category->id, $item->service_category_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.1']);

        // The index surfaces the category label and the picker options.
        $response = $this->actingAs($user)->get('/masters/service-items');
        $props = $response->original->getData()['page']['props'];
        $this->assertContains($category->id, collect($props['categoryOptions'])->pluck('id'));
        $this->assertSame($category->name, collect($props['rows'])->firstWhere('id', $item->id)['category']);
    }

    public function test_service_item_rejects_other_companys_category(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.1' => ['view', 'create']]);
        $otherCompanyCategory = ServiceCategory::factory()->create(); // different company

        $this->actingAs($user)->post('/masters/service-items', $this->payload([
            'name' => 'Cross-tenant try',
            'service_category_id' => $otherCompanyCategory->id,
        ]))->assertSessionHasErrors('service_category_id');
    }

    public function test_category_with_items_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.2' => ['view', 'void']]);
        $category = ServiceCategory::factory()->create(['company_id' => $user->company_id]);

        TenantContext::set($user->company_id, $user->branch_id);
        ServiceItem::create([
            'code' => 'X1', 'name' => 'Categorised item',
            'service_category_id' => $category->id,
        ]);

        $this->actingAs($user)->delete("/masters/service-categories/{$category->id}")
            ->assertSessionHasErrors('delete');
    }

    // ---------------- A9.11 cashier counters ----------------

    public function test_counter_crud_and_shift_citation_blocks_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.11' => ['view', 'create', 'void']]);

        $this->actingAs($user)->post('/masters/cashier-counters',
            $this->payload(['name' => 'Main till']))->assertSessionHasNoErrors();
        $counter = CashierCounter::where('name', 'Main till')->firstOrFail();
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.11']);

        // A shift citing the counter name blocks delete (D-8 snapshot).
        TenantContext::set($user->company_id, $user->branch_id);
        CashierShift::create([
            'cashier_id' => $user->id,
            'shift_number' => 'CSH-T00001',
            'counter' => 'Main till',
            'opening_float' => 0,
            'status' => 'closed',
            'opened_at' => now(),
        ]);

        $this->actingAs($user)->delete("/masters/cashier-counters/{$counter->id}")
            ->assertSessionHasErrors('delete');
    }

    public function test_shifts_index_sends_counter_options(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.8' => ['view', 'create']]);

        CashierCounter::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Pharmacy till', 'active' => true,
        ]);
        CashierCounter::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Dead till', 'active' => false,
        ]);

        $response = $this->actingAs($user)->get('/shifts');
        $response->assertOk();
        $props = $response->original->getData()['page']['props'];

        $this->assertEquals(['Pharmacy till'], $props['counterOptions']);
    }
}
