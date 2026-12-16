<?php

namespace Tests\Feature\Patients;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Gender;
use App\Models\IdType;
use App\Models\Location;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\RelationshipType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** B1.1 — New Patient Registration: gating, minimum data set,
 *  conditional DOB, ID-pair rules, duplicate check, atomic MRN,
 *  facility scoping and audit. */
class PatientRegistrationTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view']): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B1.1'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    /** Valid payload built from master rows in the user's company. */
    protected function payload(User $user, array $overrides = []): array
    {
        $cid = $user->company_id;

        return array_merge([
            'first_name' => 'juma',
            'last_name' => 'OKELLO',
            'gender_id' => Gender::factory()->create(['company_id' => $cid])->id,
            'dob' => '1990-03-15',
            'phone' => '+211912345678',
            'location_id' => Location::factory()->create(['company_id' => $cid, 'level' => 'village'])->id,
            'patient_category_id' => PatientCategory::factory()->create(['company_id' => $cid])->id,
            'nok_name' => 'Mary Okello',
            'nok_relationship_id' => RelationshipType::factory()->create(['company_id' => $cid])->id,
            'nok_phone' => '+211922233344',
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/patients/new')->assertRedirect('/login');
        $this->post('/patients')->assertRedirect('/login');
    }

    public function test_both_capabilities_are_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/patients/new')->assertForbidden();
        $this->actingAs($user)->post('/patients', $this->payload($user))->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.1']);
    }

    public function test_view_capability_cannot_create(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $this->actingAs($user)->get('/patients/new')->assertOk();
        $this->actingAs($user)->post('/patients', $this->payload($user))->assertForbidden();
    }

    public function test_minimum_data_set_is_enforced(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', [])->assertSessionHasErrors([
            'first_name', 'last_name', 'gender_id', 'phone', 'dob',
            'location_id', 'patient_category_id',
            'nok_name', 'nok_relationship_id', 'nok_phone',
        ]);
    }

    public function test_minimum_data_set_is_configurable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        Setting::set('patients.required_fields', ['first_name', 'gender_id'], $user->company_id, 'json');

        // phone/location/category/nok are no longer required.
        $this->actingAs($user)->post('/patients', [
            'first_name' => 'Only', 'gender_id' => Gender::factory()->create(['company_id' => $user->company_id])->id,
            'estimated_age_years' => 40,
        ])->assertSessionHasNoErrors();
    }

    public function test_estimated_age_derives_flagged_dob(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'dob' => null,
            'estimated_age_years' => 30,
            'estimated_age_months' => 6,
        ]))->assertSessionHasNoErrors();

        $patient = Patient::withoutGlobalScopes()->where('phone', '+211912345678')->firstOrFail();
        $this->assertTrue($patient->dob_estimated);
        $this->assertSame(30, $patient->estimated_age_years);
        $this->assertSame(
            today()->subYears(30)->subMonths(6)->toDateString(),
            $patient->dob->toDateString()
        );
    }

    public function test_id_pair_and_unique_id_rules(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $cid = $user->company_id;

        $idType = IdType::factory()->create([
            'company_id' => $cid, 'format_pattern' => '^[0-9]{9}$', 'must_be_unique' => true,
        ]);

        // Number without a type is rejected.
        $this->actingAs($user)->post('/patients', $this->payload($user, ['id_number' => '123456789']))
            ->assertSessionHasErrors('id_type_id');

        // Pattern mismatch is rejected.
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'id_type_id' => $idType->id, 'id_number' => 'ABC',
        ]))->assertSessionHasErrors('id_number');

        // First registration succeeds…
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'id_type_id' => $idType->id, 'id_number' => '123456789', 'phone' => '+211955511100',
        ]))->assertSessionHasNoErrors();

        // …and the same ID is a hard block even with allow_duplicate.
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'id_type_id' => $idType->id, 'id_number' => '123456789',
            'phone' => '+211900011122', 'allow_duplicate' => true,
        ]))->assertSessionHasErrors('id_number');
    }

    public function test_cross_tenant_links_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $foreignGender = Gender::factory()->create(); // other company

        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'gender_id' => $foreignGender->id,
        ]))->assertSessionHasErrors('gender_id');
    }

    public function test_successful_registration(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('patients.create'));

        $patient = Patient::withoutGlobalScopes()->where('phone', '+211912345678')->firstOrFail();

        // MRN allocated from the sequence; names trimmed + case-normalised.
        $this->assertSame('MRN-000001', $patient->mrn);
        $this->assertSame('Juma', $patient->first_name);
        $this->assertSame('Okello', $patient->last_name);
        $this->assertSame($user->branch_id, $patient->branch_id);
        $this->assertSame($user->company_id, $patient->company_id);
        $this->assertSame('active', $patient->status);
        $this->assertNotNull($patient->registered_at);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B1.1', 'record_id' => $patient->id,
        ]);
        $entry = AuditEntry::where('page_key', 'B1.1')->latest('id')->first();
        $this->assertSame('MRN-000001', $entry->new_values['mrn']);
    }

    public function test_mrn_allocates_sequentially_and_never_reuses(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user));
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'first_name' => 'Akol', 'last_name' => 'Deng', 'dob' => '1988-06-01',
            'phone' => '+211977766655', 'nok_phone' => '+211988877766',
        ]))->assertSessionHasNoErrors();

        $mrns = Patient::withoutGlobalScopes()->pluck('mrn')->sort()->values();
        $this->assertSame(['MRN-000001', 'MRN-000002'], $mrns->all());
    }

    public function test_duplicate_check_blocks_then_allows_explicit_override(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user))->assertSessionHasNoErrors();

        // Same name + DOB → duplicate warning.
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'phone' => '+211900000001', 'nok_phone' => '+211900000002',
        ]))->assertSessionHasErrors('duplicates');

        // Same phone → duplicate warning.
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'first_name' => 'Different', 'dob' => '1985-01-01',
        ]))->assertSessionHasErrors('duplicates');

        // Explicit override creates the record.
        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'allow_duplicate' => true,
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, Patient::withoutGlobalScopes()->count());
    }

    public function test_unidentified_patient_registers_with_temp_identity(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'first_name' => 'Unknown', 'last_name' => 'Male JTH-001',
            'is_unidentified' => true,
        ]))->assertSessionHasNoErrors();

        $patient = Patient::withoutGlobalScopes()->where('phone', '+211912345678')->firstOrFail();
        $this->assertTrue($patient->is_unidentified);
        $this->assertNull($patient->merged_into_id); // merged later via B1.4
    }

    public function test_photo_upload_stores_on_private_disk(): void
    {
        Storage::fake('private');

        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)->post('/patients', $this->payload($user, [
            'photo' => UploadedFile::fake()->image('portrait.jpg'),
        ]))->assertSessionHasNoErrors();

        $patient = Patient::withoutGlobalScopes()->where('phone', '+211912345678')->firstOrFail();
        $this->assertNotNull($patient->photo_path);
        Storage::disk('private')->assertExists($patient->photo_path);
    }
}
