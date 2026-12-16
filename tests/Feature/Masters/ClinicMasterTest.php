<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.2 — Clinic master: gating, CRUD + audit, department FK, rooms guard. */
class ClinicMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
    }

    protected function grant(User $user, string $pageKey, array $caps = ['view']): Role
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $company->id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(User $user, array $overrides = []): array
    {
        // Only pin the company when the user has one — a null override
        // would beat the factory's own company and break the NOT NULL FK.
        $dept = Department::factory()->create(
            array_filter(['company_id' => $user->company_id])
        );

        return array_merge([
            'code' => 'OPD-GEN',
            'name' => 'General OPD',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'department_id' => $dept->id,
            'is_bookable' => true,
            'location' => 'Block A',
            'phone_extension' => '214',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/clinics')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $clinic = Clinic::factory()->create();

        $this->actingAs($user)->get('/masters/clinics')->assertForbidden();
        $this->actingAs($user)->post('/masters/clinics', $this->payload($user))->assertForbidden();
        $this->actingAs($user)->put("/masters/clinics/{$clinic->id}", [])->assertForbidden();
        $this->actingAs($user)->patch("/masters/clinics/{$clinic->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/clinics/{$clinic->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.2']);
    }

    public function test_create_requires_same_tenant_department_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.2', ['view', 'create', 'edit']);

        $foreign = Department::factory()->create(); // another company
        $this->actingAs($user)
            ->post('/masters/clinics', $this->payload($user, ['department_id' => $foreign->id]))
            ->assertSessionHasErrors('department_id');

        $this->actingAs($user)
            ->post('/masters/clinics', $this->payload($user))
            ->assertSessionHasNoErrors();

        $clinic = Clinic::where('code', 'OPD-GEN')->firstOrFail();
        $entry = AuditEntry::where('action', 'create')->where('page_key', 'A2.2')->latest('id')->first();
        $this->assertNotNull($entry->new_values['department']);

        $newDept = Department::factory()->create(['company_id' => $user->company_id, 'name' => 'Surgery']);
        $this->actingAs($user)
            ->put("/masters/clinics/{$clinic->id}", $this->payload($user, [
                'code' => 'OPD-GEN', 'name' => 'General OPD', 'department_id' => $newDept->id,
            ]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A2.2')->latest('id')->first();
        $this->assertSame('Surgery', $entry->new_values['department']);
    }

    public function test_delete_refused_when_rooms_attached(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.2', ['view', 'void']);
        $clinic = Clinic::factory()->create(['company_id' => $user->company_id]);
        Room::factory()->create(['company_id' => $user->company_id, 'clinic_id' => $clinic->id]);

        $this->actingAs($user)->delete("/masters/clinics/{$clinic->id}")
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('clinics', ['id' => $clinic->id, 'deleted_at' => null]);

        $clinic->rooms()->delete();
        $this->actingAs($user)->delete("/masters/clinics/{$clinic->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('clinics', ['id' => $clinic->id]);
    }
}
