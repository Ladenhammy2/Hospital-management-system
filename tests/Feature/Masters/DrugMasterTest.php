<?php

namespace Tests\Feature\Masters;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\PatientCategory;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A8.3 — drug master with the merged A8.24 price fields on the
 *  same form: optional price posts an effective-dated DrugPrice row
 *  (category-scoped, dated), pending unless the actor holds A8.24S. */
class DrugMasterTest extends TestCase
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

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'TST-500',
            'name' => 'Test Drug 500mg',
            'description' => '',
            'display_order' => 0,
            'active' => true,
        ], $overrides);
    }

    public function test_create_drug_without_price_posts_no_price_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload())
            ->assertRedirect();

        $this->assertDatabaseHas('drugs', ['code' => 'TST-500']);
        $this->assertSame(0, DrugPrice::count());
    }

    // D-10 — blank code mints from the master's MC-* number sequence
    // (prefix + zero-padded counter, per company).
    public function test_blank_code_auto_generates_sequenced_codes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        foreach (['First Drug', 'Second Drug'] as $name) {
            $this->actingAs($user)
                ->post(route('masters.drugs.store'), $this->payload([
                    'code' => '', 'name' => $name,
                ]))
                ->assertRedirect();
        }

        $codes = Drug::orderBy('id')->pluck('code')->all();
        $this->assertSame(['DRU0001', 'DRU0002'], $codes);
    }

    public function test_typed_code_still_used_when_given(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload(['code' => 'MY-OWN']))
            ->assertRedirect();

        $this->assertDatabaseHas('drugs', ['code' => 'MY-OWN']);
    }

    public function test_blank_code_on_edit_keeps_existing_code(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit']]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => '', 'name' => $drug->name,
            ]))->assertRedirect();

        $this->assertSame($drug->code, $drug->fresh()->code);
    }

    public function test_create_drug_with_price_posts_pending_price_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'price' => '125.50',
            ]))
            ->assertRedirect();

        $price = DrugPrice::sole();
        $this->assertSame('pending', $price->status);
        $this->assertSame(125.50, (float) $price->price);
        $this->assertNull($price->patient_category_id);
        $this->assertSame(now()->toDateString(), $price->effective_from->toDateString());
    }

    public function test_a824s_holder_price_is_approved_immediately(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create'], 'A8.24S' => ['approve']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload(['price' => '200']))
            ->assertRedirect();

        $this->assertSame('approved', DrugPrice::sole()->status);
    }

    public function test_category_scoped_price_with_explicit_date(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'price' => '75',
                'price_patient_category_id' => $category->id,
                'price_effective_from' => '2025-06-01',
            ]))
            ->assertRedirect();

        $price = DrugPrice::sole();
        $this->assertSame($category->id, $price->patient_category_id);
        $this->assertSame('2025-06-01', $price->effective_from->toDateString());
    }

    public function test_generic_price_does_not_supersede_category_scoped_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'A8.24S' => ['approve']]);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        // Category-scoped price via an edit save.
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name,
                'price' => '500', 'price_patient_category_id' => $category->id,
            ]))->assertRedirect();

        // Generic price via a second edit save.
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name,
                'price' => '300',
            ]))->assertRedirect();

        $scoped = DrugPrice::where('patient_category_id', $category->id)->sole();
        $generic = DrugPrice::whereNull('patient_category_id')->sole();

        $this->assertSame('approved', $scoped->status);   // untouched
        $this->assertSame('approved', $generic->status);
    }

    public function test_new_generic_price_supersedes_older_generic(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'A8.24S' => ['approve']]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        foreach (['100', '200'] as $price) {
            $this->actingAs($user)
                ->put(route('masters.drugs.update', $drug), $this->payload([
                    'code' => $drug->code, 'name' => $drug->name, 'price' => $price,
                ]))->assertRedirect();
        }

        $rows = DrugPrice::orderBy('price')->get();
        $this->assertSame('superseded', $rows[0]->status);
        $this->assertSame('approved', $rows[1]->status);
    }
}
