<?php

namespace Tests\Feature\Security;

use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A1.11 — hospital profile: own-company single-record edit, private-
 *  disk logo pipeline (S-17), audit. */
class HospitalProfileTest extends TestCase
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

        $role = new Role();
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
        $user->refresh();

        return $role;
    }

    public function test_view_requires_capability_and_renders_profile(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/hospital-profile')->assertForbidden();

        $this->grant($user, 'A1.11', ['view']);
        $this->actingAs($user)->get('/settings/hospital-profile')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/HospitalProfile')
                ->where('profile.name', $user->company->name));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'A1.11']);
    }

    public function test_update_changes_fields_and_audits_old_new(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => 'New Name Clinic',
            'email' => 'info@clinic.test',
            'phone' => '+254700000',
            'address' => 'PO Box 1',
            'registration_no' => 'REG-123',
            'tagline' => 'Care first',
            'website' => 'https://clinic.test',
            'letterhead_footer' => 'Licensed by MOH',
        ])->assertRedirect();

        $company = $user->company->fresh();
        $this->assertSame('New Name Clinic', $company->name);
        $this->assertSame('REG-123', $company->registration_no);
        $this->assertSame('Licensed by MOH', $company->letterhead_footer);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update',
            'page_key' => 'A1.11',
        ]);
    }

    public function test_update_cannot_change_code_or_active_state(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);
        $company = $user->company->fresh();

        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => 'Rename',
            'code' => 'HACKED',
            'is_active' => false,
        ])->assertRedirect();

        $this->assertSame($company->code, $company->fresh()->code);
        $this->assertTrue($company->fresh()->is_active);
    }

    public function test_logo_upload_stores_on_private_disk_and_streams(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => $user->company->name,
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
        ])->assertRedirect();

        $company = $user->company->fresh();
        $this->assertNotNull($company->logo_path);
        Storage::disk('private')->assertExists($company->logo_path);
        $this->assertStringStartsWith('logos/', $company->logo_path);

        // The shared-prop URL streams the own-company asset.
        $this->actingAs($user)->get('/settings/hospital-profile/logo')
            ->assertOk()
            ->assertHeader('content-type', 'image/png');
    }

    public function test_fake_image_rejected_by_mime_sniffing(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);

        // A fake reports the claimed mime — use a REAL temp file whose
        // sniffed content contradicts the .png extension.
        $tmp = tempnam(sys_get_temp_dir(), 'evil');
        file_put_contents($tmp, '<?php echo 1;');
        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => $user->company->name,
            'logo' => new UploadedFile($tmp, 'evil.png', 'image/png', null, true),
        ])->assertSessionHasErrors('logo');

        $this->assertNull($user->company->fresh()->logo_path);
    }

    public function test_logo_route_never_serves_another_companys_asset(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);

        // Another company with a logo; our user has none → 404, not theirs.
        $other = Company::factory()->create(['logo_path' => 'logos/secret.png']);
        Storage::disk('private')->put('logos/secret.png', 'x');

        $this->actingAs($user)->get('/settings/hospital-profile/logo')->assertNotFound();
    }

    public function test_remove_logo_clears_path_and_file(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view', 'edit']);
        Storage::disk('private')->put('logos/old.png', 'x');
        $user->company->forceFill(['logo_path' => 'logos/old.png'])->save();

        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => $user->company->name,
            'remove_logo' => true,
        ])->assertRedirect();

        $this->assertNull($user->company->fresh()->logo_path);
        Storage::disk('private')->assertMissing('logos/old.png');
    }

    public function test_view_only_cannot_update(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.11', ['view']);

        $this->actingAs($user)->put('/settings/hospital-profile', [
            'name' => 'Nope',
        ])->assertForbidden();
    }
}
