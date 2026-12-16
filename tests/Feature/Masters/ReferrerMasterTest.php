<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Location;
use App\Models\Referrer;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.16 — Referring facilities / doctors: gating, conditional
 *  facility_level, tenant-scoped links, in-use refusal, CRUD + audit,
 *  CSV export and validated import. */
class ReferrerMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        return User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
    }

    protected function grant(User $user, array $caps = ['view']): Role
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
            ['role_id' => $role->id, 'page_key' => 'A4.16'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'arh',
            'name' => 'Aweil Referral Hospital',
            'type' => 'facility',
            'facility_level' => 'hospital',
            'location_id' => null,
            'phone' => '+211 900 000',
            'email' => 'referrals@aweil.example',
            'contact_person' => 'Matron Abuk',
            'moh_code' => 'MOH-001',
            'specialty_id' => null,
            'parent_id' => null,
            'description' => 'Test referrer',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/referring-facilities')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Referrer::factory()->create();

        $this->actingAs($user)->get('/masters/referring-facilities')->assertForbidden();
        $this->actingAs($user)->post('/masters/referring-facilities', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/referring-facilities/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/referring-facilities/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/referring-facilities/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/referring-facilities-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/referring-facilities-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.16']);
    }

    public function test_index_shows_type_level_location_and_facility(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $loc = Location::factory()->create(['name' => 'Juba', 'level' => 'state', 'company_id' => $user->company_id]);
        $facility = Referrer::factory()->create([
            'name' => 'Juba Teaching', 'location_id' => $loc->id, 'company_id' => $user->company_id,
        ]);
        $spec = \App\Models\Specialty::factory()->create([
            'name' => 'Paediatrics', 'company_id' => $user->company_id,
        ]);
        Referrer::factory()->create([
            'name' => 'Dr. A', 'type' => 'doctor', 'facility_level' => null,
            'specialty_id' => $spec->id, 'parent_id' => $facility->id,
            'company_id' => $user->company_id,
        ]);

        $response = $this->actingAs($user)->get('/masters/referring-facilities');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $fac = collect($props['rows'])->firstWhere('name', 'Juba Teaching');
        $this->assertSame('Juba', $fac['location']);
        $doc = collect($props['rows'])->firstWhere('name', 'Dr. A');
        $this->assertSame('doctor', $doc['type']);
        $this->assertSame('Juba Teaching', $doc['facility']);
        $this->assertSame('Paediatrics', $doc['specialty']);
        $this->assertArrayHasKey('locationOptions', $props);
        $this->assertArrayHasKey('facilityOptions', $props);
        $this->assertArrayHasKey('specialtyOptions', $props);
    }

    public function test_doctor_specialty_links_to_a3_3_and_rejects_cross_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $spec = \App\Models\Specialty::factory()->create([
            'company_id' => $user->company_id, 'level' => 'specialty',
        ]);
        $foreign = \App\Models\Specialty::factory()->create();

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload([
                'type' => 'doctor', 'facility_level' => null, 'specialty_id' => $spec->id,
            ]))
            ->assertSessionHasNoErrors();
        $this->assertSame($spec->id, Referrer::where('code', 'arh')->firstOrFail()->specialty_id);

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload([
                'code' => 'arb2', 'type' => 'doctor', 'facility_level' => null,
                'specialty_id' => $foreign->id,
            ]))
            ->assertSessionHasErrors('specialty_id');
    }

    public function test_facility_level_required_for_facilities_not_doctors(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload(['facility_level' => null]))
            ->assertSessionHasErrors('facility_level');

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload([
                'code' => 'drx', 'name' => 'Dr. X', 'type' => 'doctor', 'facility_level' => null,
            ]))
            ->assertSessionHasNoErrors();
    }

    public function test_facility_level_must_be_a_valid_level(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload(['facility_level' => 'spaceship']))
            ->assertSessionHasErrors('facility_level');
    }

    public function test_links_are_company_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreignLocation = Location::factory()->create();
        $foreignFacility = Referrer::factory()->create();

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload(['location_id' => $foreignLocation->id]))
            ->assertSessionHasErrors('location_id');

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload([
                'type' => 'doctor', 'facility_level' => null, 'parent_id' => $foreignFacility->id,
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_parent_cannot_be_itself(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = Referrer::factory()->create(['type' => 'doctor', 'facility_level' => null, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/referring-facilities/{$row->id}", $this->payload([
                'type' => 'doctor', 'facility_level' => null, 'parent_id' => $row->id,
            ]))
            ->assertSessionHasErrors('parent_id');
    }

    public function test_facility_with_doctors_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'void']);

        $facility = Referrer::factory()->create(['name' => 'Hub Hospital', 'company_id' => $user->company_id]);
        Referrer::factory()->create([
            'name' => 'Dr. B', 'type' => 'doctor', 'facility_level' => null,
            'parent_id' => $facility->id, 'company_id' => $user->company_id,
        ]);

        $this->actingAs($user)
            ->delete("/masters/referring-facilities/{$facility->id}")
            ->assertSessionHasErrors('delete');

        $this->assertNull($facility->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.16']);
    }

    public function test_create_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $loc = Location::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/referring-facilities', $this->payload(['location_id' => $loc->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.referring-facilities'));

        $row = Referrer::where('code', 'arh')->firstOrFail();
        $this->assertSame('facility', $row->type);
        $this->assertSame('hospital', $row->facility_level);
        $this->assertSame($loc->id, $row->location_id);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.16', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = Referrer::factory()->create(['name' => 'Before', 'phone' => null, 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/referring-facilities/{$row->id}", $this->payload(['name' => 'After', 'phone' => '+211 1']))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.16')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertNull($entry->old_values['phone']);
        $this->assertSame('+211 1', $entry->new_values['phone']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = Referrer::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/referring-facilities/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/referring-facilities/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/referring-facilities/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_name_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        Location::factory()->create(['name' => 'Juba', 'company_id' => $user->company_id]);
        Referrer::factory()->create(['name' => 'Juba Teaching', 'type' => 'facility', 'company_id' => $user->company_id]);
        $surgery = \App\Models\Specialty::factory()->create([
            'name' => 'Surgery', 'company_id' => $user->company_id,
        ]);

        $response = $this->actingAs($user)->get('/masters/referring-facilities-export');
        $response->assertOk();
        $this->assertStringContainsString('moh_code', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.16']);

        $commit = $this->actingAs($user)->post('/masters/referring-facilities-import', [
            'file' => UploadedFile::fake()->createWithContent('r.csv',
                "code,name,type,facility_level,location,parent_facility,specialty\nim1,Dr. Import,doctor,,Juba,Juba Teaching,Surgery\nim2,Clinic X,facility,clinic,Juba,,\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 2]);

        $doctor = Referrer::where('code', 'im1')->firstOrFail();
        $this->assertSame('doctor', $doctor->type);
        $this->assertSame('Juba', $doctor->location->name);
        $this->assertSame('Juba Teaching', $doctor->parent->name);
        // Import resolves the specialty name into the A3.3 FK.
        $this->assertSame($surgery->id, $doctor->specialty_id);

        $clinic = Referrer::where('code', 'im2')->firstOrFail();
        $this->assertSame('clinic', $clinic->facility_level);
    }
}
