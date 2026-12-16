<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientCategoryChange;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B1.9 — category change history: immediate apply, approval flow,
 *  sponsor gating, append-only rows, dual audit. */
class PatientCategoryChangeTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $page = 'B1.9'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $page],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function category(User $user, array $overrides = []): PatientCategory
    {
        return PatientCategory::factory()->create(array_merge(
            ['company_id' => $user->company_id], $overrides));
    }

    protected function makePatient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'patient_category_id' => $this->category($user)->id,
            'nok_relationship_id' => RelationshipType::factory()->create([
                'company_id' => $user->company_id])->id,
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->get("/patients/{$p->id}/category")->assertRedirect('/login');
        $this->post("/patients/{$p->id}/category", [])->assertRedirect('/login');
        $this->post("/patients/{$p->id}/category/1/approve")->assertRedirect('/login');
    }

    public function test_capabilities_are_denied_and_audited(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get("/patients/{$p->id}/category")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $this->category($user)->id, 'reason' => 'x',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.9']);
    }

    public function test_unrestricted_change_applies_immediately_with_dual_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $from = $this->category($user);
        $to = $this->category($user);
        $p = $this->makePatient($user, ['patient_category_id' => $from->id]);

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $to->id,
            'reason' => 'Employer coverage confirmed',
        ])->assertSessionHasNoErrors();

        $this->assertSame($to->id, $p->fresh()->patient_category_id);

        $change = PatientCategoryChange::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('applied', $change->status);
        $this->assertSame($from->id, $change->from_category_id);
        $this->assertSame($to->id, $change->to_category_id);
        $this->assertSame($user->id, $change->requested_by);

        // Dual audit: the change row itself + the patient's update (U-1).
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.9', 'record_id' => $change->id,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.9', 'record_id' => $p->id,
        ]);
    }

    public function test_approval_gated_change_queues_then_applies(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'approve']);
        $to = $this->category($user, ['requires_approval' => true, 'name' => 'VIP']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $to->id, 'reason' => 'Director requested',
        ])->assertSessionHasNoErrors();

        // Pending — the patient is NOT changed yet.
        $change = PatientCategoryChange::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pending', $change->status);
        $this->assertNotSame($to->id, $p->fresh()->patient_category_id);

        $this->actingAs($user)->post("/patients/{$p->id}/category/{$change->id}/approve")
            ->assertSessionHasNoErrors();

        $change->refresh();
        $this->assertSame('applied', $change->status);
        $this->assertSame($user->id, $change->approved_by);
        $this->assertNotNull($change->approved_at);
        $this->assertSame($to->id, $p->fresh()->patient_category_id);
    }

    public function test_rejected_change_keeps_category(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'approve']);
        $to = $this->category($user, ['requires_approval' => true]);
        $p = $this->makePatient($user);
        $original = $p->patient_category_id;

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $to->id, 'reason' => 'try it',
        ]);
        $change = PatientCategoryChange::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($user)->post("/patients/{$p->id}/category/{$change->id}/reject", [
            'rejection_reason' => 'No approval memo',
        ])->assertSessionHasNoErrors();

        $change->refresh();
        $this->assertSame('rejected', $change->status);
        $this->assertSame('No approval memo', $change->rejection_reason);
        $this->assertSame($original, $p->fresh()->patient_category_id);
    }

    public function test_non_approver_cannot_approve(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']); // no approve
        $to = $this->category($user, ['requires_approval' => true]);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $to->id, 'reason' => 'r',
        ]);
        $change = PatientCategoryChange::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($user)->post("/patients/{$p->id}/category/{$change->id}/approve")
            ->assertForbidden();
        $this->assertSame('pending', $change->fresh()->status);
    }

    public function test_sponsor_gated_category_is_blocked_until_b18(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $to = $this->category($user, ['requires_sponsor' => true, 'name' => 'Insured']);
        $p = $this->makePatient($user);
        $original = $p->patient_category_id;

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $to->id, 'reason' => 'has insurance',
        ])->assertSessionHasErrors('patient_category_id');

        $this->assertSame(0, PatientCategoryChange::withoutGlobalScopes()->count());
        $this->assertSame($original, $p->fresh()->patient_category_id);
    }

    public function test_same_category_and_reason_validation(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $p = $this->makePatient($user);

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $p->patient_category_id, 'reason' => 'no-op',
        ])->assertSessionHasErrors('patient_category_id');

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $this->category($user)->id,
        ])->assertSessionHasErrors('reason');

        $this->assertSame(0, PatientCategoryChange::withoutGlobalScopes()->count());
    }

    public function test_cross_company_category_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $p = $this->makePatient($user);

        $foreign = PatientCategory::factory()->create([
            'company_id' => Company::factory()->create()->id,
        ]);

        $this->actingAs($user)->post("/patients/{$p->id}/category", [
            'patient_category_id' => $foreign->id, 'reason' => 'x',
        ])->assertSessionHasErrors('patient_category_id');
    }

    public function test_change_idor_and_approve_guard(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'approve']);
        $p = $this->makePatient($user);
        $other = $this->makePatient($user);

        $change = PatientCategoryChange::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_id' => $p->id, 'status' => 'applied',
        ]);

        // Change row under the WRONG patient → 404 (IDOR guard).
        $this->actingAs($user)->post("/patients/{$other->id}/category/{$change->id}/approve")
            ->assertNotFound();

        // Already-applied change cannot be re-approved.
        $this->actingAs($user)->post("/patients/{$p->id}/category/{$change->id}/approve")
            ->assertStatus(409);

        // Cross-facility patient → 404 (S-5).
        $cross = Patient::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => Branch::factory()->create(['company_id' => $user->company_id])->id,
        ]);
        $this->actingAs($user)->get("/patients/{$cross->id}/category")->assertNotFound();
    }

    public function test_b13_update_no_longer_changes_category(): void
    {
        $user = $this->makeUser();
        $role = $this->grant($user, ['view']);
        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B1.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => $c === 'edit'])->all()
        ));

        $original = $this->category($user);
        $other = $this->category($user);
        $p = $this->makePatient($user, ['patient_category_id' => $original->id]);
        $cid = $user->company_id;

        // A full B1.3 edit payload that ALSO smuggles a new category —
        // the service must ignore it (B1.9 owns category changes).
        $this->actingAs($user)->put("/patients/{$p->id}", [
            'first_name' => 'Akol', 'last_name' => 'Deng',
            'gender_id' => Gender::factory()->create(['company_id' => $cid])->id,
            'dob' => '1988-06-01', 'phone' => '+211977766655',
            'location_id' => Location::factory()->create(['company_id' => $cid, 'level' => 'village'])->id,
            'patient_category_id' => $other->id,
            'nok_name' => 'Mary Deng',
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $cid])->id,
            'nok_phone' => '+211988877766',
        ])->assertSessionHasNoErrors();

        $this->assertSame($original->id, $p->fresh()->patient_category_id);
    }
}
