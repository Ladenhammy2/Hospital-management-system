<?php

namespace Tests\Feature\Patients;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Vaccination;
use App\Models\Vaccine;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B5.15 — vaccination records: the patient card. Doses append
 *  against the A5.13 catalogue; dose_no suggests the next slot;
 *  beyond-schedule doses flag catch-up; next_due_at snapshots from
 *  the vaccine interval. Corrections are void + re-record — posted
 *  doses are immutable (D-7). */
class VaccinationTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B5.15'): Role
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

    protected function patient(User $user): Patient
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);
    }

    protected function vaccine(User $user, array $overrides = []): Vaccine
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Vaccine::create(array_merge([
            'code' => 'tst-'.fake()->unique()->numberBetween(1, 9999),
            'name' => 'Test Vaccine',
            'doses_in_schedule' => 3,
            'min_interval_days' => 28,
            'active' => true,
        ], $overrides));
    }

    public function test_guest_is_redirected(): void
    {
        $patient = Patient::factory()->create();
        $this->get("/patients/{$patient->id}/vaccinations")->assertRedirect('/login');
    }

    public function test_endpoints_denied_without_caps(): void
    {
        $user = $this->makeUser();
        $patient = $this->patient($user);
        $v = $this->vaccine($user);

        $this->actingAs($user)->get("/patients/{$patient->id}/vaccinations")->assertForbidden();
        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1, 'administered_at' => '2026-01-01',
        ])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B5.15']);
        $this->assertSame(0, Vaccination::count());
    }

    public function test_card_renders_and_records_dose_with_next_due(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $patient = $this->patient($user);
        $v = $this->vaccine($user, ['min_interval_days' => 28]);

        $this->actingAs($user)->get("/patients/{$patient->id}/vaccinations")
            ->assertOk()->assertInertia(fn ($page) => $page->component('Patients/Vaccinations')->has('card'));

        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1,
            'administered_at' => '2026-01-10',
            'lot' => 'LOT-9', 'site' => 'left deltoid', 'vaccinator' => 'Nurse A',
        ])->assertRedirect();

        $dose = Vaccination::sole();
        $this->assertSame(1, $dose->dose_no);
        $this->assertSame('posted', $dose->status);
        $this->assertFalse($dose->catch_up);
        // next_due = administered + interval (D-8 snapshot)
        $this->assertSame('2026-02-07', $dose->next_due_at->toDateString());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B5.15', 'record_type' => Vaccination::class,
        ]);
    }

    public function test_dose_beyond_schedule_flags_catch_up(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create']);
        $patient = $this->patient($user);
        $v = $this->vaccine($user, ['doses_in_schedule' => 2]);

        // Two scheduled doses…
        foreach ([1, 2] as $n) {
            $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
                'vaccine_id' => $v->id, 'dose_no' => $n, 'administered_at' => '2026-01-01',
            ])->assertRedirect();
        }
        // …a third is catch-up.
        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 3, 'administered_at' => '2026-03-01',
        ])->assertRedirect();

        $this->assertTrue(Vaccination::where('dose_no', 3)->sole()->catch_up);
        // Course complete → no next_due on the schedule rows.
        $this->assertNull(Vaccination::where('dose_no', 2)->sole()->next_due_at);
    }

    public function test_duplicate_dose_no_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create']);
        $patient = $this->patient($user);
        $v = $this->vaccine($user);

        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1, 'administered_at' => '2026-01-01',
        ])->assertRedirect();

        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1, 'administered_at' => '2026-01-05',
        ])->assertSessionHasErrors(['dose_no']);

        $this->assertSame(1, Vaccination::count());
    }

    public function test_void_marks_row_with_reason_and_unlocks_dose_slot(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['create', 'void']);
        $patient = $this->patient($user);
        $v = $this->vaccine($user);

        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1, 'administered_at' => '2026-01-01',
        ])->assertRedirect();
        $dose = Vaccination::sole();

        // void without reason → refused
        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations/{$dose->id}/void", [
            'reason' => '',
        ])->assertSessionHasErrors(['reason']);

        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations/{$dose->id}/void", [
            'reason' => 'wrong vaccine recorded',
        ])->assertRedirect();

        $dose->refresh();
        $this->assertSame('voided', $dose->status);
        $this->assertSame('wrong vaccine recorded', $dose->void_reason);
        $this->assertSame($user->id, $dose->voided_by);

        // The voided slot is free again — correction is re-record, never edit.
        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => $v->id, 'dose_no' => 1, 'administered_at' => '2026-01-02',
        ])->assertRedirect();

        $this->assertSame(2, Vaccination::count());
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'void', 'page_key' => 'B5.15', 'record_type' => Vaccination::class,
        ]);
    }

    public function test_card_groups_rows_and_surfaces_due(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view']);
        $patient = $this->patient($user);
        $v = $this->vaccine($user, ['name' => 'Penta', 'doses_in_schedule' => 3, 'min_interval_days' => 14]);

        // A dose given long ago → next_due_at in the past → due row.
        Vaccination::create([
            'patient_id' => $patient->id, 'vaccine_id' => $v->id, 'dose_no' => 1,
            'administered_at' => now()->subDays(60), 'next_due_at' => now()->subDays(46),
            'status' => 'posted',
        ]);

        $this->actingAs($user)->get("/patients/{$patient->id}/vaccinations")
            ->assertOk()->assertInertia(fn ($page) => $page
                ->component('Patients/Vaccinations')
                ->has('due', 1)
                ->where('due.0.vaccine', 'Penta')
                ->where('due.0.dose_no', 2));
    }

    public function test_foreign_tenant_patient_is_invisible(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        TenantContext::set($user->company_id, $user->branch_id);

        $other = Company::factory()->create();
        $patient = Patient::factory()->create([
            'company_id' => $other->id,
            'branch_id' => Branch::factory()->create(['company_id' => $other->id])->id,
        ]);

        $this->actingAs($user)->get("/patients/{$patient->id}/vaccinations")->assertNotFound();
        $this->actingAs($user)->post("/patients/{$patient->id}/vaccinations", [
            'vaccine_id' => 1, 'dose_no' => 1, 'administered_at' => '2026-01-01',
        ])->assertNotFound();
    }

    public function test_master_page_serves_the_catalogue(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create'], 'A5.13');

        $this->actingAs($user)->get('/masters/vaccines')
            ->assertOk()->assertInertia(fn ($page) => $page->component('Masters/Vaccines'));

        $this->actingAs($user)->post('/masters/vaccines', [
            'code' => 'bcg', 'name' => 'BCG', 'doses_in_schedule' => 1,
            'min_interval_days' => 0, 'active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('vaccines', [
            'company_id' => $user->company_id, 'code' => 'bcg', 'doses_in_schedule' => 1,
        ]);
    }
}
