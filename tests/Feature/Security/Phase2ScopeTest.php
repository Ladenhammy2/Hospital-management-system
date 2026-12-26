<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\DoctorProfile;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabSample;
use App\Models\LabSection;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\LabResultService;
use App\Services\LabSampleService;
use App\Services\VisitService;
use App\Support\LabScope;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * §3.2 phase-2 — the two enforcement surfaces landed in this slice:
 *
 *  1. **Lab-section scoping** (`lab_section_user`, LabScope) — armed
 *     on the first assignment in the company; then collect/receive/
 *     enter/verify/amend refuse items outside the actor's sections
 *     (is_system exempt, section-less tests can't lock anyone out,
 *     denials audited outside the tx).
 *  2. **Role.data_scope on the B5.1 consultation lane** — `own`
 *     shows only visits routed to the user's doctor profile;
 *     `department` adds the pool + doctors in the user's
 *     departmentAccess; facility/all leave the lane unclamped.
 *     The row check sits on `start()` too.
 */
class Phase2ScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(?string $dataScope = 'facility'): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        if ($dataScope !== null) {
            $this->grant($user, ['B5.1' => ['view', 'edit'], 'B6.2' => ['edit'], 'B6.3' => ['edit'],
                'B6.5' => ['edit'], 'B6.6' => ['approve']], $dataScope);
        }

        return $user;
    }

    /** A sibling user in the SAME branch — needed for scope-arming
     *  pivots (whereHas inner-scopes users by branch). */
    protected function sameBranchUser(User $anchor): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $anchor->company_id, 'branch_id' => $anchor->branch_id])->save();

        return $user;
    }

    protected function grant(User $user, array $grants, string $dataScope = 'facility', bool $system = false): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => $dataScope,
            'is_system' => $system,
            'company_id' => $user->company_id,
        ]);
        $role->save();

        foreach ($grants as $pageKey => $caps) {
            RolePermission::create(array_merge(
                ['role_id' => $role->id, 'page_key' => $pageKey],
                collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                    ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
            ));
        }

        $user->forceFill(['primary_role_id' => $role->id])->save();
        $user->unsetRelation('primaryRole');

        return $role;
    }

    // ---------- lab helpers ----------

    protected function section(User $user, ?string $name = null): LabSection
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return LabSection::create([
            'code' => 'SEC-'.fake()->unique()->numberBetween(10, 9999),
            'name' => $name ?? 'Section '.fake()->unique()->numberBetween(10, 9999),
            'active' => true, 'display_order' => 1,
        ]);
    }

    protected function orderWith(User $user, array $testOver = []): array
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $test = LabTest::factory()->create(array_merge(
            ['company_id' => $user->company_id], $testOver));
        $order = LabOrder::factory()->create([
            'ordered_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
        $item = LabOrderItem::factory()->create([
            'lab_order_id' => $order->id, 'lab_test_id' => $test->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        return [$order, $item, $test];
    }

    // ---------- consult-lane helpers ----------

    protected function doctor(User $user, ?int $departmentId = null): DoctorProfile
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $staff = Staff::factory()->create([
            'user_id' => $user->id, 'company_id' => $user->company_id,
            'department_id' => $departmentId,
        ]);

        return DoctorProfile::factory()->create([
            'staff_id' => $staff->id, 'company_id' => $user->company_id,
        ]);
    }

    /** Walk-in → triage → consultation lane (mirrors DoctorWorklistTest). */
    protected function consultationReady(User $user, ?int $doctorProfileId = null): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user, $doctorProfileId);

        return $visit->fresh();
    }

    // ---------- lab-section scoping ----------

    public function test_bench_is_unrestricted_until_the_first_assignment(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $section = $this->section($user);
        [$order, $item] = $this->orderWith($user, ['lab_section_id' => $section->id]);

        $this->assertFalse(LabScope::configured());
        // Unconfigured — a draw just works (documented phase-1 floor).
        $sample = app(LabSampleService::class)->collect($order->fresh(), [$item->id], $user, []);
        $this->assertSame('collected', $item->fresh()->status);
        $this->assertNotNull($sample);
    }

    public function test_unassigned_user_is_refused_once_scoping_is_armed(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $section = $this->section($user);
        // Arm scoping — a same-branch colleague is assigned (the
        // whereHas subquery scopes users to the current branch).
        $this->sameBranchUser($user)->assignedLabSections()->attach($section->id);

        [$order, $item] = $this->orderWith($user, ['lab_section_id' => $section->id]);
        $this->assertTrue(LabScope::configured());
        $this->assertFalse(LabScope::mayDesk($user, $item));

        try {
            app(LabSampleService::class)->collect($order->fresh(), [$item->id], $user, []);
            $this->fail('out-of-section collect should have refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('lab section', $e->errors()['item'][0]);
        }
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B6.2']);
        $this->assertSame('ordered', $item->fresh()->status);
    }

    public function test_assigned_user_passes_and_one_bad_item_sinks_the_pick(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $mine = $this->section($user, 'Hematology');
        $theirs = $this->section($user, 'Microbiology');
        $user->assignedLabSections()->attach($mine->id);

        [$order, $in] = $this->orderWith($user, ['lab_section_id' => $mine->id]);
        [, $out] = $this->orderWith($user, ['lab_section_id' => $theirs->id]);

        $this->assertTrue(LabScope::mayDesk($user, $in));
        $this->assertFalse(LabScope::mayDesk($user, $out));

        // A pick spanning both sections refuses the whole draw.
        try {
            app(LabSampleService::class)->collect($order->fresh(), [$in->id, $out->id], $user, []);
            $this->fail('mixed-section pick should have refused');
        } catch (ValidationException) {
        }
        $this->assertSame('ordered', $in->fresh()->status);
        $this->assertSame('ordered', $out->fresh()->status);

        // The in-section pick alone draws fine.
        app(LabSampleService::class)->collect($order->fresh(), [$in->id], $user, []);
        $this->assertSame('collected', $in->fresh()->status);
    }

    public function test_section_less_tests_and_system_roles_cant_be_locked_out(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->sameBranchUser($user)->assignedLabSections()->attach($this->section($user)->id); // arm it

        // No section on the test → nobody can be locked out of it.
        [, $free] = $this->orderWith($user, ['lab_section_id' => null]);
        $this->assertTrue(LabScope::mayDesk($user, $free));

        // is_system reads wider by design.
        $sys = $this->makeUser();
        $this->grant($sys, ['B6.2' => ['edit']], 'facility', true);
        [, $scoped] = $this->orderWith($user, ['lab_section_id' => $this->section($user)->id]);
        $this->assertFalse(LabScope::mayDesk($user, $scoped));   // sanity: regular user is out
        $this->assertTrue(LabScope::mayDesk($sys, $scoped));
    }

    public function test_result_verbs_are_scoped_too(): void
    {
        $user = $this->makeUser();
        $tech = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $section = $this->section($user);
        $user->assignedLabSections()->attach($section->id);   // arm; tech has none

        [, $item, $test] = $this->orderWith($user, ['lab_section_id' => $section->id]);
        $p = LabTestParameter::factory()->create(['company_id' => $user->company_id]);
        $test->parameters()->attach($p->id, ['display_order' => 1]);
        $item->forceFill(['status' => 'received'])->save();

        // enter refuses for the unassigned tech…
        try {
            app(LabResultService::class)->enter($item, [['parameter_id' => $p->id, 'value' => '5.5']], null, $tech, 'B6.5');
            $this->fail('out-of-section enter should have refused');
        } catch (ValidationException) {
        }
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B6.5']);

        // …and verifies for the assigned user.
        $result = app(LabResultService::class)->enter($item->fresh(), [['parameter_id' => $p->id, 'value' => '5.5']], null, $user, 'B6.5');
        $this->assertSame('preliminary', $result->status);

        // verify refuses for the tech (a second signature from another
        // section still isn't theirs to give)…
        try {
            app(LabResultService::class)->verify($result, $tech, 'B6.6');
            $this->fail('out-of-section verify should have refused');
        } catch (ValidationException) {
        }
        // …and passes for a second assigned user (SoD kept).
        $verifier = $this->makeUser();
        $verifier->assignedLabSections()->attach($section->id);
        app(LabResultService::class)->verify($result->fresh(), $verifier, 'B6.6');
        $this->assertSame('final', $result->fresh()->status);
    }

    public function test_the_user_form_assigns_lab_sections(): void
    {
        $admin = $this->makeUser();
        $this->grant($admin, ['A1.1' => ['view', 'create', 'edit']], 'facility', true);
        TenantContext::set($admin->company_id, $admin->branch_id);
        $section = $this->section($admin);
        $role = new Role;
        $role->forceFill(['name' => 'Assignable Role', 'data_scope' => 'facility',
            'company_id' => $admin->company_id]);
        $role->save();

        $this->actingAs($admin)->post('/users', [
            'name' => 'Tech One', 'username' => 'techone',
            'email' => 'tech1@example.com', 'password' => 'Str0ng!Passw0rd',
            'password_confirmation' => 'Str0ng!Passw0rd',
            'primary_role_id' => $role->id, 'branch_id' => $admin->branch_id,
            'lab_section_ids' => [$section->id], 'status' => 'active',
        ])->assertRedirect();

        $newUser = User::where('username', 'techone')->firstOrFail();
        $this->assertSame([$section->id], $newUser->assignedLabSections()->pluck('lab_sections.id')->all());
    }

    // ---------- data_scope on the consultation lane ----------

    public function test_own_scope_sees_only_visits_routed_to_me(): void
    {
        $user = $this->makeUser('own');
        $myProfile = $this->doctor($user);
        $otherProfile = DoctorProfile::factory()->create(['company_id' => $user->company_id]);

        $mine = $this->consultationReady($user, $myProfile->id);
        $pool = $this->consultationReady($user);                     // unassigned
        $other = $this->consultationReady($user, $otherProfile->id); // routed elsewhere

        // The lane shows only the routed-to-me visit — even ?scope=all
        // is clamped away, and the toggle is hidden in the page.
        $this->actingAs($user)->get('/consultations?scope=all')
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 1)
                ->where('waiting.0.visit_id', $mine->id)
                ->where('scopeCeiling', 'own'));

        // A crafted POST on a hidden token refuses + audits.
        $this->actingAs($user)
            ->post("/consultations/tokens/{$pool->currentToken('consultation')->id}/start")
            ->assertSessionHasErrors('token');
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B5.1',
        ]);
        $this->assertSame('waiting', $pool->currentToken('consultation')->status);
    }

    public function test_department_scope_adds_pool_and_dept_doctors_but_not_others(): void
    {
        $user = $this->makeUser('department');
        TenantContext::set($user->company_id, $user->branch_id);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);
        $otherDept = Department::factory()->create(['company_id' => $user->company_id]);
        $user->departmentAccess()->attach($dept->id);

        $myProfile = $this->doctor($user, $dept->id);

        // A colleague doctor staffed in MY department…
        $colleagueUser = $this->makeUser();
        $colleagueProfile = $this->doctor($colleagueUser, $dept->id);
        // …and a doctor in a DIFFERENT department.
        $alienUser = $this->makeUser();
        $alienProfile = $this->doctor($alienUser, $otherDept->id);

        $mine = $this->consultationReady($user, $myProfile->id);
        $pool = $this->consultationReady($user);
        $colleagueVisit = $this->consultationReady($user, $colleagueProfile->id);
        $alienVisit = $this->consultationReady($user, $alienProfile->id);

        $this->actingAs($user)->get('/consultations?scope=all')
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 3)   // mine + pool + dept colleague — the alien is out
                ->where('scopeCeiling', 'department'));

        $visible = collect($this->actingAs($user)->get('/consultations?scope=all')
            ->viewData('page')['props']['waiting'])->pluck('visit_id');
        $this->assertContains($mine->id, $visible);
        $this->assertContains($pool->id, $visible);
        $this->assertContains($colleagueVisit->id, $visible);
        $this->assertNotContains($alienVisit->id, $visible);

        // Row check: the alien visit's token refuses too.
        $this->actingAs($user)
            ->post("/consultations/tokens/{$alienVisit->currentToken('consultation')->id}/start")
            ->assertSessionHasErrors('token');
    }

    public function test_widest_role_wins_so_a_facility_role_unlocks_the_lane(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $narrow = $this->grant($user, ['B5.1' => ['view', 'edit']], 'own');
        $wide = $this->grant($user, ['B5.1' => ['view', 'edit']], 'facility');
        $user->roles()->sync([$narrow->id, $wide->id]);
        $user->forceFill(['primary_role_id' => $narrow->id])->save();
        $user->unsetRelation('primaryRole');

        // dataScope() = widest across roles → facility → lane unclamped.
        $this->assertSame('facility', $user->dataScope());

        $other = $this->consultationReady($user, DoctorProfile::factory()
            ->create(['company_id' => $user->company_id])->id);
        $this->actingAs($user)->get('/consultations?scope=all')
            ->assertInertia(fn ($page) => $page
                ->has('waiting', 1)
                ->where('scopeCeiling', 'lane'));
    }
}
