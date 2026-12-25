<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugContraindication;
use App\Models\DrugInteraction;
use App\Models\GenericName;
use App\Models\Patient;
use App\Models\PatientCondition;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\StockBin;
use App\Models\Store;
use App\Models\StoreDrugLevel;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A8 items 5–7 — the C-2 safety scans (A8.15 interactions +
 *  A8.16 contraindications, both generic-keyed and re-scanned at
 *  sign), per-store min/max levels (A8.20) and stock bins (A8.21). */
class DrugSafetyAndStockTest extends TestCase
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

    protected function generic(User $user, string $name): GenericName
    {
        return GenericName::create([
            'code' => 'G'.fake()->unique()->numberBetween(1, 999),
            'name' => $name, 'company_id' => $user->company_id,
        ]);
    }

    protected function drug(User $user, string $name, ?int $genericId = null): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create([
            'company_id' => $user->company_id, 'name' => $name,
            'generic_name_id' => $genericId, 'is_consumable' => false,
        ]);
    }

    protected function consulting(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    protected function itemData(User $user, array $over = []): array
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return array_merge([
            'dose_amount' => 500,
            'dose_unit' => 'mg',
            'frequency_id' => \App\Models\Frequency::factory()->create(['company_id' => $user->company_id])->id,
            'duration_days' => 5,
            'quantity' => 15,
            'quantity_unit' => 'tab',
            'route_id' => \App\Models\AdministrationRoute::factory()->create(['company_id' => $user->company_id])->id,
        ], $over);
    }

    protected function sign(User $user, Visit $visit, array $overrides = [])
    {
        return $this->actingAs($user)
            ->post("/visits/{$visit->id}/consult/prescriptions/"
                .Prescription::sole()->id."/sign", ['overrides' => $overrides]);
    }

    // ---------------- A8.15 — interactions ----------------

    public function test_interaction_pair_crud_and_gating(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        [$a, $b] = [$this->generic($user, 'Warfarin'), $this->generic($user, 'Aspirin')];

        $this->actingAs($user)->post('/masters/drug-interactions', [
            'generic_a_id' => $a->id, 'generic_b_id' => $b->id, 'severity' => 'major',
        ])->assertForbidden();

        $this->grant($user, ['A8.15' => ['view', 'create', 'edit', 'void']]);
        // Reverse order — stores canonically.
        $this->actingAs($user)->post('/masters/drug-interactions', [
            'generic_a_id' => $b->id, 'generic_b_id' => $a->id, 'severity' => 'major',
            'description' => 'bleeding risk',
        ])->assertRedirect();

        $row = DrugInteraction::sole();
        $this->assertSame(min($a->id, $b->id), $row->generic_a_id);
        $this->assertSame(max($a->id, $b->id), $row->generic_b_id);

        // The same pair again → refused.
        $this->actingAs($user)->post('/masters/drug-interactions', [
            'generic_a_id' => $a->id, 'generic_b_id' => $b->id, 'severity' => 'minor',
        ])->assertSessionHasErrors('generic_b_id');

        $this->actingAs($user)->put("/masters/drug-interactions/{$row->id}", [
            'severity' => 'moderate', 'description' => 'bleeding risk',
        ])->assertRedirect();
        $this->assertSame('moderate', $row->fresh()->severity);
    }

    public function test_interaction_flags_item_and_gates_sign(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit'], 'B5.6' => ['view', 'create', 'edit'], 'B9.1' => ['view', 'create', 'edit', 'approve']]);
        TenantContext::set($user->company_id, $user->branch_id);

        [$a, $b] = [$this->generic($user, 'Warfarin'), $this->generic($user, 'Aspirin')];
        DrugInteraction::create([
            'company_id' => $user->company_id,
            'generic_a_id' => min($a->id, $b->id), 'generic_b_id' => max($a->id, $b->id),
            'severity' => 'major', 'description' => 'bleeding risk',
        ]);
        $d1 = $this->drug($user, 'Coumadin 5mg', $a->id);
        $d2 = $this->drug($user, 'Aspirin 75mg', $b->id);

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d1->id]));
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d2->id]));

        $flagged = PrescriptionItem::where('drug_id', $d2->id)->sole();
        $this->assertTrue($flagged->interaction_flag);
        $this->assertStringContainsString('Warfarin', $flagged->interaction_note);

        // Signing without a reason stops dead.
        $this->sign($user, $visit)->assertSessionHasErrors('sign');

        // A reasoned override signs.
        $this->sign($user, $visit, [$flagged->id => 'benefit outweighs risk — cardiology aware'])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame('signed', Prescription::sole()->status);
        $this->assertNotNull($flagged->fresh()->override_reason);
    }

    public function test_stale_interaction_flag_clears_at_sign(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit'], 'B5.6' => ['view', 'create', 'edit'], 'B9.1' => ['view', 'create', 'edit', 'approve']]);
        TenantContext::set($user->company_id, $user->branch_id);

        [$a, $b] = [$this->generic($user, 'Warfarin'), $this->generic($user, 'Aspirin')];
        DrugInteraction::create([
            'company_id' => $user->company_id,
            'generic_a_id' => min($a->id, $b->id), 'generic_b_id' => max($a->id, $b->id),
            'severity' => 'moderate',
        ]);
        $d1 = $this->drug($user, 'Coumadin 5mg', $a->id);
        $d2 = $this->drug($user, 'Aspirin 75mg', $b->id);

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d1->id]));
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d2->id]));

        // Remove the partner — the flag must clear on the re-scan.
        $flagged = PrescriptionItem::where('drug_id', $d2->id)->sole();
        $this->actingAs($user)->delete("/visits/{$visit->id}/consult/prescriptions/items/"
            .PrescriptionItem::where('drug_id', $d1->id)->sole()->id);

        $this->sign($user, $visit)->assertSessionDoesntHaveErrors();
        $this->assertFalse($flagged->fresh()->interaction_flag);
    }

    public function test_minor_interaction_advises_without_gating(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit'], 'B5.6' => ['view', 'create', 'edit'], 'B9.1' => ['view', 'create', 'edit', 'approve']]);
        TenantContext::set($user->company_id, $user->branch_id);

        [$a, $b] = [$this->generic($user, 'Cetirizine'), $this->generic($user, 'Paracetamol')];
        DrugInteraction::create([
            'company_id' => $user->company_id,
            'generic_a_id' => min($a->id, $b->id), 'generic_b_id' => max($a->id, $b->id),
            'severity' => 'minor', 'description' => 'mild additive sedation',
        ]);
        $d1 = $this->drug($user, 'Cetriz 10', $a->id);
        $d2 = $this->drug($user, 'PCM 500', $b->id);

        $visit = $this->consulting($user);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d1->id]));
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $d2->id]));

        $item = PrescriptionItem::where('drug_id', $d2->id)->sole();
        $this->assertFalse($item->interaction_flag);
        $this->assertNotNull($item->interaction_note); // advisory still lands on the line

        $this->sign($user, $visit)->assertSessionDoesntHaveErrors();
    }

    // ---------------- A8.16 — contraindications ----------------

    public function test_contraindication_crud_and_sign_gate(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'A8.16' => ['view', 'create', 'edit', 'void'],
            'B5.2' => ['view', 'edit'], 'B5.6' => ['view', 'create', 'edit'],
            'B9.1' => ['view', 'create', 'edit', 'approve'],
        ]);
        TenantContext::set($user->company_id, $user->branch_id);
        $mtx = $this->generic($user, 'Methotrexate');

        // At least one matcher is required.
        $this->actingAs($user)->post('/masters/drug-contraindications', [
            'generic_name_id' => $mtx->id,
            'severity' => 'major',
        ])->assertSessionHasErrors();
        $this->actingAs($user)->post('/masters/drug-contraindications', [
            'generic_name_id' => $mtx->id, 'condition' => 'pregnan',
            'severity' => 'major', 'warning' => 'teratogenic',
        ])->assertRedirect();
        $this->assertDatabaseHas('drug_contraindications', ['generic_name_id' => $mtx->id]);

        $drug = $this->drug($user, 'MTX 2.5mg', $mtx->id);
        $visit = $this->consulting($user);
        PatientCondition::create([
            'patient_id' => $visit->patient_id, 'name' => 'Pregnancy confirmed',
            'status' => 'active',
        ]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/prescriptions/items",
            $this->itemData($user, ['drug_id' => $drug->id]));

        $item = PrescriptionItem::sole();
        $this->assertTrue($item->contraindication_flag);
        $this->assertStringContainsString('Pregnancy', $item->contraindication_note);

        $this->sign($user, $visit)->assertSessionHasErrors('sign');
        $this->sign($user, $visit, [$item->id => 'oncology decision — monitored'])
            ->assertSessionDoesntHaveErrors();
    }

    // ---------------- A8.20 — per-store levels ----------------

    protected function pharmacyStore(User $user): Store
    {
        $store = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'pharmacy', 'active' => true, 'allow_negative' => false,
        ]);
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    public function test_store_levels_override_global_reorder(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B8.6' => ['view', 'create', 'edit', 'void']]);
        TenantContext::set($user->company_id, $user->branch_id);
        $store = $this->pharmacyStore($user);
        $drug = $this->drug($user, 'Amoxil 250', null);
        $drug->forceFill(['reorder_level' => 5])->save();

        // Global level: balance 0 ≤ 5 → LOW.
        $this->actingAs($user)->post('/pharmacy/stock/levels', [
            'drug_id' => $drug->id, 'min_level' => 20, 'max_level' => 100,
        ])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('store_drug_levels', [
            'store_id' => $store->id, 'drug_id' => $drug->id, 'min_level' => 20, 'max_level' => 100,
        ]);

        // Both blank → the override row is removed.
        $this->actingAs($user)->post('/pharmacy/stock/levels', [
            'drug_id' => $drug->id, 'min_level' => null, 'max_level' => null,
        ])->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('store_drug_levels', ['drug_id' => $drug->id]);

        // max < min is invalid.
        $this->actingAs($user)->post('/pharmacy/stock/levels', [
            'drug_id' => $drug->id, 'min_level' => 50, 'max_level' => 10,
        ])->assertSessionHasErrors('max_level');
    }

    // ---------------- A8.21 — bins ----------------

    public function test_bins_crud_receive_and_delete_guard(): void
    {
        $user = $this->makeUser();
        $this->grant($user, [
            'A8.21' => ['view', 'create', 'edit', 'void'],
            'B8.6' => ['view', 'create', 'edit', 'void'],
        ]);
        TenantContext::set($user->company_id, $user->branch_id);
        $store = $this->pharmacyStore($user);
        $drug = $this->drug($user, 'Amoxil 250', null);

        $this->actingAs($user)->post('/masters/stock-bins', [
            'store_id' => $store->id, 'code' => 'A1', 'name' => 'Shelf A row 1',
        ])->assertRedirect();
        $bin = StockBin::sole();
        $this->assertSame($store->id, $bin->store_id);

        // Receipt puts the batch in the bin.
        $this->actingAs($user)->post('/pharmacy/stock/receive', [
            'drug_id' => $drug->id, 'quantity' => 30, 'batch_no' => 'B100',
            'bin_id' => $bin->id,
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame($bin->id, \App\Models\PharmacyBatch::sole()->bin_id);

        // A bin with batches refuses delete.
        $this->actingAs($user)->delete("/masters/stock-bins/{$bin->id}")
            ->assertSessionHasErrors();
        $this->assertNull($bin->fresh()->deleted_at);

        // A bin in a different store can't take this store's receipt.
        $otherStore = Store::factory()->create([
            'company_id' => $user->company_id,
            'store_type' => 'pharmacy', 'active' => true,
        ]);
        $foreign = StockBin::create([
            'company_id' => $user->company_id, 'store_id' => $otherStore->id,
            'code' => 'X1', 'name' => 'Foreign bin',
        ]);
        $this->actingAs($user)->post('/pharmacy/stock/receive', [
            'drug_id' => $drug->id, 'quantity' => 5, 'batch_no' => 'B200',
            'bin_id' => $foreign->id,
        ])->assertSessionHasErrors('bin_id');
    }
}
