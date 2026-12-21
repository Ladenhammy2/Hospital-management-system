<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Diagnosis;
use App\Models\DiagnosisCode;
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

/** B5.4 — diagnosis entry: ICD-coded or free-text rows on the open
 *  encounter, one active primary, withdraw-never-delete (D-7), and
 *  the C-7 notifiable flag stamped from the A5.5 catalogue. */
class DiagnosisEntryTest extends TestCase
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

    protected function code(User $user, array $over = []): DiagnosisCode
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return DiagnosisCode::factory()->create(array_merge(
            ['company_id' => $user->company_id], $over
        ));
    }

    protected function dxOn(Visit $visit, User $actor, array $over = []): Diagnosis
    {
        TenantContext::set($actor->company_id, $actor->branch_id);

        return Diagnosis::factory()->create(array_merge([
            'encounter_id' => $visit->currentEncounter()->id,
            'diagnosis_code_id' => $this->code($actor)->id,
            'entered_by' => $actor->id,
        ], $over));
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $dx = $this->dxOn($visit, $user);

        $this->actingAs($user)->get('/diagnosis-codes/search?q=fev')->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'x', 'type' => 'provisional',
        ])->assertForbidden();
        $this->actingAs($user)->put("/visits/{$visit->id}/consult/diagnoses/{$dx->id}", [
            'type' => 'primary',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses/{$dx->id}/withdraw")
            ->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.4']);
    }

    public function test_search_feed_scoped_active_and_matching(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $hit = $this->code($user, ['code' => 'R50.9', 'name' => 'Fever, unspecified']);
        $this->code($user, ['code' => 'R51', 'name' => 'Headache']);
        $this->code($user, ['code' => 'R52', 'name' => 'Feverish pain', 'active' => false]);

        $this->actingAs($user)->get('/diagnosis-codes/search?q=fev')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $hit->id)
            ->assertJsonPath('0.description', 'Fever, unspecified');

        // Inactive codes are never offered.
        $this->actingAs($user)->get('/diagnosis-codes/search?q=feverish')
            ->assertJsonCount(0);
    }

    public function test_search_feed_hides_facility_restricted_codes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Branch::factory()->create(['company_id' => $user->company_id]);
        $restricted = $this->code($user, ['code' => 'X99.9', 'name' => 'Restricted dx']);
        $restricted->facilities()->sync([$other->id]); // granted to another facility only

        $this->actingAs($user)->get('/diagnosis-codes/search?q=restricted')
            ->assertJsonCount(0);
    }

    public function test_store_records_coded_diagnosis_and_stamps_notifiable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['create']]);
        $visit = $this->consulting($user);
        $cholera = $this->code($user, ['code' => 'A00.9', 'name' => 'Cholera', 'notifiable' => true]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'diagnosis_code_id' => $cholera->id,
            'type' => 'primary',
            'notes' => 'rice-water stools',
        ])->assertRedirect();

        $dx = Diagnosis::sole();
        $this->assertSame($visit->currentEncounter()->id, $dx->encounter_id);
        $this->assertSame($cholera->id, $dx->diagnosis_code_id);
        $this->assertSame('primary', $dx->type);
        $this->assertTrue($dx->notifiable); // C-7 stamped at insert
        $this->assertSame($user->id, $dx->entered_by);
        $this->assertSame('active', $dx->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.4',
            'record_type' => Diagnosis::class,
        ]);
    }

    public function test_free_text_escape_when_no_code_fits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['create']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'Suspected food poisoning — local outbreak',
            'type' => 'provisional',
        ])->assertRedirect();

        $dx = Diagnosis::sole();
        $this->assertNull($dx->diagnosis_code_id);
        $this->assertSame('Suspected food poisoning — local outbreak', $dx->other_diagnosis);
        $this->assertFalse($dx->notifiable);
    }

    public function test_code_or_free_text_required_and_company_scoped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['create']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'type' => 'provisional',
        ])->assertSessionHasErrors(['other_diagnosis', 'diagnosis_code_id']);

        // Foreign-company code rejected by the scoped exists rule.
        // (makeUser shares the TEST company — build a separate one.)
        $foreignCompany = Company::factory()->create();
        $foreign = DiagnosisCode::factory()->create(['company_id' => $foreignCompany->id]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'diagnosis_code_id' => $foreign->id, 'type' => 'provisional',
        ])->assertSessionHasErrors('diagnosis_code_id');

        $this->assertSame(0, Diagnosis::count());
    }

    public function test_one_active_primary_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['create', 'edit']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'first', 'type' => 'primary',
        ]);
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'second', 'type' => 'primary',
        ])->assertSessionHasErrors('type');

        // Promoting a provisional while a primary lives is blocked too.
        $provisional = Diagnosis::first();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'third', 'type' => 'provisional',
        ]);
        $third = Diagnosis::where('other_diagnosis', 'third')->sole();
        $this->actingAs($user)->put("/visits/{$visit->id}/consult/diagnoses/{$third->id}", [
            'type' => 'primary',
        ])->assertSessionHasErrors('type');
    }

    public function test_retype_and_rank_notes_update(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['edit']]);
        $visit = $this->consulting($user);
        $dx = $this->dxOn($visit, $user, ['type' => 'provisional']);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/diagnoses/{$dx->id}", [
            'type' => 'differential', 'rank' => 2, 'notes' => 'still ruling out',
        ])->assertRedirect();

        $dx->refresh();
        $this->assertSame('differential', $dx->type);
        $this->assertSame(2, $dx->rank);
        $this->assertSame('still ruling out', $dx->notes);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.4',
            'record_type' => Diagnosis::class,
        ]);
    }

    public function test_withdraw_stamps_and_keeps_the_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['edit']]);
        $visit = $this->consulting($user);
        $dx = $this->dxOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses/{$dx->id}/withdraw", [
            'reason' => 'ruled out by labs',
        ])->assertRedirect();

        $dx->refresh();
        $this->assertSame('withdrawn', $dx->status);
        $this->assertSame($user->id, $dx->withdrawn_by);
        $this->assertNotNull($dx->withdrawn_at);
        $this->assertSame('ruled out by labs', $dx->withdrawn_reason);
        $this->assertNotNull($dx->id); // the row stays — D-7

        // Second withdraw is a no-op error.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses/{$dx->id}/withdraw")
            ->assertSessionHasErrors('type');
    }

    public function test_closed_encounter_freezes_the_list(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $dx = $this->dxOn($visit, $user);

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'other_diagnosis' => 'too late', 'type' => 'provisional',
        ])->assertSessionHasErrors('type');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses/{$dx->id}/withdraw")
            ->assertSessionHasErrors('type');
    }

    public function test_diagnosis_from_another_visit_404s(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['edit']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);
        $foreign = $this->dxOn($otherVisit, $user);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/diagnoses/{$foreign->id}", [
            'type' => 'primary',
        ])->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses/{$foreign->id}/withdraw")
            ->assertNotFound();
    }

    public function test_cross_branch_diagnosis_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.4' => ['edit']]);
        $other = $this->makeUser();

        $visit = $this->consulting($other);
        $dx = $this->dxOn($visit, $other);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/diagnoses/{$dx->id}", [
            'type' => 'primary',
        ])->assertNotFound();
    }

    public function test_chart_payload_carries_the_diagnosis_list(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.4' => ['create', 'edit']]);
        $visit = $this->consulting($user);
        $code = $this->code($user, ['code' => 'B54', 'name' => 'Unspecified malaria', 'notifiable' => true]);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/diagnoses", [
            'diagnosis_code_id' => $code->id, 'type' => 'primary',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.diagnoses', 1)
                ->where('encounter.diagnoses.0.type', 'primary')
                ->where('encounter.diagnoses.0.notifiable', true)
                ->where('encounter.diagnoses.0.label', 'B54 — Unspecified malaria'));
    }
}
