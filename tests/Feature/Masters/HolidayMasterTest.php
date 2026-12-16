<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A3.8 — Holidays calendar: gating, CRUD + audit, date rule,
 *  recurs_yearly + colour fields, facilities pivot + forBranch feed. */
class HolidayMasterTest extends TestCase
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
            'code' => 'HOL-XMAS',
            'name' => 'Christmas Day',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'date' => '2026-12-25',
            'recurs_yearly' => true,
            'colour' => 'red',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/hr/holidays')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $h = Holiday::factory()->create();

        $this->actingAs($user)->get('/hr/holidays')->assertForbidden();
        $this->actingAs($user)->post('/hr/holidays', $this->payload())->assertForbidden();
        $this->actingAs($user)->put("/hr/holidays/{$h->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/hr/holidays/{$h->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A3.8']);
    }

    public function test_index_renders_for_permitted_user(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view']);
        Holiday::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->get('/hr/holidays')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Masters/Holidays'));
    }

    public function test_create_with_date_recurs_and_colour(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/holidays', $this->payload())
            ->assertSessionHasNoErrors();

        $h = Holiday::where('code', 'HOL-XMAS')->firstOrFail();
        $this->assertSame('2026-12-25', $h->date->toDateString());
        $this->assertTrue($h->recurs_yearly);
        $this->assertSame('red', $h->colour);
        $this->assertSame($user->company_id, $h->company_id);
        // Date label honors the configured default format (d/m/Y).
        $this->assertSame('25/12/2026', $h->dateLabel());
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A3.8']);
    }

    public function test_invalid_date_and_colour_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'create']);

        $this->actingAs($user)
            ->post('/hr/holidays', $this->payload(['date' => '25-12-2026']))
            ->assertSessionHasErrors('date');

        $this->actingAs($user)
            ->post('/hr/holidays', $this->payload(['colour' => 'magenta']))
            ->assertSessionHasErrors('colour');
    }

    public function test_update_writes_old_new_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'edit']);
        $h = Holiday::factory()->create([
            'company_id' => $user->company_id, 'date' => '2026-01-01',
        ]);

        $this->actingAs($user)
            ->put("/hr/holidays/{$h->id}", $this->payload([
                'code' => $h->code, 'name' => $h->name, 'date' => '2026-12-26',
            ]))
            ->assertSessionHasNoErrors();

        $entry = AuditEntry::where('page_key', 'A3.8')->where('action', 'update')
            ->latest('id')->firstOrFail();
        $this->assertSame('2026-01-01', $entry->old_values['date']);
        $this->assertSame('2026-12-26', $entry->new_values['date']);
    }

    public function test_cross_tenant_record_cannot_be_updated(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'edit']);
        $foreign = Holiday::factory()->create();

        $this->actingAs($user)
            ->put("/hr/holidays/{$foreign->id}", $this->payload())
            ->assertNotFound();
    }

    public function test_status_toggle_and_soft_delete_restore(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'edit', 'void']);
        $h = Holiday::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->patch("/hr/holidays/{$h->id}/status")
            ->assertSessionHasNoErrors();
        $this->assertFalse($h->fresh()->active);

        $this->actingAs($user)->delete("/hr/holidays/{$h->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('holidays', ['id' => $h->id]);

        $this->actingAs($user)->patch("/hr/holidays/{$h->id}/restore")
            ->assertSessionHasNoErrors();
        $this->assertNull($h->fresh()->deleted_at);
    }

    public function test_facilities_pivot_syncs_and_forbranch_narrows_feed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A3.8', ['view', 'create']);

        $branch = Branch::factory()->create(['company_id' => $user->company_id]);
        $other = Branch::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post('/hr/holidays', $this->payload(['facility_ids' => [$branch->id]]))
            ->assertSessionHasNoErrors();

        $h = Holiday::where('code', 'HOL-XMAS')->firstOrFail();
        $this->assertEqualsCanonicalizing([$branch->id], $h->facilities->pluck('id')->all());

        Holiday::factory()->create(['company_id' => $user->company_id]);
        $this->assertCount(2, Holiday::forBranch($branch->id)->get());
        $this->assertCount(1, Holiday::forBranch($other->id)->get());
    }
}
