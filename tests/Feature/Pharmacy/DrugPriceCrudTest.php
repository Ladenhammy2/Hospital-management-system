<?php

namespace Tests\Feature\Pharmacy;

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

/** A8.24 CRUD on pending rows: create → pending, edit in place,
 *  approve (Z-4), delete. Approved history is immutable (D-7) —
 *  updating a live price is a new pending row, never a mutation. */
class DrugPriceCrudTest extends TestCase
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

    protected function grant(User $user, array $grants): void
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
    }

    protected function drug(User $user): Drug
    {
        return Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
    }

    protected function priceRow(User $user, Drug $drug, array $overrides = []): DrugPrice
    {
        return DrugPrice::forceCreate($overrides + [
            'company_id' => $user->company_id,
            'drug_id' => $drug->id,
            'patient_category_id' => null,
            'price' => 25,
            'effective_from' => '2026-01-01',
            'status' => 'pending',
            'created_by' => $user->id,
        ]);
    }

    public function test_pending_price_row_can_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.24' => ['view', 'edit']]);
        $drug = $this->drug($user);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);
        $row = $this->priceRow($user, $drug);

        $this->actingAs($user)
            ->put(route('pharmacy.prices.update', $row), [
                'drug_id' => $drug->id,
                'patient_category_id' => $category->id,
                'price' => '42.50',
                'effective_from' => '2026-03-01',
            ])->assertRedirect();

        $fresh = $row->fresh();
        $this->assertSame(42.5, (float) $fresh->price);
        $this->assertSame($category->id, $fresh->patient_category_id);
        $this->assertSame('2026-03-01', $fresh->effective_from->toDateString());
        // Still pending — editing never skips the second-user approval.
        $this->assertTrue($fresh->isPending());
    }

    public function test_non_pending_price_rows_reject_updates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.24' => ['view', 'edit']]);
        $drug = $this->drug($user);
        $row = $this->priceRow($user, $drug, ['status' => 'approved']);

        $this->actingAs($user)
            ->put(route('pharmacy.prices.update', $row), [
                'drug_id' => $drug->id,
                'patient_category_id' => null,
                'price' => '999',
                'effective_from' => '2026-03-01',
            ])->assertRedirect()->assertSessionHas('error');

        // Immutable history (D-7) — nothing moved.
        $this->assertSame(25.0, (float) $row->fresh()->price);
    }

    public function test_update_requires_the_edit_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.24' => ['view']]);
        $drug = $this->drug($user);
        $row = $this->priceRow($user, $drug);

        $this->actingAs($user)
            ->put(route('pharmacy.prices.update', $row), [
                'drug_id' => $drug->id,
                'patient_category_id' => null,
                'price' => '42.50',
                'effective_from' => '2026-03-01',
            ])->assertForbidden();
    }
}
