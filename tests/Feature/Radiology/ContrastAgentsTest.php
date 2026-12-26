<?php

namespace Tests\Feature\Radiology;

use App\Models\Allergen;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ContrastAgent;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A7.5 — the contrast-agent registry feeds three consumers:
 *  - `imaging_tests.contrast_agent_id` — a study's default pick.
 *  - `imaging_contrast_checklists` — the administered agent + dose.
 *  - the order-time allergy matcher (`contrast_flag`), which now
 *    binds registered agent names + classes, not just the generic
 *    'contrast'/'iodin' strings.
 */
class ContrastAgentsTest extends TestCase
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
        $user->unsetRelation('primaryRole');

        return $role;
    }

    protected function agent(User $user, array $over = []): ContrastAgent
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ContrastAgent::create(array_merge([
            'code' => 'CA-'.fake()->unique()->numberBetween(10, 9999),
            'name' => 'Omnipaque '.fake()->unique()->numberBetween(10, 9999),
            'agent_type' => 'iodinated',
            'default_dose' => '100 mL IV',
            'active' => true,
        ], $over));
    }

    protected function desk(User $user): User
    {
        $this->grant($user, [
            'B7.1' => ['view'],
            'B7.2' => ['view', 'create', 'edit'],
            'A7.5' => ['view', 'create', 'edit', 'void'],
        ]);

        return $user;
    }

    protected function orderedItem(User $user, array $testOver = [], array $itemOver = []): ImagingOrderItem
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingOrderItem::factory()->create(array_merge([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create(array_merge(
                ['company_id' => $user->company_id], $testOver))->id,
        ], $itemOver));
    }

    // ---------- the master itself ----------

    public function test_the_registry_crud_is_a7_5_gated(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, ['A7.5' => ['view', 'create', 'edit', 'void']]);

        $this->actingAs($admin)->post('/masters/contrast-agents', [
            'name' => 'Gadovist', 'agent_type' => 'gadolinium',
            'concentration' => '1.0 mmol/mL', 'default_dose' => '15 mL IV',
            'active' => true, 'display_order' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('contrast_agents', ['name' => 'Gadovist', 'agent_type' => 'gadolinium']);

        // A cited agent refuses delete — deactivate instead (D-7).
        $agent = $this->agent($admin ?? $desk);
        $this->orderedItem($admin, ['uses_contrast' => true, 'contrast_agent_id' => $agent->id]);
        $this->assertTrue($agent->fresh()->isInUse());
        $this->actingAs($admin)->delete("/masters/contrast-agents/{$agent->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('contrast_agents', ['id' => $agent->id, 'deleted_at' => null]);
    }

    // ---------- order-time allergy match ----------

    public function test_a_registered_agent_name_now_matches_the_contrast_allergy(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $agent = $this->agent($user, ['name' => 'Visipaque-320']); // odd name, no 'contrast'/'iodin' token

        $patient = Patient::factory()->create(['company_id' => $user->company_id]);
        PatientAllergy::factory()->create([
            'patient_id' => $patient->id,
            'allergen_id' => Allergen::factory()->create([
                'company_id' => $user->company_id,
                'name' => 'Visipaque-320 reaction', 'category' => 'drug',
            ]),
        ]);

        $svc = app(\App\Services\ImagingOrderService::class);
        $check = new \ReflectionMethod($svc, 'hasContrastAllergy');
        $check->setAccessible(true);
        $this->assertTrue($check->invoke($svc, $patient->fresh()));
    }

    public function test_an_agent_class_token_also_matches_and_inactive_agents_do_not(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->agent($user, ['name' => 'Dye X', 'agent_type' => 'gadolinium']);

        $patient = Patient::factory()->create(['company_id' => $user->company_id]);
        PatientAllergy::factory()->create([
            'patient_id' => $patient->id,
            'allergen_id' => Allergen::factory()->create([
                'company_id' => $user->company_id, 'name' => 'All gadolinium agents', 'category' => 'drug',
            ]),
        ]);

        $svc = app(\App\Services\ImagingOrderService::class);
        $check = new \ReflectionMethod($svc, 'hasContrastAllergy');
        $check->setAccessible(true);
        $this->assertTrue($check->invoke($svc, $patient->fresh()));

        // Deactivate the only gadolinium agent → the class token leaves
        // the vocabulary and the same allergy no longer binds.
        ContrastAgent::query()->update(['active' => false]);
        TenantContext::set($user->company_id, $user->branch_id);
        $this->assertFalse($check->invoke(app(\App\Services\ImagingOrderService::class), $patient->fresh()));
    }

    public function test_the_other_class_never_becomes_a_match_token(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->agent($user, ['name' => 'BlueDye', 'agent_type' => 'other']);

        $patient = Patient::factory()->create(['company_id' => $user->company_id]);
        PatientAllergy::factory()->create([
            'patient_id' => $patient->id,
            'allergen_id' => Allergen::factory()->create([
                'company_id' => $user->company_id, 'name' => 'Other miscellaneous', 'category' => 'drug',
            ]),
        ]);

        $svc = app(\App\Services\ImagingOrderService::class);
        $check = new \ReflectionMethod($svc, 'hasContrastAllergy');
        $check->setAccessible(true);
        // 'other' must NOT tokenize — only the agent's own name binds.
        $this->assertFalse($check->invoke($svc, $patient->fresh()));
    }

    // ---------- the checklist records agent + dose ----------

    public function test_the_checklist_records_the_agent_and_dose(): void
    {
        $desk = $this->desk($this->makeUser());
        $agent = $this->agent($admin ?? $desk);
        $item = $this->orderedItem($desk, ['uses_contrast' => true, 'contrast_agent_id' => $agent->id]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true,
            'contrast_agent_id' => $agent->id, 'dose' => '80 mL IV',
        ])->assertRedirect();

        $checklist = $item->fresh()->contrastChecklist;
        $this->assertSame($agent->id, $checklist->contrast_agent_id);
        $this->assertSame('80 mL IV', $checklist->dose);
    }

    public function test_the_checklist_defaults_the_agent_from_the_study(): void
    {
        $desk = $this->desk($this->makeUser());
        $agent = $this->agent($admin ?? $desk);
        $item = $this->orderedItem($desk, ['uses_contrast' => true, 'contrast_agent_id' => $agent->id]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true,
        ])->assertRedirect();

        // No pick sent → the study's default agent lands on the record.
        $this->assertSame($agent->id, $item->fresh()->contrastChecklist->contrast_agent_id);
    }

    public function test_a_foreign_company_agent_is_refused_on_the_checklist(): void
    {
        $desk = $this->desk($this->makeUser());
        $foreign = $this->agent($desk);
        $foreign->forceFill(['company_id' => Company::factory()->create()->id])->save();
        $item = $this->orderedItem($desk, ['uses_contrast' => true]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true,
            'contrast_agent_id' => $foreign->id,
        ])->assertSessionHasErrors('contrast_agent_id');
    }

    // ---------- the worklist payload ----------

    public function test_the_worklist_carries_agent_options_and_checklist_agent(): void
    {
        $desk = $this->desk($this->makeUser());
        $agent = $this->agent($desk, ['name' => 'Iohexol 350']);
        $item = $this->orderedItem($desk,
            ['uses_contrast' => true, 'contrast_agent_id' => $agent->id],
            ['status' => 'scheduled', 'scheduled_for' => now()]);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/contrast-checklist", [
            'allergy_checked' => true, 'renal_function_checked' => true,
            'consent_obtained' => true, 'dose' => '90 mL',
        ]);

        $res = $this->actingAs($desk)->get('/radiology');
        $res->assertOk();
        $agents = $res->viewData('page')['props']['agentOptions'] ?? [];
        $this->assertContains('Iohexol 350', collect($agents)->pluck('name'));

        $row = collect($res->viewData('page')['props']['lanes']['booked'])
            ->firstWhere('id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame($agent->id, $row['checklist']['agent_id']);
        $this->assertSame('Iohexol 350', $row['checklist']['agent']);
        $this->assertSame('90 mL', $row['checklist']['dose']);
    }
}
