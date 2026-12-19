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

/** B3.3 — the waiting-room board: permission-gated, today's queue per
 *  service point, and above all PHI-free — the feed must expose token
 *  labels only (no patient names, MRNs or visit numbers on a wall
 *  screen). The feed is deliberately unaudited (10-second polling);
 *  the page view itself is audited. */
class QueueBoardTest extends TestCase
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
            ['role_id' => $role->id, 'page_key' => 'B3.3'],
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
        $this->get('/visits/board')->assertRedirect('/login');
        $this->get('/visits/board/feed')->assertRedirect('/login');
    }

    public function test_board_is_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/visits/board')->assertForbidden();
        $this->actingAs($user)->get('/visits/board/feed')->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B3.3']);
    }

    public function test_page_renders_board_with_all_service_points(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $this->checkedIn($user);

        $this->actingAs($user)->get('/visits/board')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Board')
                ->has('points', 3)
                ->where('points.0.key', 'reception')
                ->where('points.0.up_next.0', 'Q-01')
                ->where('points.1.key', 'triage')
                ->where('points.2.key', 'consultation'));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B3.3']);
    }

    public function test_feed_reports_each_live_status(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $service = app(VisitService::class);

        $waiting = $this->callAtReception($this->checkedIn($user), $user);

        $calledVisit = $this->checkedIn($user);
        $service->call($this->callAtReception($calledVisit, $user), $user);

        $servingVisit = $this->checkedIn($user);
        $servingToken = $this->callAtReception($servingVisit, $user);
        $service->call($servingToken, $user);
        $service->start($servingToken, $user);

        // A done token and a no_answer token must stay off the board.
        $service->complete($servingToken->fresh(), $user);
        $noAnswerVisit = $this->checkedIn($user);
        $naToken = $this->callAtReception($noAnswerVisit, $user);
        $service->call($naToken, $user);
        $service->noAnswer($naToken->fresh(), $user);

        $json = $this->actingAs($user)->getJson('/visits/board/feed')
            ->assertOk()->json();

        $triage = collect($json['points'])->firstWhere('key', 'triage');
        $this->assertSame([], $triage['serving']);          // T-03 completed → off the board
        $this->assertSame(['T-02'], $triage['called']);
        $this->assertSame(['T-01'], $triage['up_next']);    // T-04 no_answer is not the line
        $this->assertSame(1, $triage['waiting_count']);

        $consultation = collect($json['points'])->firstWhere('key', 'consultation');
        $this->assertSame(['C-01'], $consultation['up_next']);
    }

    public function test_feed_never_exposes_patient_data(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $patient = $this->patient($user, [
            'first_name' => 'PHISHouldNotLeak',
            'last_name' => 'WallScreen',
        ]);
        $visit = $this->checkedIn($user, $patient);

        $body = $this->actingAs($user)->get('/visits/board/feed')
            ->assertOk()->getContent();

        foreach (['PHISHouldNotLeak', 'WallScreen', $patient->mrn, $visit->visit_number] as $leak) {
            $this->assertStringNotContainsString((string) $leak, $body);
        }
    }

    public function test_board_is_branch_scoped_and_today_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user);
        $visit = $this->checkedIn($user);
        $this->callAtReception($visit, $user); // desk call hands the visit to triage

        // Another branch's token — same company — must not appear.
        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        QueueToken::factory()->create([
            'service_point' => 'triage', 'token_number' => 9, 'status' => 'waiting',
        ])->forceFill([
            'company_id' => $user->company_id, 'branch_id' => $otherBranch->id,
        ])->save();

        // Yesterday's token must not appear.
        QueueToken::factory()->create([
            'service_point' => 'triage', 'token_number' => 8, 'status' => 'waiting',
            'queue_date' => now()->subDay()->toDateString(),
        ])->forceFill([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ])->save();

        $json = $this->actingAs($user)->getJson('/visits/board/feed')->assertOk()->json();
        $triage = collect($json['points'])->firstWhere('key', 'triage');

        $this->assertSame(['T-01'], $triage['up_next']);
        $this->assertSame(1, $triage['waiting_count']);
    }

    public function test_feed_polling_writes_no_audit_entries(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $before = \DB::table('audit_entries')->count();
        $this->actingAs($user)->getJson('/visits/board/feed')->assertOk();
        $this->actingAs($user)->getJson('/visits/board/feed')->assertOk();
        $after = \DB::table('audit_entries')->count();

        $this->assertSame($before, $after);
    }
}
