<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Location;
use App\Models\Nationality;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.8 — Nationality master: gating, required country link to a
 *  country-level location (tenant-scoped), ISO code rule, CRUD +
 *  audit, CSV export and validated import. */
class NationalityMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.8'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'brn',
            'name' => 'Barundi',
            'country_id' => null,
            'iso_code' => 'BI',
            'description' => 'Test nationality',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/nationalities')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = Nationality::factory()->create();

        $this->actingAs($user)->get('/masters/nationalities')->assertForbidden();
        $this->actingAs($user)->post('/masters/nationalities', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/nationalities/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/nationalities/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/nationalities/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/nationalities-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/nationalities-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.8']);
    }

    public function test_index_shows_country_label(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $country = Location::factory()->create(['name' => 'Burundi', 'level' => 'country', 'company_id' => $user->company_id]);
        Nationality::factory()->create(['name' => 'Barundi', 'country_id' => $country->id, 'company_id' => $user->company_id]);

        $response = $this->actingAs($user)->get('/masters/nationalities');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('name', 'Barundi');
        $this->assertSame('Burundi', $row['country']);
        $this->assertArrayHasKey('countryOptions', $props);
    }

    public function test_country_must_be_a_country_level_location_in_the_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        // Missing entirely
        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload())
            ->assertSessionHasErrors('country_id');

        // Non-country level
        $state = Location::factory()->create(['level' => 'state', 'company_id' => $user->company_id]);
        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload(['country_id' => $state->id]))
            ->assertSessionHasErrors('country_id');

        // Foreign tenant's country
        $foreign = Location::factory()->create(['level' => 'country']);
        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload(['country_id' => $foreign->id]))
            ->assertSessionHasErrors('country_id');

        // Own tenant's country — passes
        $own = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);
        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload(['country_id' => $own->id]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('nationalities', ['code' => 'brn', 'country_id' => $own->id]);
    }

    public function test_iso_code_rules_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $own = Location::factory()->create(['level' => 'country', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload(['country_id' => $own->id, 'iso_code' => 'B123']))
            ->assertSessionHasErrors('iso_code');

        $this->actingAs($user)
            ->post('/masters/nationalities', $this->payload(['country_id' => $own->id]))
            ->assertSessionHasNoErrors();

        $row = Nationality::where('code', 'brn')->firstOrFail();
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.8', 'record_id' => $row->id,
        ]);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = Nationality::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/nationalities/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/nationalities/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/nationalities/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_import_resolves_country_name(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        Location::factory()->create(['name' => 'Burundi', 'level' => 'country', 'company_id' => $user->company_id]);

        $csv = "code,name,country,iso_code\nim1,Barundi,Burundi,BI\nim2,No-land,Atlantis,XX\n";

        $preview = $this->actingAs($user)->post('/masters/nationalities-import', [
            'file' => UploadedFile::fake()->createWithContent('n.csv', $csv),
            'dry_run' => '1',
        ]);

        $preview->assertOk();
        $rows = collect($preview->json('rows'));
        $this->assertTrue($rows->firstWhere('code', 'im1')['valid']);
        $this->assertFalse($rows->firstWhere('code', 'im2')['valid']);

        $commit = $this->actingAs($user)->post('/masters/nationalities-import', [
            'file' => UploadedFile::fake()->createWithContent('n.csv',
                "code,name,country,iso_code\nim1,Barundi,Burundi,BI\n"),
        ]);
        $commit->assertOk()->assertJson(['imported' => 1]);
        $this->assertDatabaseHas('nationalities', [
            'code' => 'im1',
            'country_id' => Location::where('name', 'Burundi')->value('id'),
            'iso_code' => 'BI',
        ]);
    }
}
