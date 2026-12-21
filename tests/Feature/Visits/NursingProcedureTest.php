<?php

namespace Tests\Feature\Visits;

use App\Models\Branch;
use App\Models\Company;
use App\Models\NursingProcedure;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B4.4 — the treatment-room register: injections (drug/dose/route/
 *  site), dressings (site + detail) and small procedures on an open
 *  visit. Per-kind completeness enforced server-side; append-only
 *  clinical data (no update/delete path); audited under B4.4. */
class NursingProcedureTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B4.4'): Role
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
        $this->get("/visits/{$visit->id}/procedures")->assertRedirect('/login');
    }

    public function test_every_endpoint_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $visit = $this->openVisit($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/procedures")->assertForbidden();
        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'dressing', 'site' => 'left forearm',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B4.4']);
        $this->assertSame(0, NursingProcedure::count());
    }

    public function test_page_renders_register(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->get("/visits/{$visit->id}/procedures")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Visits/Procedures')
                ->has('kinds', 3)
                ->has('routes')
                ->where('visit.is_open', true));
    }

    public function test_injection_records_drug_dose_route_site(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'injection',
            'drug' => 'Ceftriaxone', 'dose' => '1g',
            'route' => 'IM', 'site' => 'left deltoid',
            'outcome' => 'tolerated well',
        ])->assertRedirect();

        $p = NursingProcedure::sole();
        $this->assertSame('injection', $p->kind);
        $this->assertSame('Ceftriaxone', $p->drug);
        $this->assertSame('1g', $p->dose);
        $this->assertSame('IM', $p->route);
        $this->assertSame('left deltoid', $p->site);
        $this->assertSame($user->id, $p->done_by);
        $this->assertSame('Ceftriaxone 1g IM — left deltoid', $p->summary());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B4.4',
            'record_type' => NursingProcedure::class,
        ]);
    }

    public function test_injection_requires_drug_and_dose(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'injection', 'drug' => 'Ceftriaxone',
        ])->assertSessionHasErrors(['kind']); // "Injection needs dose."

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'injection', 'dose' => '1g',
        ])->assertSessionHasErrors(['kind']);

        $this->assertSame(0, NursingProcedure::count());
    }

    public function test_dressing_requires_site(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'dressing', 'description' => 'sterile gauze',
        ])->assertSessionHasErrors(['kind']);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'dressing', 'site' => 'right forearm',
            'description' => 'sterile gauze + antiseptic, wound ~3cm',
        ])->assertRedirect();

        $p = NursingProcedure::sole();
        $this->assertSame('Dressing — right forearm', $p->summary());
        $this->assertNull($p->drug); // foreign-kind fields stay empty
    }

    public function test_procedure_requires_name(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'procedure', 'description' => 'nebulized',
        ])->assertSessionHasErrors(['kind']);

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'procedure', 'procedure_name' => 'Nebulization',
            'description' => 'salbutamol 2.5mg',
        ])->assertRedirect();

        $this->assertSame('Nebulization', NursingProcedure::sole()->summary());
    }

    public function test_closed_visit_takes_no_procedures(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $visit = $this->openVisit($user);

        app(VisitService::class)->transition($visit, 'cancelled', $user, 'left');

        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'dressing', 'site' => 'left forearm',
        ])->assertSessionHasErrors(['visit']);

        $this->assertSame(0, NursingProcedure::count());
    }

    public function test_register_renders_newest_first(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $visit = $this->openVisit($user);

        TenantContext::set($user->company_id, $user->branch_id);
        NursingProcedure::factory()->create([
            'visit_id' => $visit->id, 'done_by' => $user->id,
            'kind' => 'dressing', 'site' => 'left forearm',
        ]);
        NursingProcedure::factory()->create([
            'visit_id' => $visit->id, 'done_by' => $user->id,
            'kind' => 'procedure', 'procedure_name' => 'ECG',
        ]);

        $this->actingAs($user)->get("/visits/{$visit->id}/procedures")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('entries', 2)
                ->where('entries.0.summary', 'ECG')
                ->where('entries.1.summary', 'Dressing — left forearm'));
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

        $this->actingAs($user)->get("/visits/{$visit->id}/procedures")->assertNotFound();
        $this->actingAs($user)->post("/visits/{$visit->id}/procedures", [
            'kind' => 'dressing', 'site' => 'x',
        ])->assertNotFound();
    }
}
