<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\NursingNote;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.3 — nursing notes: the append-only narrative on an open
 *  visit. Timestamped + authored entries; the only write path is
 *  add — no update/delete routes exist, corrections are new notes
 *  (D-7); every add audits under B4.3. */
class NursingNotesTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B4.3'): Role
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

    protected function openVisit(User $user): Visit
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
        $this->get("/visits/{$visit->id}/notes")->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->openVisit($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/notes")->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'observation', 'note' => 'x',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.3']);
        $this->assertSame(0, NursingNote::count());
    }

    public function test_view_only_reads_but_cannot_add(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/notes")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/NursingNotes')
                ->has('categories')
                ->where('visit.is_open', true)
                ->where('patient.mrn', $visit->patient->mrn));

        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'observation', 'note' => 'x',
        ])->assertForbidden();
    }

    public function test_note_is_added_with_author_category_and_audit(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'patient_statement',
            'note' => 'Says the cough keeps him up at night',
        ])->assertRedirect();

        $note = NursingNote::sole();
        $this->assertSame($visit->id, $note->visit_id);
        $this->assertSame($user->id, $note->author_id);
        $this->assertSame('patient_statement', $note->category);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B4.3',
            'record_type' => NursingNote::class,
        ]);
    }

    public function test_note_is_required_and_categorised(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'observation', 'note' => '',
        ])->assertSessionHasErrors(['note']);

        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'diagnosis', 'note' => 'x',
        ])->assertSessionHasErrors(['category']);

        $this->assertSame(0, NursingNote::count());
    }

    public function test_closed_visit_takes_no_more_notes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        app(VisitService::class)->transition($visit, 'cancelled', $user, 'left');

        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'observation', 'note' => 'too late',
        ])->assertSessionHasErrors(['visit']);

        $this->assertSame(0, NursingNote::count());
    }

    public function test_notes_timeline_renders_newest_first(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        TenantContext::set($user->company_id, $user->branch_id);
        NursingNote::factory()->create([
            'visit_id' => $visit->id, 'author_id' => $user->id,
            'category' => 'observation', 'note' => 'first',
        ]);
        NursingNote::factory()->create([
            'visit_id' => $visit->id, 'author_id' => $user->id,
            'category' => 'intervention', 'note' => 'second',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/notes")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('notes', 2)
                ->where('notes.0.note', 'second')
                ->where('notes.0.category', 'intervention')
                ->where('notes.1.note', 'first'));
    }

    public function test_cross_branch_visit_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        TenantContext::set($user->company_id, $user->branch_id);

        $otherCompany = Company::factory()->create();
        $visit = Visit::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/notes")->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/notes", [
            'category' => 'observation', 'note' => 'x',
        ])->assertNotFound();
    }
}
