<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\ReferralSource;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.15 — Referral source master: gating, source_type enum rules,
 *  CRUD + audit, CSV export and validated import. */
class ReferralSourceMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.15'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'rch',
            'name' => 'Religious mission',
            'source_type' => 'ngo',
            'requires_referral_document' => true,
            'description' => 'Test source',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/referral-sources')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = ReferralSource::factory()->create();

        $this->actingAs($user)->get('/masters/referral-sources')->assertForbidden();
        $this->actingAs($user)->post('/masters/referral-sources', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/referral-sources/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/referral-sources/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/referral-sources/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/referral-sources-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/referral-sources-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.15']);
    }

    public function test_create_validates_source_type(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/referral-sources', $this->payload(['source_type' => 'witchdoctor']))
            ->assertSessionHasErrors('source_type');

        $this->actingAs($user)
            ->post('/masters/referral-sources', $this->payload(['source_type' => null]))
            ->assertSessionHasErrors('source_type');

        $this->actingAs($user)
            ->post('/masters/referral-sources', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.referral-sources'));

        $row = ReferralSource::where('code', 'rch')->firstOrFail();
        $this->assertSame('ngo', $row->source_type);
        $this->assertTrue($row->requires_referral_document);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.15', 'record_id' => $row->id,
        ]);
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $row = ReferralSource::factory()->create(['name' => 'Before', 'source_type' => 'self', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/masters/referral-sources/{$row->id}", $this->payload(['name' => 'After', 'source_type' => 'doctor']))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.15')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame('self', $entry->old_values['source_type']);
        $this->assertSame('doctor', $entry->new_values['source_type']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = ReferralSource::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/referral-sources/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/referral-sources/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/referral-sources/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_source_type(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        $response = $this->actingAs($user)->get('/masters/referral-sources-export');
        $response->assertOk();
        $this->assertStringContainsString('source_type', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.15']);

        // A row missing the required source_type fails validation —
        // the whole file rolls back, nothing imports.
        $commit = $this->actingAs($user)->post('/masters/referral-sources-import', [
            'file' => UploadedFile::fake()->createWithContent('r.csv',
                "code,name,source_type,requires_referral_document\nim1,Mission referral,ngo,1\nim2,Bad,,0\n"),
        ]);
        $commit->assertStatus(422);
        $this->assertDatabaseMissing('referral_sources', ['code' => 'im1']);
        $this->assertDatabaseMissing('referral_sources', ['code' => 'im2']);

        $ok = $this->actingAs($user)->post('/masters/referral-sources-import', [
            'file' => UploadedFile::fake()->createWithContent('r.csv',
                "code,name,source_type,requires_referral_document\nim1,Mission referral,ngo,1\n"),
        ]);
        $ok->assertOk()->assertJson(['imported' => 1]);
        $row = ReferralSource::where('code', 'im1')->firstOrFail();
        $this->assertSame('ngo', $row->source_type);
        $this->assertTrue($row->requires_referral_document);
    }
}
