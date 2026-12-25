<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ConsultationFeeSchedule;
use App\Models\DoctorProfile;
use App\Models\Patient;
use App\Models\PatientCategory;
use App\Models\PatientSponsor;
use App\Models\Payment;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Sponsor;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A9.5 consultation fee schedules + A9.6 payment-method settings +
 *  A9.17/19/20 coverage extension (co-pay % + category whitelist on
 *  patient_sponsors). */
class CoverageAndFeesTest extends TestCase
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
        $user->refresh();

        return $role;
    }

    // ---------------- A9.6 payment-method settings ----------------

    public function test_payment_method_settings_page_is_gated(): void
    {
        $this->get('/settings/payment-methods')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/payment-methods')->assertForbidden();

        $this->grant($user, ['A9.6' => ['view']]);
        $this->actingAs($user)
            ->get('/settings/payment-methods')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/PaymentMethods'));
    }

    public function test_method_update_persists_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.6' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)
            ->put('/settings/payment-methods/cash', [
                'label' => 'Cash till', 'enabled' => true, 'requires_reference' => false,
            ])->assertRedirect();

        $config = Payment::methodConfig($user->company_id);
        $this->assertEquals('Cash till', $config['cash']['label']);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'A9.6',
        ]);
    }

    public function test_disabled_method_drops_out_of_options(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.6' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)
            ->put('/settings/payment-methods/card', [
                'label' => 'Card', 'enabled' => false, 'requires_reference' => true,
            ])->assertRedirect();

        $enabled = Payment::enabledMethods($user->company_id);
        $this->assertContains('cash', $enabled);
        $this->assertNotContains('card', $enabled);
    }

    public function test_last_enabled_method_cannot_be_switched_off(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.6' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        foreach (['mobile', 'card', 'bank'] as $m) {
            $this->actingAs($user)
                ->put('/settings/payment-methods/'.$m, [
                    'label' => ucfirst($m), 'enabled' => false, 'requires_reference' => false,
                ])->assertRedirect();
        }

        $this->actingAs($user)
            ->put('/settings/payment-methods/cash', [
                'label' => 'Cash', 'enabled' => false, 'requires_reference' => false,
            ])->assertSessionHasErrors('enabled');

        $this->assertContains('cash', Payment::enabledMethods($user->company_id));
    }

    // ---------------- A9.17/19/20 coverage extension ----------------

    public function test_copay_falls_back_to_sponsor_default(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $sponsor = Sponsor::factory()->create(['company_id' => $user->company_id, 'copay_pct' => 20]);
        $link = PatientSponsor::factory()->create([
            'company_id' => $user->company_id, 'sponsor_id' => $sponsor->id,
        ]);

        $this->assertEquals(20.0, $link->copayPct());

        $link->forceFill(['copay_pct' => 10])->save();
        $this->assertEquals(10.0, $link->fresh()->copayPct());
    }

    public function test_covers_category_whitelist(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $link = PatientSponsor::factory()->create(['company_id' => $user->company_id]);

        // NULL whitelist = the plan pays for everything.
        $this->assertTrue($link->coversCategory(999));

        $link->forceFill(['covers_categories' => [3, 7]])->save();
        $link->refresh();
        $this->assertTrue($link->coversCategory(7));
        $this->assertFalse($link->coversCategory(4));
    }

    // ---------------- A9.5 fee schedules ----------------

    public function test_fee_schedule_page_is_gated_and_crud_is_audited(): void
    {
        $this->get('/billing/fee-schedules')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/billing/fee-schedules')->assertForbidden();

        $this->grant($user, ['A9.5' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)
            ->get('/billing/fee-schedules')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Billing/FeeSchedules'));

        $doctor = DoctorProfile::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)
            ->post('/billing/fee-schedules', [
                'doctor_profile_id' => $doctor->id, 'fee' => 5000,
            ])->assertRedirect();

        $this->assertDatabaseHas('consultation_fee_schedules', [
            'doctor_profile_id' => $doctor->id, 'fee' => 5000,
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'A9.5',
        ]);
    }

    public function test_duplicate_dimensions_are_rejected(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A9.5' => ['view', 'create']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $doctor = DoctorProfile::factory()->create(['company_id' => $user->company_id]);
        ConsultationFeeSchedule::create(['doctor_profile_id' => $doctor->id, 'fee' => 100]);

        $this->actingAs($user)
            ->post('/billing/fee-schedules', [
                'doctor_profile_id' => $doctor->id, 'fee' => 200,
            ])->assertSessionHasErrors('doctor_profile_id');
    }

    public function test_resolve_picks_the_most_specific_active_row(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $doctor = DoctorProfile::factory()->create(['company_id' => $user->company_id]);
        $cat = PatientCategory::factory()->create(['company_id' => $user->company_id]);

        ConsultationFeeSchedule::create([
            'doctor_profile_id' => $doctor->id, 'fee' => 1000,
        ]); // wildcard row
        ConsultationFeeSchedule::create([
            'doctor_profile_id' => $doctor->id, 'visit_type' => 'appointment',
            'patient_category_id' => $cat->id, 'fee' => 2500,
        ]);
        ConsultationFeeSchedule::create([
            'doctor_profile_id' => $doctor->id, 'visit_type' => 'appointment',
            'patient_category_id' => $cat->id, 'fee' => 3000, 'active' => false,
        ]); // inactive — never wins (also: same dims, deleted or not)

        $this->assertEquals(
            2500.0,
            ConsultationFeeSchedule::resolve($doctor, null, 'appointment', $cat->id)
        );
        // Dims that don't match the specific row fall through to the wildcard.
        $this->assertEquals(
            1000.0,
            ConsultationFeeSchedule::resolve($doctor, null, 'emergency', null)
        );
        // Nothing matching → null (caller falls back to the flat fee).
        $other = DoctorProfile::factory()->create(['company_id' => $user->company_id]);
        $this->assertNull(ConsultationFeeSchedule::resolve($other, null, 'appointment', null));
    }
}
