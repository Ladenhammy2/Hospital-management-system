<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\QueueToken;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.2 — triage priority assessment: the nurse marks a visit
 *  routine / urgent / emergency with a clinical reason, and the
 *  queue stops being FIFO — emergencies surface first on the lane,
 *  in call-next, and downstream on the doctor's queue. Priority
 *  orders; it never gates a move (D-9 owns status flow). */
class TriagePriorityTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B4.2'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    /** Add a second page key to an already-granted role — one row
     *  per key on the same role, as the permission matrix stores it. */
    protected function grantKey(Role $role, array $caps, string $pageKey): void
    {
        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));
    }

    protected function checkedIn(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $visit = Visit::factory()->create();
        $this->post("/visits/triage/visits/{$visit->id}/priority")->assertRedirect('/login');
    }

    public function test_assess_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkedIn($user);

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'emergency',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.2']);
        $this->assertNull($visit->fresh()->priority);
    }

    public function test_assess_sets_priority_with_stamp_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'emergency',
            'priority_note' => 'SpO2 89%',
        ])->assertRedirect();

        $visit->refresh();
        $this->assertSame('emergency', $visit->priority);
        $this->assertSame('SpO2 89%', $visit->priority_note);
        $this->assertSame($user->id, $visit->priority_set_by);
        $this->assertNotNull($visit->priority_set_at);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B4.2',
            'record_type' => Visit::class, 'record_id' => $visit->id,
        ]);
    }

    public function test_reassess_overwrites_with_old_values_in_trail(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);

        app(VisitService::class)->assessPriority($visit, $user, 'routine', null);

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'urgent', 'priority_note' => 'getting worse',
        ])->assertRedirect();

        $this->assertSame('urgent', $visit->fresh()->priority);

        $entry = \App\Models\AuditEntry::query()
            ->where('page_key', 'B4.2')->where('record_id', $visit->id)
            ->latest('id')->first();
        $this->assertSame('routine', $entry->old_values['priority']);
        $this->assertSame('urgent', $entry->new_values['priority']);
    }

    public function test_assess_rejects_unknown_priority(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'critical',
        ])->assertSessionHasErrors(['priority']);
    }

    public function test_assess_locks_once_sent_to_doctor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->checkedIn($user);

        $token = $this->callAtReception($visit, $user);
        $service = app(VisitService::class);
        $service->call($token, $user);
        $service->start($token, $user);
        $service->complete($token, $user); // → waiting_doctor + C token

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'emergency',
        ])->assertSessionHasErrors(['visit']);

        $this->assertNull($visit->fresh()->priority);
    }

    public function test_lane_waiting_list_orders_emergency_first(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view'], 'B3.4'); // lane reader needs B3.4, not B4.2

        $first = $this->checkedIn($user);
        $second = $this->checkedIn($user);
        app(VisitService::class)->assessPriority($second, $user, 'emergency', null);
        $this->callAtReception($first, $user);   // desk calls hand both to triage
        $this->callAtReception($second, $user);

        $this->actingAs($user)->get('/visits/triage')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Triage')
                ->has('waiting', 2)
                ->where('waiting.0.visit_id', $second->id)  // emergency first
                ->where('waiting.0.priority', 'emergency')
                ->where('waiting.1.visit_id', $first->id));
    }

    public function test_call_next_picks_emergency_over_earlier_arrival(): void
    {
        $user = $this->makeUser();
        $role = $this->grant($user, ['view', 'edit'], 'B3.4');
        $this->grantKey($role, ['edit'], 'B4.2');

        $first = $this->checkedIn($user);   // arrived first, unassessed
        $second = $this->checkedIn($user);
        app(VisitService::class)->assessPriority($second, $user, 'emergency', null);
        $t1 = $this->callAtReception($first, $user);
        $t2 = $this->callAtReception($second, $user);

        $this->actingAs($user)->post('/visits/triage/call-next')->assertRedirect();

        $this->assertSame('called', $t2->fresh()->status);
        $this->assertSame('waiting', $t1->fresh()->status);
    }

    public function test_priority_carries_to_the_doctors_queue(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit'], 'B3.2'); // desk needs B3.2

        $service = app(VisitService::class);

        // Two visits both reach the doctor's queue; the later one is
        // urgent — the desk's call-next must pick it ahead of C-01.
        $routine = $this->checkedIn($user);
        $t1 = $this->callAtReception($routine, $user);
        $service->call($t1, $user);
        $service->start($t1, $user);
        $service->complete($t1, $user); // C-01 waiting, no priority

        $urgent = $this->checkedIn($user);
        $service->assessPriority($urgent, $user, 'urgent', null);
        $t2 = $this->callAtReception($urgent, $user);
        $service->call($t2, $user);
        $service->start($t2, $user);
        $service->complete($t2, $user); // C-02 waiting, urgent

        // The desk's waiting list shows the clinical order + chip.
        $this->actingAs($user)->get('/visits/queue?point=consultation')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('waiting.0.label', 'C-02')
                ->where('waiting.0.priority', 'urgent')
                ->where('waiting.1.label', 'C-01'));

        // And call-next picks the urgent one ahead of the earlier C-01.
        $next = $service->callNext('consultation', $user);
        $this->assertSame('C-02', $next->label());
    }

    public function test_cross_branch_visit_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        TenantContext::set($user->company_id, $user->branch_id);

        $otherCompany = Company::factory()->create();
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        ]);

        $this->actingAs($user)->post("/visits/triage/visits/{$visit->id}/priority", [
            'priority' => 'urgent',
        ])->assertNotFound();
    }
}
