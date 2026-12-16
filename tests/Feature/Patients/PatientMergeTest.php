<?php

namespace Tests\Feature\Patients;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\IdType;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** B1.4 — duplicate detection & merge: pair scan, scoped picker,
 *  merge transaction (gap-fill + chained re-point + dual audit),
 *  guards and capability gating. */
class PatientMergeTest extends TestCase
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
            'data_scope' => 'company',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B1.4'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function makePatient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
            'phone' => '+2119'.fake()->unique()->numerify('########'),
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/patients/duplicates')->assertRedirect('/login');
        $this->get('/patients/merge')->assertRedirect('/login');
        $this->get('/patients/merge/search?q=ab')->assertRedirect('/login');
        $this->post('/patients/merge', [])->assertRedirect('/login');
    }

    public function test_denied_without_permission_and_audited(): void
    {
        $user = $this->makeUser();
        $p = $this->makePatient($user);

        $this->actingAs($user)->get('/patients/duplicates')->assertForbidden();
        $this->actingAs($user)->get('/patients/merge')->assertForbidden();
        $this->actingAs($user)->get('/patients/merge/search?q=ab')->assertForbidden();
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $p->id, 'drop_id' => $p->id,
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B1.4']);
    }

    public function test_view_role_cannot_merge(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $keep = $this->makePatient($user);
        $drop = $this->makePatient($user);

        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $keep->id, 'drop_id' => $drop->id,
        ])->assertForbidden();
    }

    public function test_scan_detects_pairs_by_name_dob_phone_and_id(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        // Pair 1: same name + dob.
        $a1 = $this->makePatient($user, ['first_name' => 'Juma', 'last_name' => 'Ladu', 'dob' => '1990-01-01']);
        $a2 = $this->makePatient($user, ['first_name' => 'juma ', 'last_name' => 'LADU', 'dob' => '1990-01-01']);

        // Pair 2: same phone.
        $b1 = $this->makePatient($user, ['phone' => '+211900111222']);
        $b2 = $this->makePatient($user, ['phone' => '+211900111222']);

        // Pair 3: same ID type + number.
        $idType = IdType::factory()->create(['company_id' => $user->company_id, 'must_be_unique' => false]);
        $c1 = $this->makePatient($user, ['id_type_id' => $idType->id, 'id_number' => 'NID-77']);
        $c2 = $this->makePatient($user, ['id_type_id' => $idType->id, 'id_number' => 'NID-77']);

        // Noise: unique records + an already-merged duplicate.
        $this->makePatient($user, ['first_name' => 'Unique', 'last_name' => 'Person']);
        $merged = $this->makePatient($user, ['first_name' => 'Juma', 'last_name' => 'Ladu', 'dob' => '1990-01-01']);
        $merged->forceFill(['merged_into_id' => $a1->id])->save();

        $this->actingAs($user)->get('/patients/duplicates')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Patients/Duplicates')
                ->has('pairs', 3)
            );

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B1.4', 'reason' => 'Duplicate scan viewed',
        ]);
    }

    public function test_merge_flags_loser_and_fills_gaps_on_survivor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $keep = $this->makePatient($user, ['first_name' => 'Juma', 'email' => null]);
        $drop = $this->makePatient($user, ['email' => 'juma@example.com', 'alt_phone' => '+211955000000']);

        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $keep->id, 'drop_id' => $drop->id, 'reason' => 'double registration',
        ])->assertSessionHasNoErrors()->assertRedirect(route('patients.duplicates'));

        $keep->refresh();
        $drop->refresh();

        // Survivor adopts missing details; the loser is retired not deleted.
        $this->assertSame('juma@example.com', $keep->email);
        $this->assertSame('+211955000000', $keep->alt_phone);
        $this->assertSame($keep->id, $drop->merged_into_id);
        $this->assertNotNull($drop->mrn); // MRN kept for history

        // Both records carry an audited update entry (U-2).
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.4', 'record_id' => $drop->id,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B1.4', 'record_id' => $keep->id,
        ]);
    }

    public function test_merge_survivor_never_loses_existing_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $keep = $this->makePatient($user, ['email' => 'keep@example.com']);
        $drop = $this->makePatient($user, ['email' => 'drop@example.com']);

        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $keep->id, 'drop_id' => $drop->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('keep@example.com', $keep->refresh()->email);
    }

    public function test_chained_merges_repoint_to_survivor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $a = $this->makePatient($user);
        $b = $this->makePatient($user);
        $c = $this->makePatient($user);

        // C was already merged into B; merging B into A must re-point C → A.
        $c->forceFill(['merged_into_id' => $b->id])->save();

        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $a->id, 'drop_id' => $b->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame($a->id, $b->refresh()->merged_into_id);
        $this->assertSame($a->id, $c->refresh()->merged_into_id);
    }

    public function test_merge_guards(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $p = $this->makePatient($user);
        $merged = $this->makePatient($user);
        $merged->forceFill(['merged_into_id' => $p->id])->save();
        $trashed = $this->makePatient($user);
        $trashed->delete();
        $foreign = Patient::factory()->create(); // other company

        // Same record.
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $p->id, 'drop_id' => $p->id,
        ])->assertSessionHasErrors('drop_id');

        // Loser already merged.
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $p->id, 'drop_id' => $merged->id,
        ])->assertSessionHasErrors('drop_id');

        // Survivor already merged (chained target must be the survivor).
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $merged->id, 'drop_id' => $p->id,
        ])->assertSessionHasErrors('keep_id');

        // Deleted loser → 404 at scoped resolution.
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $p->id, 'drop_id' => $trashed->id,
        ])->assertNotFound();

        // Cross-company record is invisible → 404 (S-5).
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $p->id, 'drop_id' => $foreign->id,
        ])->assertNotFound();
    }

    public function test_merge_reaches_records_from_other_facilities_in_company(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);

        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        $keep = $this->makePatient($user);
        $drop = $this->makePatient($user, ['branch_id' => $otherBranch->id]);

        // The loser is outside the actor's branch — merge is company-scoped.
        $this->actingAs($user)->post('/patients/merge', [
            'keep_id' => $keep->id, 'drop_id' => $drop->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame($keep->id, $drop->refresh()->merged_into_id);
    }

    public function test_search_returns_minimal_fields_and_skips_merged(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);

        $found = $this->makePatient($user, ['first_name' => 'Zelle', 'last_name' => 'Query']);
        $merged = $this->makePatient($user, ['first_name' => 'Zelle', 'last_name' => 'Merged']);
        $merged->forceFill(['merged_into_id' => $found->id])->save();

        $res = $this->actingAs($user)->getJson('/patients/merge/search?q=Zelle');
        $res->assertOk();
        $rows = $res->json('rows');

        $this->assertCount(1, $rows);
        $this->assertSame($found->id, $rows[0]['id']);
        // Minimal fields only (P-6) — no NOK, no ID numbers, no location.
        $this->assertArrayNotHasKey('nok_name', $rows[0]);
        $this->assertArrayNotHasKey('id_number', $rows[0]);
    }
}
