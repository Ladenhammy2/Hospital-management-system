<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ConsultationNote;
use App\Models\ConsultationNoteAddendum;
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

/** B5.3 — SOAP notes on the encounter: draft → sign → final, with
 *  C-5 immutability (corrections are addenda) and record ownership
 *  (a draft is editable/signable only by its author). */
class ConsultationNotesTest extends TestCase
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

    /** Visit in_consultation with a live open encounter. */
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

    protected function draftOn(Visit $visit, User $author, array $over = []): ConsultationNote
    {
        TenantContext::set($author->company_id, $author->branch_id);

        return ConsultationNote::factory()->create(array_merge([
            'encounter_id' => $visit->currentEncounter()->id,
            'author_id' => $author->id,
            'chief_complaint' => 'abdominal pain',
        ], $over));
    }

    public function test_endpoints_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes", [
            'chief_complaint' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'x',
        ])->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign")
            ->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/addenda", [
            'note' => 'x',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.3']);
    }

    public function test_draft_saved_on_open_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['create']]);
        $visit = $this->consulting($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes", [
            'chief_complaint' => 'abdominal pain ×2 days',
            'examination' => 'guarding, RIF tenderness',
            'assessment' => '?appendicitis',
            'plan' => 'labs, review',
        ])->assertRedirect();

        $note = ConsultationNote::sole();
        $this->assertSame($visit->currentEncounter()->id, $note->encounter_id);
        $this->assertSame($user->id, $note->author_id);
        $this->assertSame('draft', $note->status);
        $this->assertSame('abdominal pain ×2 days', $note->chief_complaint);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.3',
            'record_type' => ConsultationNote::class,
        ]);
    }

    public function test_note_needs_an_open_encounter(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        // Checked in but consultation never started — no encounter.
        $visit = app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes", [
            'chief_complaint' => 'x',
        ])->assertSessionHasErrors('chief_complaint');

        $this->assertSame(0, ConsultationNote::count());
    }

    public function test_author_can_update_draft(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'abdominal pain ×3 days',
            'plan' => 'admit for observation',
        ])->assertRedirect();

        $this->assertSame('abdominal pain ×3 days', $note->fresh()->chief_complaint);
        $this->assertSame('admit for observation', $note->fresh()->plan);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.3',
            'record_type' => ConsultationNote::class,
        ]);
    }

    public function test_draft_is_locked_to_other_users(): void
    {
        $author = $this->makeUser();
        $other = $this->makeUser();
        // Same company+branch so tenant scopes pass — ownership is the gate.
        $other->forceFill(['company_id' => $author->company_id, 'branch_id' => $author->branch_id])->save();
        $this->grant($other, ['B5.3' => ['edit']]);

        $visit = $this->consulting($author);
        $note = $this->draftOn($visit, $author);

        $this->actingAs($other)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'tampered',
        ])->assertSessionHasErrors('chief_complaint');

        $this->assertSame('abdominal pain', $note->fresh()->chief_complaint);
    }

    public function test_sign_finalises_and_stamps(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign")
            ->assertRedirect();

        $note->refresh();
        $this->assertSame('final', $note->status);
        $this->assertSame($user->id, $note->signed_by);
        $this->assertNotNull($note->signed_at);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'B5.3',
            'record_type' => ConsultationNote::class,
        ]);
    }

    public function test_signed_note_is_immutable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign");

        // C-5 — no editing, no re-signing.
        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'rewrite history',
        ])->assertSessionHasErrors('chief_complaint');
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign")
            ->assertSessionHasErrors('chief_complaint');

        $this->assertSame('abdominal pain', $note->fresh()->chief_complaint);
    }

    public function test_addendum_attaches_to_final_note_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit', 'create']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        // Draft — no addenda yet.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/addenda", [
            'note' => 'too early',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, ConsultationNoteAddendum::count());

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign");
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/addenda", [
            'note' => 'Cr survey back — WCC normal, downgraded suspicion.',
        ])->assertRedirect();

        $a = ConsultationNoteAddendum::sole();
        $this->assertSame($note->id, $a->consultation_note_id);
        $this->assertSame($user->id, $a->author_id);
        $this->assertSame('final', $note->fresh()->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.3',
            'record_type' => ConsultationNoteAddendum::class,
        ]);
    }

    public function test_sign_allowed_after_encounter_closes_but_edit_not(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $visit->currentEncounter()->update(['ended_at' => now()]);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'late rewrite',
        ])->assertSessionHasErrors('chief_complaint');

        // Late sign-off still works — the signature stamps when.
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign")
            ->assertRedirect();
        $this->assertSame('final', $note->fresh()->status);
    }

    public function test_note_from_another_visit_404s(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit', 'create']]);
        $visit = $this->consulting($user);
        $otherVisit = $this->consulting($user);
        $foreignNote = $this->draftOn($otherVisit, $user);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$foreignNote->id}", [
            'chief_complaint' => 'x',
        ])->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$foreignNote->id}/sign")
            ->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$foreignNote->id}/addenda", [
            'note' => 'x',
        ])->assertNotFound();
    }

    public function test_cross_branch_note_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.3' => ['edit']]);
        $other = $this->makeUser();

        $visit = $this->consulting($other);
        $note = $this->draftOn($visit, $other);

        $this->actingAs($user)->put("/visits/{$visit->id}/consult/notes/{$note->id}", [
            'chief_complaint' => 'x',
        ])->assertNotFound();
    }

    public function test_chart_payload_carries_notes_with_addenda(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view'], 'B5.3' => ['edit', 'create']]);
        $visit = $this->consulting($user);
        $note = $this->draftOn($visit, $user);

        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/sign");
        $this->actingAs($user)->post("/visits/{$visit->id}/consult/notes/{$note->id}/addenda", [
            'note' => 'clarified the plan',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->has('encounter.notes', 1)
                ->where('encounter.notes.0.status', 'final')
                ->where('encounter.notes.0.signed_by', $user->name)
                ->has('encounter.notes.0.addenda', 1)
                ->where('encounter.notes.0.addenda.0.note', 'clarified the plan'));
    }
}
