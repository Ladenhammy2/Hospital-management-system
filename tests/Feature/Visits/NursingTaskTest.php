<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\NursingTask;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.5 — the nursing task board: pending → done | skipped (D-9),
 *  open-visit gate on add, cross-branch scoping, audited under B4.5.
 *  Terminal rows persist for the record (D-7). */
class NursingTaskTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B4.5'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function openVisit(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);
    }

    protected function task(User $user, Visit $visit, array $attrs = []): NursingTask
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return NursingTask::factory()->create(array_merge([
            'visit_id' => $visit->id,
        ], $attrs));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/visits/nursing-tasks')->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->openVisit($user);
        $task = $this->task($user, $visit);

        $this->actingAs($user)->get('/visits/nursing-tasks')->assertForbidden();
        $this->actingAs($user)->post('/visits/nursing-tasks', [
            'visit_id' => $visit->id, 'task' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/complete")->assertForbidden();
        $this->actingAs($user)->get('/visits/nursing-tasks/open-visits')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.5']);
    }

    public function test_board_renders_pending_and_resolved_today(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        $this->task($user, $visit, ['task' => 'Repeat BP']);
        $this->task($user, $visit, [
            'task' => 'Old done', 'status' => 'done',
            'done_by' => $user->id, 'done_at' => now()->subDay(), // yesterday — not shown
        ]);
        $this->task($user, $visit, [
            'task' => 'Done today', 'status' => 'done',
            'done_by' => $user->id, 'done_at' => now(),
        ]);

        $this->actingAs($user)->get('/visits/nursing-tasks')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/NursingTasks')
                ->has('pending', 1)
                ->where('pending.0.task', 'Repeat BP')
                ->has('resolved', 1)
                ->where('resolved.0.task', 'Done today')
                ->where('stats.pending', 1)
                ->where('stats.done_today', 1));
    }

    public function test_add_task_to_open_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post('/visits/nursing-tasks', [
            'visit_id' => $visit->id,
            'task' => '  Repeat BP in 30 minutes  ',
            'due_at' => now()->addHour()->toDateTimeString(),
        ])->assertRedirect();

        $t = NursingTask::sole();
        $this->assertSame('pending', $t->status);
        $this->assertSame('Repeat BP in 30 minutes', $t->task); // trimmed
        $this->assertNotNull($t->due_at);
        $this->assertSame($visit->id, $t->visit_id);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B4.5',
            'record_type' => NursingTask::class,
        ]);
    }

    public function test_closed_visit_takes_no_tasks(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        app(VisitService::class)->transition($visit, 'cancelled', $user, 'left');

        $this->actingAs($user)->post('/visits/nursing-tasks', [
            'visit_id' => $visit->id, 'task' => 'x',
        ])->assertSessionHasErrors(['visit']);

        $this->assertSame(0, NursingTask::count());
    }

    public function test_foreign_company_visit_id_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        TenantContext::set($user->company_id, $user->branch_id);

        $otherCompany = Company::factory()->create();
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        ]);

        $this->actingAs($user)->post('/visits/nursing-tasks', [
            'visit_id' => $visit->id, 'task' => 'x',
        ])->assertSessionHasErrors(['visit_id']);

        $this->assertSame(0, NursingTask::count());
    }

    public function test_complete_stamps_who_when_and_note(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->openVisit($user);
        $task = $this->task($user, $visit, ['task' => 'Repeat BP']);

        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/complete", [
            'note' => '118/76, stable',
        ])->assertRedirect();

        $t = $task->fresh();
        $this->assertSame('done', $t->status);
        $this->assertSame('118/76, stable', $t->completion_note);
        $this->assertSame($user->id, $t->done_by);
        $this->assertNotNull($t->done_at);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B4.5',
            'record_type' => NursingTask::class,
        ]);
    }

    public function test_skip_records_reason(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->openVisit($user);
        $task = $this->task($user, $visit);

        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/skip", [
            'note' => 'patient in consultation',
        ])->assertRedirect();

        $t = $task->fresh();
        $this->assertSame('skipped', $t->status);
        $this->assertSame('patient in consultation', $t->completion_note);
    }

    public function test_terminal_task_rejects_further_moves(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $visit = $this->openVisit($user);
        $task = $this->task($user, $visit, [
            'status' => 'done', 'done_by' => $user->id, 'done_at' => now(),
        ]);

        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/skip")
            ->assertSessionHasErrors(['task']);
        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/complete")
            ->assertSessionHasErrors(['task']);

        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_pending_sorts_due_first_then_fifo(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        $anytime = $this->task($user, $visit, ['task' => 'Anytime']);
        $later = $this->task($user, $visit, ['task' => 'Later', 'due_at' => now()->addHours(2)]);
        $soon = $this->task($user, $visit, ['task' => 'Soon', 'due_at' => now()->addHour()]);

        $this->actingAs($user)->get('/visits/nursing-tasks')
            ->assertInertia(fn ($page) => $page
                ->where('pending.0.task', 'Soon')
                ->where('pending.1.task', 'Later')
                ->where('pending.2.task', 'Anytime'));
    }

    public function test_overdue_flag_computed(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        $this->task($user, $visit, ['task' => 'Past due', 'due_at' => now()->subHour()]);
        $this->task($user, $visit, ['task' => 'Future', 'due_at' => now()->addHour()]);

        $this->actingAs($user)->get('/visits/nursing-tasks')
            ->assertInertia(fn ($page) => $page
                ->where('pending.0.task', 'Past due')
                ->where('pending.0.is_overdue', true)
                ->where('pending.1.is_overdue', false)
                ->where('stats.overdue', 1));
    }

    public function test_open_visits_feed_lists_only_open_visits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        // Close one visit — it must not appear.
        $closed = $this->openVisit($user);
        app(VisitService::class)->transition($closed, 'cancelled', $user, 'x');

        $rows = $this->actingAs($user)
            ->getJson('/visits/nursing-tasks/open-visits')
            ->assertOk()
            ->json();

        $labels = collect($rows)->pluck('label')->implode(' ');
        $this->assertStringContainsString($visit->visit_number, $labels);
        $this->assertStringNotContainsString($closed->visit_number, $labels);
    }

    public function test_cross_branch_task_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        TenantContext::set($user->company_id, $user->branch_id);

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        TenantContext::set($otherCompany->id, $otherBranch->id);
        $task = NursingTask::factory()->create([
            'visit_id' => Visit::factory()->create([
                'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id,
            ])->id,
        ]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post("/visits/nursing-tasks/{$task->id}/complete")
            ->assertNotFound();
    }
}
