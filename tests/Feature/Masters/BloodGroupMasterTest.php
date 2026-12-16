<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\BloodGroup;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A4.4 — Blood group master: gating, CRUD + audit, the self-referencing
 * receive/donate compatibility matrix, CSV export and validated import.
 */
class BloodGroupMasterTest extends TestCase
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

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'xbg',
            'name' => 'X-Positive',
            'description' => 'Test group',
            'display_order' => 9,
            'active' => true,
            'abo_group' => 'O',
            'rh_factor' => 'Positive',
            'receive_from_ids' => [],
            'donate_to_ids' => [],
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/blood-groups')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $group = BloodGroup::factory()->create();

        $this->actingAs($user)->get('/masters/blood-groups')->assertForbidden();
        $this->actingAs($user)->post('/masters/blood-groups', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/masters/blood-groups/{$group->id}", $this->payload())->assertForbidden();
        $this->actingAs($user)->patch("/masters/blood-groups/{$group->id}/status")->assertForbidden();
        $this->actingAs($user)->delete("/masters/blood-groups/{$group->id}")->assertForbidden();
        $this->actingAs($user)->get('/masters/blood-groups-export')->assertForbidden();
        $this->actingAs($user)->post('/masters/blood-groups-import')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A4.4']);
    }

    public function test_index_lists_rows_with_matrix_labels(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view']);

        $donor = BloodGroup::factory()->create(['name' => 'O-Neg', 'company_id' => $user->company_id]);
        $group = BloodGroup::factory()->create(['name' => 'A-Pos', 'company_id' => $user->company_id]);
        $group->receiveFrom()->sync([$donor->id]);
        $group->donateTo()->sync([$donor->id]);

        $response = $this->actingAs($user)->get('/masters/blood-groups');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $row = collect($props['rows'])->firstWhere('name', 'A-Pos');

        $this->assertSame([$donor->id], $row['receive_from_ids']);
        $this->assertSame([$donor->id], $row['donate_to_ids']);
        $this->assertSame('O-Neg', $row['receive_from']);
        $this->assertArrayHasKey('bloodGroupOptions', $props);
    }

    public function test_create_validates_abo_and_rh(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'create']);

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload(['abo_group' => null, 'rh_factor' => null]))
            ->assertSessionHasErrors(['abo_group', 'rh_factor']);

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload(['abo_group' => 'C', 'rh_factor' => 'Neutral']))
            ->assertSessionHasErrors(['abo_group', 'rh_factor']);

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('blood_groups', ['code' => 'xbg', 'abo_group' => 'O', 'rh_factor' => 'Positive']);
    }

    public function test_create_syncs_links_and_audits_them(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'create']);

        $donor = BloodGroup::factory()->create(['name' => 'O-Neg', 'company_id' => $user->company_id]);
        $recipient = BloodGroup::factory()->create(['name' => 'AB-Pos', 'company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload([
                'receive_from_ids' => [$donor->id],
                'donate_to_ids' => [$recipient->id],
            ]))
            ->assertSessionHasNoErrors();

        $group = BloodGroup::where('code', 'xbg')->firstOrFail();
        $this->assertSame([$donor->id], $group->receiveFrom()->pluck('related_id')->all());
        $this->assertSame([$recipient->id], $group->donateTo()->pluck('related_id')->all());
        $this->assertDatabaseHas('blood_group_links', [
            'blood_group_id' => $group->id, 'related_id' => $donor->id, 'kind' => 'receive_from',
        ]);

        $entry = AuditEntry::where('action', 'create')->where('page_key', 'A4.4')->latest('id')->first();
        $this->assertSame(['O-Neg'], $entry->new_values['receive_from']);
        $this->assertSame(['AB-Pos'], $entry->new_values['donate_to']);
    }

    public function test_links_must_stay_inside_the_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'create']);

        $foreign = BloodGroup::factory()->create(); // another company

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload(['receive_from_ids' => [$foreign->id]]))
            ->assertSessionHasErrors('receive_from_ids.0');

        $this->actingAs($user)
            ->post('/masters/blood-groups', $this->payload(['donate_to_ids' => [$foreign->id]]))
            ->assertSessionHasErrors('donate_to_ids.0');
    }

    public function test_update_resyncs_links_and_audits_old_new(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'edit']);

        $a = BloodGroup::factory()->create(['name' => 'Group-A', 'company_id' => $user->company_id]);
        $b = BloodGroup::factory()->create(['name' => 'Group-B', 'company_id' => $user->company_id]);
        $group = BloodGroup::factory()->create(['name' => 'Before', 'company_id' => $user->company_id]);
        $group->receiveFrom()->sync([$a->id]);

        $this->actingAs($user)
            ->put("/masters/blood-groups/{$group->id}", $this->payload([
                'name' => 'After', 'abo_group' => 'AB',
                'receive_from_ids' => [$b->id],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame([$b->id], $group->receiveFrom()->pluck('related_id')->all());
        $this->assertSame([], $group->donateTo()->pluck('related_id')->all());

        $entry = AuditEntry::where('action', 'update')->where('page_key', 'A4.4')->latest('id')->first();
        $this->assertSame('Before', $entry->old_values['name']);
        $this->assertSame('After', $entry->new_values['name']);
        $this->assertSame(['Group-A'], $entry->old_values['receive_from']);
        $this->assertSame(['Group-B'], $entry->new_values['receive_from']);
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'edit', 'void']);

        $group = BloodGroup::factory()->create(['active' => true, 'company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/masters/blood-groups/{$group->id}/status")->assertRedirect();
        $this->assertFalse($group->fresh()->active);

        $this->actingAs($user)->delete("/masters/blood-groups/{$group->id}")->assertRedirect();
        $this->assertSoftDeleted($group);
        $this->assertDatabaseHas('audit_entries', ['action' => 'delete', 'page_key' => 'A4.4']);

        $this->actingAs($user)->patch("/masters/blood-groups/{$group->id}/restore")->assertRedirect();
        $this->assertNull($group->fresh()->deleted_at);
    }

    public function test_export_includes_matrix_columns_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'export']);

        $donor = BloodGroup::factory()->create(['name' => 'O-Neg', 'company_id' => $user->company_id]);
        $group = BloodGroup::factory()->create(['code' => 'xg', 'name' => 'Exported', 'company_id' => $user->company_id]);
        $group->receiveFrom()->sync([$donor->id]);

        $response = $this->actingAs($user)->get('/masters/blood-groups-export');
        $response->assertOk();
        $this->assertStringContainsString('receive_from', $response->streamedContent());
        $this->assertStringContainsString('O-Neg', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A4.4']);
    }

    public function test_import_resolves_link_names_and_commits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'create']);

        BloodGroup::factory()->create(['name' => 'O-Neg', 'company_id' => $user->company_id]);
        BloodGroup::factory()->create(['name' => 'AB-Pos', 'company_id' => $user->company_id]);

        $csv = "code,name,abo_group,rh_factor,receive_from,donate_to\nim1,X-Pos,O,Positive,O-Neg,AB-Pos\nim2,Bad-Link,A,Negative,Alien,\n";

        $preview = $this->actingAs($user)->post('/masters/blood-groups-import', [
            'file' => UploadedFile::fake()->createWithContent('b.csv', $csv),
            'dry_run' => '1',
        ]);

        $preview->assertOk();
        $rows = collect($preview->json('rows'));
        $this->assertTrue($rows->firstWhere('code', 'im1')['valid']);
        $this->assertFalse($rows->firstWhere('code', 'im2')['valid']);

        $commit = $this->actingAs($user)->post('/masters/blood-groups-import', [
            'file' => UploadedFile::fake()->createWithContent('b.csv',
                "code,name,abo_group,rh_factor,receive_from,donate_to\nim1,X-Pos,O,Positive,O-Neg,AB-Pos\n"),
        ]);

        $commit->assertOk()->assertJson(['imported' => 1]);

        $group = BloodGroup::where('code', 'im1')->firstOrFail();
        $this->assertSame('O', $group->abo_group);
        $this->assertSame(
            [BloodGroup::where('name', 'O-Neg')->value('id')],
            $group->receiveFrom()->pluck('related_id')->all()
        );
        $this->assertSame(
            [BloodGroup::where('name', 'AB-Pos')->value('id')],
            $group->donateTo()->pluck('related_id')->all()
        );
        $this->assertDatabaseHas('audit_entries', ['action' => 'import', 'page_key' => 'A4.4']);
    }

    public function test_import_rejects_whole_file_when_any_row_is_invalid(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A4.4', ['view', 'create']);

        $csv = "code,name,abo_group,rh_factor\nz1,Good,O,Positive\n,No code,A,Negative\n";

        $this->actingAs($user)->post('/masters/blood-groups-import', [
            'file' => UploadedFile::fake()->createWithContent('b.csv', $csv),
        ])->assertStatus(422);

        $this->assertDatabaseMissing('blood_groups', ['code' => 'z1']);
    }
}
