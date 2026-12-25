<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Encounter;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A1.12 — branch administration: gating, CRUD, the single-main
 *  invariant, deactivate/delete guards, tenant scoping, audit. */
class BranchManagementTest extends TestCase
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

    protected function branch(User $user, array $attrs = []): Branch
    {
        return Branch::factory()->create(array_merge([
            'company_id' => $user->company_id,
        ], $attrs));
    }

    // ------------------------------------------------- gating + CRUD

    public function test_view_requires_capability_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/branches')->assertForbidden();

        $this->grant($user, 'A1.12', ['view']);
        $this->actingAs($user)->get('/branches')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Branches/Index'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'A1.12']);
    }

    public function test_create_writes_branch_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'create']);
        $home = $this->branch($user, ['is_main' => true]);

        $this->actingAs($user)->post('/branches', [
            'name' => 'West Wing', 'code' => 'WEST', 'email' => 'west@clinic.test',
            'phone' => '+254700000', 'address' => '1 Rd', 'is_main' => false, 'is_active' => true,
        ])->assertRedirect();

        $b = Branch::where('code', 'WEST')->firstOrFail();
        $this->assertSame($user->company_id, $b->company_id);
        $this->assertFalse($b->is_main); // home stays main
        $this->assertTrue($home->fresh()->is_main);

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A1.12']);
    }

    public function test_first_branch_is_main_automatically(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'create']);
        // No branches at all for this company.
        Branch::where('company_id', $user->company_id)->delete();

        $this->actingAs($user)->post('/branches', [
            'name' => 'Only One', 'code' => 'ONLY', 'is_main' => false,
        ])->assertRedirect();

        $this->assertTrue(Branch::where('code', 'ONLY')->firstOrFail()->is_main);
    }

    public function test_setting_main_clears_siblings_atomically(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $a = $this->branch($user, ['is_main' => true]);
        $b = $this->branch($user, ['is_main' => false]);

        $this->actingAs($user)->put("/branches/{$b->id}", [
            'name' => $b->name, 'code' => $b->code, 'is_main' => true, 'is_active' => true,
        ])->assertRedirect();

        $this->assertTrue($b->fresh()->is_main);
        $this->assertFalse($a->fresh()->is_main);
        // Exactly one main remains.
        $this->assertSame(1, Branch::where('company_id', $user->company_id)->where('is_main', true)->count());
    }

    public function test_cannot_demote_the_only_main(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $main = $this->branch($user, ['is_main' => true]);
        $this->branch($user, ['is_main' => false]);

        $this->actingAs($user)->put("/branches/{$main->id}", [
            'name' => $main->name, 'code' => $main->code, 'is_main' => false, 'is_active' => true,
        ])->assertSessionHasErrors('is_main');

        $this->assertTrue($main->fresh()->is_main);
    }

    public function test_unique_code_and_name_within_company(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'create']);
        $this->branch($user, ['code' => 'DUP', 'name' => 'Dup Name']);

        $this->actingAs($user)->post('/branches', [
            'name' => 'Other Name', 'code' => 'DUP',
        ])->assertSessionHasErrors('code');

        $this->actingAs($user)->post('/branches', [
            'name' => 'Dup Name', 'code' => 'OTHER',
        ])->assertSessionHasErrors('name');
    }

    // ------------------------------------------------- guards

    public function test_cannot_deactivate_last_active_branch(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $only = $this->branch($user, ['is_active' => true]);

        $this->actingAs($user)->patch("/branches/{$only->id}/status")
            ->assertSessionHasErrors('status');

        $this->assertTrue($only->fresh()->is_active);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.12']);
    }

    public function test_cannot_deactivate_home_branch_of_users(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $home = $this->branch($user);
        $this->branch($user); // another active branch exists
        $resident = $this->makeUser(['company_id' => $user->company_id, 'branch_id' => $home->id]);

        $this->actingAs($user)->patch("/branches/{$home->id}/status")
            ->assertSessionHasErrors('status');

        $this->assertTrue($home->fresh()->is_active);
        // Deactivating after the user moved away works.
        $resident->forceFill(['branch_id' => null])->save();
        $this->actingAs($user)->patch("/branches/{$home->id}/status")
            ->assertSessionDoesntHaveErrors();
        $this->assertFalse($home->fresh()->is_active);
    }

    public function test_cannot_deactivate_branch_with_open_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $branch = $this->branch($user);
        $this->branch($user); // keep a second active branch

        Encounter::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => $branch->id,
            'ended_at' => null,
        ]);

        $this->actingAs($user)->patch("/branches/{$branch->id}/status")
            ->assertSessionHasErrors('status');
    }

    public function test_cannot_deactivate_branch_with_open_cashier_shift(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit']);
        $branch = $this->branch($user);
        $this->branch($user);

        (new CashierShift())->forceFill([
            'company_id' => $user->company_id,
            'branch_id' => $branch->id,
            'cashier_id' => $user->id,
            'shift_number' => 'SH-1',
            'counter' => 'C1',
            'opening_float' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ])->save();

        $this->actingAs($user)->patch("/branches/{$branch->id}/status")
            ->assertSessionHasErrors('status');
    }

    public function test_destroy_refused_when_used_then_soft_deletes_when_clean(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'edit', 'void']);

        $used = $this->branch($user);
        $this->branch($user); // second active branch so the blocker isn't "last active"
        $this->makeUser(['company_id' => $user->company_id, 'branch_id' => $used->id]);

        $this->actingAs($user)->delete("/branches/{$used->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($used->fresh()->deleted_at);

        // A never-referenced branch deletes cleanly.
        $clean = $this->branch($user, ['is_active' => false]);
        $this->actingAs($user)->delete("/branches/{$clean->id}")
            ->assertSessionDoesntHaveErrors();
        $this->assertNotNull($clean->fresh()->deleted_at);

        // And restores.
        $this->actingAs($user)->patch("/branches/{$clean->id}/restore")
            ->assertSessionDoesntHaveErrors();
        $this->assertNull($clean->fresh()->deleted_at);
    }

    // ------------------------------------------------- scoping + export

    public function test_foreign_company_branch_invisible_and_untouchable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'create', 'edit', 'void']);

        $other = Company::factory()->create();
        $foreign = Branch::factory()->create(['company_id' => $other->id]);

        $this->actingAs($user)->get('/branches')
            ->assertInertia(fn ($p) => $p->where('rows', [])->etc());
        $this->actingAs($user)->put("/branches/{$foreign->id}", ['name' => 'X', 'code' => 'X'])->assertNotFound();
        $this->actingAs($user)->patch("/branches/{$foreign->id}/status")->assertNotFound();
        $this->actingAs($user)->delete("/branches/{$foreign->id}")->assertNotFound();
    }

    public function test_export_streams_csv_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view', 'export']);
        $this->branch($user, ['code' => 'EXP1']);

        $response = $this->actingAs($user)->get('/branches-export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('EXP1', $response->streamedContent());

        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A1.12']);
    }

    public function test_create_requires_create_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.12', ['view']);

        $this->actingAs($user)->post('/branches', [
            'name' => 'Nope', 'code' => 'NOPE',
        ])->assertForbidden();
    }
}
