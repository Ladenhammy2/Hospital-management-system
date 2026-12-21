<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\PatientCategory;
use App\Models\PriceList;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** A4.14 — Patient category master: gating, payer/colour enums,
 *  tenant-scoped price list link, CRUD + audit, CSV export/import. */
class PatientCategoryMasterTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'A4.14'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'emb',
            'name' => 'Embassy staff',
            'payer_type' => 'employer',
            'default_discount_pct' => 10,
            'requires_sponsor' => true,
            'requires_approval' => false,
            'colour_tag' => 'blue',
            'description' => 'Test category',
            'display_order' => 9,
            'active' => true,
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/patient-categories')->assertRedirect('/login');
    }

    /** The tier markup rides the same extra keys — stored on create
     *  and editable like the discount percent. */
    public function test_margin_percent_stores_on_create_and_edit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['margin_percent' => 17.5]))
            ->assertRedirect();

        $row = PatientCategory::sole();
        $this->assertSame(17.5, (float) $row->margin_percent);

        $this->actingAs($user)
            ->put("/masters/patient-categories/{$row->id}", $this->payload(['margin_percent' => '']))
            ->assertRedirect();
        $this->assertNull($row->fresh()->margin_percent);
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $row = PatientCategory::factory()->create();

        $this->actingAs($user)->get('/masters/patient-categories')->assertForbidden();
        $this->actingAs($user)->post('/masters/patient-categories', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/patient-categories/{$row->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/patient-categories/{$row->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/patient-categories/{$row->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/patient-categories-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/patient-categories-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.14']);
    }

    public function test_create_validates_enums_and_discount_bounds(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['payer_type' => 'alien']))
            ->assertSessionHasErrors('payer_type');

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['payer_type' => null]))
            ->assertSessionHasErrors('payer_type');

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['colour_tag' => 'chartreuse']))
            ->assertSessionHasErrors('colour_tag');

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['default_discount_pct' => 150]))
            ->assertSessionHasErrors('default_discount_pct');
    }

    public function test_create_links_price_list_within_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $list = PriceList::factory()->create(['company_id' => $user->company_id]);
        $foreign = PriceList::factory()->create(); // other company

        // Cross-tenant price list is rejected.
        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['default_price_list_id' => $foreign->id]))
            ->assertSessionHasErrors('default_price_list_id');

        $this->actingAs($user)
            ->post('/masters/patient-categories', $this->payload(['default_price_list_id' => $list->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('masters.patient-categories'));

        $row = PatientCategory::where('code', 'emb')->firstOrFail();
        $this->assertSame($list->id, $row->default_price_list_id);
        $this->assertSame('employer', $row->payer_type);
        $this->assertTrue($row->requires_sponsor);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A4.14', 'record_id' => $row->id,
        ]);

        // The list is now structurally in use.
        $this->assertTrue($list->fresh()->isInUse());
    }

    public function test_update_records_old_and_new_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $listA = PriceList::factory()->create(['company_id' => $user->company_id, 'name' => 'List A']);
        $listB = PriceList::factory()->create(['company_id' => $user->company_id, 'name' => 'List B']);

        $row = PatientCategory::factory()->create([
            'name' => 'Before', 'payer_type' => 'self',
            'default_price_list_id' => $listA->id, 'company_id' => $user->company_id,
        ]);

        $this->actingAs($user)
            ->put("/masters/patient-categories/{$row->id}", $this->payload([
                'name' => 'After',
                'payer_type' => 'insurer',
                'default_price_list_id' => $listB->id,
                'requires_sponsor' => false,
                'requires_approval' => true,
            ]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.14')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame('self', $entry->old_values['payer_type']);
        $this->assertSame('insurer', $entry->new_values['payer_type']);
        $this->assertSame('List A', $entry->old_values['price_list']);
        $this->assertSame('List B', $entry->new_values['price_list']);
        $this->assertFalse($entry->old_values['requires_approval']);
        $this->assertTrue($entry->new_values['requires_approval']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit', 'void']);

        $row = PatientCategory::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/patient-categories/{$row->id}/status")->assertRedirect();
        $this->assertFalse($row->fresh()->active);

        $this->actingAs($user)->delete("/masters/patient-categories/{$row->id}")->assertRedirect();
        $this->assertSoftDeleted($row);

        $this->actingAs($user)->patch("/masters/patient-categories/{$row->id}/restore")->assertRedirect();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_export_and_import_with_price_list_resolution(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'export']);

        PriceList::factory()->create(['company_id' => $user->company_id, 'name' => 'Standard']);

        $response = $this->actingAs($user)->get('/masters/patient-categories-export');
        $response->assertOk();
        $this->assertStringContainsString('payer_type', $response->streamedContent());
        $this->assertStringContainsString('price_list', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.14']);

        // Unknown price list name + bad payer type — whole file rolls back.
        $commit = $this->actingAs($user)->post('/masters/patient-categories-import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv',
                "code,name,price_list,payer_type,default_discount_pct,requires_sponsor,requires_approval,colour_tag\nim1,Partner org,Standard,employer,10,1,0,blue\nim2,Bad,Ghost list,alien,0,0,0,blue\n"),
        ]);
        $commit->assertStatus(422);
        $this->assertDatabaseMissing('patient_categories', ['code' => 'im1']);
        $this->assertDatabaseMissing('patient_categories', ['code' => 'im2']);

        $ok = $this->actingAs($user)->post('/masters/patient-categories-import', [
            'file' => UploadedFile::fake()->createWithContent('c.csv',
                "code,name,price_list,payer_type,default_discount_pct,requires_sponsor,requires_approval,colour_tag\nim1,Partner org,Standard,employer,10,1,0,blue\n"),
        ]);
        $ok->assertOk()->assertJson(['imported' => 1]);
        $row = PatientCategory::where('code', 'im1')->firstOrFail();
        $this->assertSame('employer', $row->payer_type);
        $this->assertSame('Standard', $row->priceList->name);
        $this->assertEquals('10.00', $row->default_discount_pct);
        $this->assertTrue($row->requires_sponsor);
        $this->assertSame('blue', $row->colour_tag);
    }
}
