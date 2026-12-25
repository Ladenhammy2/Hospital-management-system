<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\InsurancePlan;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\PackageItem;
use App\Models\Patient;
use App\Models\PatientSponsor;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\Sponsor;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A9.18 insurance plans (sponsor products feeding patient_sponsors)
 *  + A9.21 packages (bundles expanding at charge time). */
class PlansAndPackagesTest extends TestCase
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

    /** No ServiceItem factory — create via the model like the other
     *  billing tests do (company comes from TenantContext). */
    protected function makeServiceItem(): ServiceItem
    {
        return ServiceItem::create([
            'code' => strtoupper(fake()->unique()->bothify('SVC-####')),
            'name' => fake()->unique()->words(2, true),
        ]);
    }

    // ---------------- A9.18 insurance plans ----------------

    public function test_plans_page_is_gated_and_crud_is_audited(): void
    {
        $this->get('/masters/insurance-plans')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/masters/insurance-plans')->assertForbidden();

        $this->grant($user, ['A9.18' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)
            ->get('/masters/insurance-plans')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/InsurancePlans'));

        $sponsor = Sponsor::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)
            ->post('/masters/insurance-plans', [
                'sponsor_id' => $sponsor->id, 'name' => 'Gold Cover',
                'copay_pct' => 15,
            ])->assertRedirect();

        $this->assertDatabaseHas('insurance_plans', [
            'sponsor_id' => $sponsor->id, 'name' => 'Gold Cover', 'copay_pct' => 15,
        ]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.18']);
    }

    public function test_plan_defaults_cascade_to_the_link(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $sponsor = Sponsor::factory()->create(['company_id' => $user->company_id, 'copay_pct' => 30]);
        $plan = InsurancePlan::factory()->create([
            'company_id' => $user->company_id, 'sponsor_id' => $sponsor->id,
            'copay_pct' => 15, 'coverage_limit' => 500000, 'covers_categories' => [2, 5],
        ]);

        $link = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'sponsor_id' => $sponsor->id,
            'insurance_plan_id' => $plan->id, 'copay_pct' => null, 'coverage_limit' => null,
        ]);

        // Plan wins over the sponsor's default; member override wins over the plan.
        $this->assertEquals(15.0, $link->copayPct());
        $this->assertEquals(500000.0, $link->coverageLimit());
        $this->assertTrue($link->coversCategory(5));
        $this->assertFalse($link->coversCategory(3));

        $link->forceFill(['copay_pct' => 5, 'covers_categories' => [3]])->save();
        $link->refresh();
        $this->assertEquals(5.0, $link->copayPct());
        $this->assertTrue($link->coversCategory(3));
        $this->assertFalse($link->coversCategory(5));
    }

    public function test_link_rejects_a_plan_from_another_sponsor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B1.8' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $sponsorA = Sponsor::factory()->create(['company_id' => $user->company_id]);
        $sponsorB = Sponsor::factory()->create(['company_id' => $user->company_id]);
        $planB = InsurancePlan::factory()->create([
            'company_id' => $user->company_id, 'sponsor_id' => $sponsorB->id,
        ]);
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)
            ->post("/patients/{$patient->id}/sponsors", [
                'sponsor_id' => $sponsorA->id,
                'insurance_plan_id' => $planB->id,
            ])->assertSessionHasErrors('insurance_plan_id');

        $this->actingAs($user)
            ->post("/patients/{$patient->id}/sponsors", [
                'sponsor_id' => $sponsorB->id,
                'insurance_plan_id' => $planB->id,
            ])->assertRedirect();

        $this->assertDatabaseHas('patient_sponsors', [
            'patient_id' => $patient->id, 'insurance_plan_id' => $planB->id,
        ]);
    }

    public function test_in_use_plan_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.18' => ['view', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $plan = InsurancePlan::factory()->create(['company_id' => $user->company_id]);
        PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'sponsor_id' => $plan->sponsor_id,
            'insurance_plan_id' => $plan->id,
        ]);

        $this->actingAs($user)
            ->delete("/masters/insurance-plans/{$plan->id}")
            ->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('insurance_plans', ['id' => $plan->id, 'deleted_at' => null]);
    }

    // ---------------- A9.21 packages ----------------

    public function test_packages_page_is_gated_and_crud_is_audited(): void
    {
        $this->get('/masters/packages')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/masters/packages')->assertForbidden();

        $this->grant($user, ['A9.21' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)
            ->get('/masters/packages')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/Packages'));

        $svc = $this->makeServiceItem();
        $this->actingAs($user)
            ->post('/masters/packages', [
                'name' => 'ANC Bundle', 'price' => 50000,
                'items' => [['service_item_id' => $svc->id, 'quantity' => 4]],
            ])->assertRedirect();

        $this->assertDatabaseHas('packages', ['name' => 'ANC Bundle', 'price' => 50000]);
        $this->assertDatabaseHas('package_items', ['service_item_id' => $svc->id, 'quantity' => 4]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A9.21']);
    }

    public function test_package_expands_to_priced_header_plus_zero_components(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view', 'create', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $svcA = $this->makeServiceItem();
        $svcB = $this->makeServiceItem();
        $package = Package::factory()->create(['company_id' => $user->company_id, 'price' => 50000]);
        PackageItem::create(['package_id' => $package->id, 'service_item_id' => $svcA->id, 'quantity' => 2]);
        PackageItem::create(['package_id' => $package->id, 'service_item_id' => $svcB->id, 'quantity' => 1]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-PKG01',
            'status' => 'unpaid', 'total' => 0, 'paid_total' => 0, 'source_type' => 'manual',
        ]);

        $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->id}/lines", [
                'package_id' => $package->id, 'quantity' => 1, 'reason' => 'ANC enrolment',
            ])->assertRedirect();

        $items = $invoice->fresh()->items()->orderBy('id')->get();
        $this->assertCount(3, $items);

        $header = $items->first();
        $this->assertEquals('package', $header->source_type);
        $this->assertEquals(50000.0, (float) $header->unit_price);
        $this->assertEquals(50000.0, (float) $invoice->fresh()->total);

        $components = $items->slice(1);
        $this->assertEqualsCanonicalizing([$svcA->id, $svcB->id], $components->pluck('service_item_id')->all());
        $this->assertTrue($components->every(fn ($i) => (float) $i->total === 0.0
            && $i->source_type === 'package_item' && $i->package_id === $package->id));
    }

    public function test_unpriced_package_bills_the_sum_of_resolved_tariffs(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B9.1' => ['view', 'create', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $svc = $this->makeServiceItem();
        ServiceItemPrice::create([
            'service_item_id' => $svc->id, 'patient_category_id' => null,
            'price' => 12000, 'effective_from' => now()->subDay()->toDateString(),
            'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $package = Package::factory()->create(['company_id' => $user->company_id, 'price' => null]);
        PackageItem::create(['package_id' => $package->id, 'service_item_id' => $svc->id, 'quantity' => 3]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-PKG02',
            'status' => 'unpaid', 'total' => 0, 'paid_total' => 0, 'source_type' => 'manual',
        ]);

        $this->actingAs($user)
            ->post("/billing/invoices/{$invoice->id}/lines", [
                'package_id' => $package->id, 'quantity' => 1, 'reason' => 'bundle charge',
            ])->assertRedirect();

        $header = $invoice->fresh()->items()->where('source_type', 'package')->first();
        $this->assertEquals(36000.0, (float) $header->unit_price);
    }

    public function test_charged_package_refuses_delete_and_bundled_item_counts_as_used(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.21' => ['view', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $svc = $this->makeServiceItem();
        $package = Package::factory()->create(['company_id' => $user->company_id, 'price' => 100]);
        PackageItem::create(['package_id' => $package->id, 'service_item_id' => $svc->id, 'quantity' => 1]);

        // Bundling marks the service item as in use.
        $this->assertTrue($svc->fresh()->isInUse());

        // Charged package → refuse delete.
        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $invoice = Invoice::create([
            'patient_id' => $patient->id,
            'invoice_number' => 'INV-PKG03',
            'status' => 'unpaid', 'total' => 0, 'paid_total' => 0, 'source_type' => 'manual',
        ]);
        $invoice->items()->create([
            'description' => $package->name, 'quantity' => 1, 'unit_price' => 100, 'total' => 100,
            'source_type' => 'package', 'source_id' => $package->id, 'package_id' => $package->id,
        ]);

        $this->actingAs($user)
            ->delete("/masters/packages/{$package->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('packages', ['id' => $package->id, 'deleted_at' => null]);
    }
}
