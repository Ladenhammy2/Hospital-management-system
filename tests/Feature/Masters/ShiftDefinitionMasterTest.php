<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ShiftDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.6 — Shift definition master: gating, CRUD + audit, time window
 *  rules, overnight derivation, facilities pivot + forBranch feed. */
class ShiftDefinitionMasterTest extends TestCase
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
            'code' => 'SH-MORN',
            'name' => 'Morning Shift',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'start_time' => '08:00',
            'end_time' => '14:00',
            'break_minutes' => 30,
            'colour' => 'blue',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/shift-definitions')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $s = ShiftDefinition::factory()->create();

        $this->actingAs($user)->get('/hr/shift-definitions')->assertForbidden();
        $this->actingAs($user)->post('/hr/shift-definitions', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/shift-definitions/{$s->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/shift-definitions/{$s->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.6']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view']);
        ShiftDefinition::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/shift-definitions')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/ShiftDefinitions'));
    }

    public function test_create_with_window_break_and_colour(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/shift-definitions', $this->payload())
            ->assertSessionHasNoErrors();

        $s = ShiftDefinition::where('code', 'SH-MORN')->firstOrFail();
        $this->assertSame('08:00', substr((string) $s->start_time, 0, 5));
        $this->assertSame('14:00', substr((string) $s->end_time, 0, 5));
        $this->assertSame(30, $s->break_minutes);
        $this->assertSame('blue', $s->colour);
        $this->assertFalse($s->crossesMidnight());
        $this->assertSame(330, $s->workingMinutes()); // 6h - 30m break
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.6']);
    }

    public function test_overnight_window_wraps_past_midnight(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/shift-definitions', $this->payload([
                'code' => 'SH-NIGHT', 'name' => 'Night Shift',
                'start_time' => '22:00', 'end_time' => '06:00',
            ]))
            ->assertSessionHasNoErrors();

        $s = ShiftDefinition::where('code', 'SH-NIGHT')->firstOrFail();
        $this->assertTrue($s->crossesMidnight());
        $this->assertSame('22:00 – 06:00 (+1)', $s->timeRange());
        $this->assertSame(450, $s->workingMinutes()); // 8h - 30m break
    }

    public function test_invalid_time_and_colour_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/shift-definitions', $this->payload(['start_time' => 'morning']))
            ->assertSessionHasErrors('start_time');

        $this->actingAs($user)
            ->post('/hr/shift-definitions', $this->payload(['colour' => 'magenta']))
            ->assertSessionHasErrors('colour');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'edit']);
        $s = ShiftDefinition::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->put("/hr/shift-definitions/{$s->id}", $this->payload([
                'code' => $s->code, 'name' => $s->name, 'end_time' => '16:30',
            ]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.6')->where('action', 'update')
            ->latest('id')->firstOrFail();
        $this->assertSame('14:00', $entry->old_values['end_time']);
        $this->assertSame('16:30', $entry->new_values['end_time']);
    }

    public function test_cross_tenant_record_cannot_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'edit']);
        $foreign = ShiftDefinition::factory()->create();

        $this->actingAs($user)
            ->put("/hr/shift-definitions/{$foreign->id}", $this->payload())
            ->assertNotFound();
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'edit', 'void']);
        $s = ShiftDefinition::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/hr/shift-definitions/{$s->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($s->fresh()->active);

        $this->actingAs($user)->delete("/hr/shift-definitions/{$s->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('shift_definitions', ['id' => $s->id]);

        $this->actingAs($user)->patch("/hr/shift-definitions/{$s->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($s->fresh()->deleted_at);
    }

    public function test_facilities_pivot_syncs_and_forbranch_narrows_feed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.6', ['view', 'create']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/shift-definitions', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors();

        $s = ShiftDefinition::where('code', 'SH-MORN')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $s->facilities->pluck('id')->all());

        ShiftDefinition::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, ShiftDefinition::forBranch($branch->id)->get());
        $this->assertCount(1, ShiftDefinition::forBranch($other->id)->get());
    }
}
