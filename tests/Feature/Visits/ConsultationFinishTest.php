<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit fix items 1+2 — the encounter's close path: the doctor's
 *  finish, the queue desk's generic done, terminal-visit cleanup,
 *  and start's idempotent/never-revive guarantees. */
class ConsultationFinishTest extends TestCase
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

    protected function grant(User $user, array $grants): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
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

        return $role;
    }

    protected function consulting(User $user): Visit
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
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }

    // ── the doctor's finish ──────────────────────────────────────

    public function test_finish_closes_the_encounter_and_completes_the_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        $encounter = $visit->currentEncounter();
        $this->assertTrue($encounter->isOpen());

        $this->actingAs($user)
            ->post("/visits/{$visit->id}/consult/finish")
            ->assertRedirect('/consultations');

        $visit->refresh();
        $this->assertNotNull($encounter->fresh()->ended_at);
        $this->assertFalse($encounter->fresh()->isOpen());
        $this->assertEquals('completed', $visit->status);
        $this->assertNotNull($visit->completed_at);

        // The consultation token closed too.
        $this->assertEquals('done',
            $visit->queueTokens()->where('service_point', 'consultation')->latest('id')->first()->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.2',
        ]);
    }

    public function test_after_finish_every_writer_is_frozen(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit'], 'B5.4' => ['view', 'create', 'edit']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/finish")->assertRedirect();

        $code = DiagnosisCode::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'diagnosis_code_id' => $code->id, 'type' => 'primary',
        ])->assertSessionHasErrors();

        $this->assertEquals(0, Diagnosis::count());
    }

    public function test_finish_requires_the_edit_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/finish")
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.2']);
        $this->assertTrue($visit->currentEncounter()->isOpen());
    }

    public function test_finish_without_an_open_encounter_errors(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit']]);

        // A visit that never reached consultation — checked in only.
        TenantContext::set($user->company_id, $user->branch_id);
        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'waiting', $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/finish")
            ->assertSessionHasErrors('encounter');
    }

    public function test_finish_on_a_stale_queue_token_still_closes_the_visit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        $encounter = $visit->currentEncounter();

        // Overnight consult — the token belongs to a previous day's
        // queue; assertLive would refuse the desk-complete path.
        $visit->queueTokens()->update(['queue_date' => now()->subDay()]);

        $this->actingAs($user)
            ->post("/visits/{$visit->id}/consult/finish")
            ->assertRedirect('/consultations');

        $this->assertEquals('completed', $visit->fresh()->status);
        $this->assertNotNull($encounter->fresh()->ended_at);
    }

    // ── the queue-desk path also closes the encounter ────────────

    public function test_queue_done_on_a_consultation_token_closes_the_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B3.2' => ['view', 'edit']]);
        $visit = $this->consulting($user);
        $encounter = $visit->currentEncounter();
        $token = $visit->currentToken('consultation');

        app(VisitService::class)->complete($token->fresh(), $user);

        $this->assertEquals('completed', $visit->fresh()->status);
        $this->assertNotNull($encounter->fresh()->ended_at);
        $this->assertFalse($encounter->fresh()->isOpen());
    }

    public function test_a_cancelled_visit_closes_its_open_encounter(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);
        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'patient left', $user);

        // in_consultation can't legally cancel — the dangling case the
        // hook guards is a pre-consultation visit carrying an open
        // encounter row (legacy data / manual fix-up). waiting_doctor
        // CAN cancel.
        $visit->forceFill(['status' => 'waiting_doctor'])->save();
        $encounter = Encounter::create([
            'visit_id' => $visit->id, 'encounter_type' => 'outpatient',
            'started_by' => $user->id, 'started_at' => now(),
        ]);

        app(VisitService::class)->transition($visit->fresh(), 'cancelled', $user, 'patient left');

        $this->assertEquals('cancelled', $visit->fresh()->status);
        $this->assertNotNull($encounter->fresh()->ended_at);
    }

    // ── start's guarantees ───────────────────────────────────────

    public function test_second_start_returns_the_same_open_encounter_once(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $token = $visit->currentToken('consultation');
        $service = app(ConsultationService::class);

        $again = $service->startConsultation($token->fresh(), $user);

        $this->assertEquals($visit->currentEncounter()->id, $again->id);
        $this->assertEquals(1, Encounter::count());
        // Exactly one create audit for the encounter — no phantom rows.
        $this->assertEquals(1, $visit->encounters()->count());
    }

    public function test_start_never_revives_a_closed_encounter(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $encounter = $visit->currentEncounter();

        // Force the edge state: encounter ended while the visit is
        // still in_consultation (e.g. manual close). A new start must
        // open a NEW encounter, not resurrect the closed one.
        $encounter->forceFill(['ended_at' => now()])->save();

        $new = app(ConsultationService::class)
            ->startConsultation($visit->currentToken('consultation')->fresh(), $user);

        $this->assertNotEquals($encounter->id, $new->id);
        $this->assertNull($new->ended_at);
        $this->assertEquals(2, Encounter::count());
    }
}
