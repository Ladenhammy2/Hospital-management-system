<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugClass;
use App\Models\DrugUomConversion;
use App\Models\Duration;
use App\Models\GenericName;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use App\Models\Manufacturer;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SigTemplate;
use App\Models\StorageCondition;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A8 items 1–4 — the drug-side masters (A8.1/2/4/5/13/19) wired onto
 *  the drug form, the Rx-writing vocabularies (A8.10 sig templates +
 *  A8.11 durations), pack↔unit conversions (A8.12) and the A8.17
 *  formulary flag + soft warning feed. */
class DrugMastersTest extends TestCase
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

    protected function seedMasters(User $user): array
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $cid = $user->company_id;

        return [
            'category' => ItemCategory::create(['code' => 'C01', 'name' => 'Medicines', 'company_id' => $cid]),
            'generic' => GenericName::create(['code' => 'G01', 'name' => 'Amoxicillin', 'company_id' => $cid]),
            'drug_class' => DrugClass::create(['code' => 'K01', 'name' => 'Penicillins', 'company_id' => $cid]),
            'manufacturer' => Manufacturer::create(['code' => 'M01', 'name' => 'ACME Pharma', 'company_id' => $cid]),
            'storage' => StorageCondition::create(['code' => 'S01', 'name' => 'Room temp', 'company_id' => $cid]),
        ];
    }

    public function test_drug_masters_gate_and_crud(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post('/masters/item-categories', ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->post('/masters/generic-names', ['name' => 'X'])->assertForbidden();
        $this->actingAs($user)->post('/masters/storage-conditions', ['name' => 'X'])->assertForbidden();

        $this->grant($user, [
            'A8.1' => ['view', 'create', 'edit', 'void'],
            'A8.4' => ['view', 'create', 'edit', 'void'],
            'A8.19' => ['view', 'create', 'edit', 'void'],
        ]);

        $this->actingAs($user)->post('/masters/item-categories', ['name' => 'Medicines'])->assertRedirect();
        $this->actingAs($user)->post('/masters/generic-names', ['name' => 'Paracetamol'])->assertRedirect();
        $this->actingAs($user)->post('/masters/storage-conditions', ['name' => 'Cold chain 2-8°C'])->assertRedirect();

        $this->assertDatabaseHas('item_categories', ['name' => 'Medicines', 'company_id' => $user->company_id]);
        $this->assertDatabaseHas('generic_names', ['name' => 'Paracetamol']);
        $this->assertDatabaseHas('storage_conditions', ['name' => 'Cold chain 2-8°C']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'module' => 'masters']);
    }

    public function test_subcategory_carries_parent_and_guards_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'A8.1' => ['view', 'create', 'edit', 'void'],
            'A8.2' => ['view', 'create', 'edit', 'void'],
        ]);
        $s = $this->seedMasters($user);

        $this->actingAs($user)->post('/masters/item-subcategories', [
            'name' => 'Tablets', 'item_category_id' => $s['category']->id,
        ])->assertRedirect();

        $sub = ItemSubcategory::where('name', 'Tablets')->firstOrFail();
        $this->assertSame($s['category']->id, $sub->item_category_id);

        // A category owning sub-categories is in use — delete refused.
        $this->actingAs($user)->delete("/masters/item-categories/{$s['category']->id}")
            ->assertSessionHasErrors();
        $this->assertNull($s['category']->fresh()->deleted_at);
    }

    public function test_sig_and_duration_masters_feed_vocab_shape(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'A8.10' => ['view', 'create', 'edit', 'void'],
            'A8.11' => ['view', 'create', 'edit', 'void'],
        ]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post('/masters/sig-templates', ['name' => 'after food'])->assertRedirect();
        $this->actingAs($user)->post('/masters/durations', ['name' => '1 week', 'days' => 7])->assertRedirect();

        $this->assertDatabaseHas('sig_templates', ['name' => 'after food']);
        $this->assertDatabaseHas('durations', ['name' => '1 week', 'days' => 7]);
    }

    public function test_drug_form_accepts_six_fks_and_formulary(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit', 'void']]);
        $s = $this->seedMasters($user);
        $sub = ItemSubcategory::create(['code' => 'C02', 'name' => 'Tablets',
            'item_category_id' => $s['category']->id, 'company_id' => $user->company_id]);

        $this->actingAs($user)->post('/masters/drugs', [
            'name' => 'Amoxil', 'strength' => '250mg',
            'item_category_id' => $s['category']->id,
            'item_subcategory_id' => $sub->id,
            'generic_name_id' => $s['generic']->id,
            'drug_class_id' => $s['drug_class']->id,
            'manufacturer_id' => $s['manufacturer']->id,
            'storage_condition_id' => $s['storage']->id,
            'is_formulary' => '0',
        ])->assertRedirect();

        $drug = Drug::where('name', 'Amoxil')->firstOrFail();
        $this->assertSame($s['category']->id, $drug->item_category_id);
        $this->assertSame($s['generic']->id, $drug->generic_name_id);
        $this->assertFalse((bool) $drug->is_formulary);
    }

    public function test_drug_form_rejects_cross_tenant_fk(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        // A master row in ANOTHER company must not validate.
        $other = new ItemCategory;
        $other->forceFill(['code' => 'X', 'name' => 'Foreign',
            'company_id' => Company::factory()->create()->id])->save();

        $this->actingAs($user)->post('/masters/drugs', [
            'name' => 'Hacker Drug', 'item_category_id' => $other->id,
        ])->assertSessionHasErrors('item_category_id');
        $this->assertDatabaseMissing('drugs', ['name' => 'Hacker Drug']);
    }

    public function test_in_use_master_refuses_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'A8.3' => ['view', 'create', 'edit', 'void'],
            'A8.1' => ['view', 'create', 'edit', 'void'],
            'A8.5' => ['view', 'create', 'edit', 'void'],
        ]);
        $s = $this->seedMasters($user);

        Drug::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Augmentin',
            'item_category_id' => $s['category']->id, 'drug_class_id' => $s['drug_class']->id,
        ]);

        $this->actingAs($user)->delete("/masters/item-categories/{$s['category']->id}")->assertSessionHasErrors();
        $this->actingAs($user)->delete("/masters/drug-classes/{$s['drug_class']->id}")->assertSessionHasErrors();
        $this->assertNull($s['category']->fresh()->deleted_at);
        $this->assertNull($s['drug_class']->fresh()->deleted_at);
    }

    public function test_drug_search_flags_non_formulary_and_generic(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.6' => ['view', 'create', 'edit']]);
        $s = $this->seedMasters($user);

        Drug::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Amoxil Susp',
            'is_formulary' => false, 'generic_name_id' => $s['generic']->id, 'is_consumable' => false,
        ]);
        Drug::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Amox Duo',
            'is_formulary' => true, 'is_consumable' => false,
        ]);

        $rows = $this->actingAs($user)->get('/drugs/search?q=amox')->assertOk()->json();
        $byName = collect($rows)->keyBy('name');

        $this->assertFalse($byName['Amoxil Susp']['is_formulary']);
        $this->assertSame('Amoxicillin', $byName['Amoxil Susp']['generic']);
        $this->assertTrue($byName['Amox Duo']['is_formulary']);
    }

    public function test_consult_page_carries_sig_and_duration_vocab(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'B5.2' => ['view', 'edit'], 'B5.6' => ['view', 'create', 'edit'],
            'A8.10' => ['view'], 'A8.11' => ['view'],
        ]);
        TenantContext::set($user->company_id, $user->branch_id);
        SigTemplate::create(['code' => 'T1', 'name' => 'after food', 'company_id' => $user->company_id]);
        Duration::create(['code' => 'D1', 'name' => '1 week', 'days' => 7, 'company_id' => $user->company_id]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $service = app(VisitService::class);
        $visit = $service->checkInWalkIn($patient, null, 'walk_in', 'cough', $user);
        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);
        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('prescriptionVocab.sig_templates.0.text', 'after food')
                ->where('prescriptionVocab.durations.0.days', 7));
    }

    public function test_uom_conversions_crud_and_guards(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.12' => ['view', 'create', 'edit', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $tab = UnitOfMeasure::create(['code' => 'U1', 'name' => 'tab', 'company_id' => $user->company_id]);
        $box = UnitOfMeasure::create(['code' => 'U2', 'name' => 'box', 'company_id' => $user->company_id]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'base_uom_id' => $tab->id]);
        $noBase = Drug::factory()->create(['company_id' => $user->company_id, 'base_uom_id' => null]);

        // No base unit → refused.
        $this->actingAs($user)->post('/masters/uom-conversions', [
            'drug_id' => $noBase->id, 'uom_id' => $box->id, 'factor' => 10,
        ])->assertSessionHasErrors('drug_id');

        // The base unit itself → refused.
        $this->actingAs($user)->post('/masters/uom-conversions', [
            'drug_id' => $drug->id, 'uom_id' => $tab->id, 'factor' => 1,
        ])->assertSessionHasErrors('uom_id');

        // Valid: 1 box = 30 tabs.
        $this->actingAs($user)->post('/masters/uom-conversions', [
            'drug_id' => $drug->id, 'uom_id' => $box->id, 'factor' => 30,
        ])->assertRedirect();

        // Duplicate (drug, uom) pair → refused.
        $this->actingAs($user)->post('/masters/uom-conversions', [
            'drug_id' => $drug->id, 'uom_id' => $box->id, 'factor' => 12,
        ])->assertSessionHasErrors('uom_id');

        // Stock math resolves through the factor.
        $this->assertSame(60.0, $drug->fresh()->toBaseQty(2, $box->id));
        $this->assertSame(5.0, $drug->fresh()->toBaseQty(5, $tab->id));
        $this->assertNull($drug->fresh()->toBaseQty(5, 99999));

        $c = DrugUomConversion::where('drug_id', $drug->id)->firstOrFail();
        $this->actingAs($user)->delete("/masters/uom-conversions/{$c->id}")->assertRedirect();
        $this->assertDatabaseMissing('drug_uom_conversions', ['id' => $c->id]);
    }
}
