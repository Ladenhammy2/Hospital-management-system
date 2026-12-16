<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B3.5 — the per-patient visit ledger: read-only, branch-scoped,
 *  and the ledger open itself is an audited PHI read. */
class VisitHistoryTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B3.5'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function patient(User $user, array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge(
            ['company_id' => $user->company_id, 'branch_id' => $user->branch_id],
            $overrides
        ));
    }

    protected function checkedIn(User $user, ?Patient $patient = null): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            $patient ?? $this->patient($user), null, 'walk_in', null, $user);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/history')->assertRedirect('/login');
        $this->get('/visits/history/search?q=ab')->assertRedirect('/login');
    }

    public function test_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);

        $this->actingAs($user)->get('/visits/history')->assertForbidden();
        $this->actingAs($user)->get("/visits/history?patient={$patient->id}")->assertForbidden();
        $this->actingAs($user)->get('/visits/history/search?q=ab')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.5']);
    }

    public function test_picker_only_when_no_patient_selected(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $this->actingAs($user)->get('/visits/history')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/History')
                ->where('patient', null)
                ->has('visits', 0));
    }

    public function test_ledger_lists_encounters_newest_first_with_journey(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $patient = $this->patient($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $old = $this->checkedIn($user, $patient);
        // One open visit per patient — close the first before the next check-in.
        app(VisitService::class)->transition($old->fresh(), 'cancelled', $user, 'left before triage');
        $old->forceFill(['arrived_at' => now()->subDays(3)])->save();
        $this->checkedIn($user, $patient);

        $this->actingAs($user)->get("/visits/history?patient={$patient->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/History')
                ->where('patient.mrn', $patient->mrn)
                ->has('visits', 2)
                ->where('visits.0.journey.0.label', 'T-02')
                ->where('visits.1.journey.0.label', 'T-01')
                ->where('stats.total', 2)
                ->where('stats.completed', 0));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B3.5',
        ]);
    }

    public function test_ledger_carries_outcome_details(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $patient = $this->patient($user);

        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn($patient, null, 'walk_in', 'headache', $user);
        $service->transition($visit->fresh(), 'cancelled', $user, 'walked out');

        $this->actingAs($user)->get("/visits/history?patient={$patient->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('visits.0.status', 'cancelled')
                ->where('visits.0.detail', 'walked out')
                ->where('stats.cancelled', 1));
    }

    public function test_cross_branch_patient_is_not_resolvable(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        $foreign = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $otherBranch->id,
        ]);

        $this->actingAs($user)->get("/visits/history?patient={$foreign->id}")
            ->assertNotFound();
    }

    public function test_search_feed_is_scoped_and_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $local = $this->patient($user, ['first_name' => 'FindMeLocal']);

        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $otherBranch->id,
            'first_name' => 'FindMeForeign',
        ]);

        $merged = $this->patient($user, ['first_name' => 'FindMeMerged']);
        $merged->forceFill(['merged_into_id' => $local->id])->save();

        $rows = $this->actingAs($user)
            ->getJson('/visits/history/search?q=FindMe')->json('rows');

        $this->assertCount(1, $rows);
        $this->assertSame($local->id, $rows[0]['id']);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'B3.5',
        ]);
    }
}
