<?php

namespace Tests\Feature\HR;

use App\Models\AttendanceRecord;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\GlAccount;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Staff;
use App\Models\StaffSalaryProfile;
use App\Models\User;
use App\Services\PayrollService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** B13.4 — Payroll: computation from profiles + verified attendance,
 *  statutory math, the draft → calculated → approved → paid lifecycle,
 *  Z-4 / F-7 / F-1 enforcement and the B12 GL vouchers. */
class PayrollTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);
        app(\App\Services\GlService::class)->seedCompanyCoa($company->id);

        return $user;
    }

    protected function grant(User $user, array $caps = ['view']): void
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B13.4'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();
    }

    protected function peer(User $user, array $caps): User
    {
        $u = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $u->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($u, $caps);

        return $u;
    }

    protected function profile(Staff $staff, array $overrides = []): StaffSalaryProfile
    {
        return StaffSalaryProfile::create(array_merge([
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'salary_type' => 'monthly',
            'base_salary' => 50000,
            'fixed_allowances' => [['name' => 'House', 'amount' => 5000], ['name' => 'Transport', 'amount' => 2000]],
            'fixed_deductions' => [],
            'active' => true,
        ], $overrides));
    }

    /** 20 verified present days (480m each), 1 absent, 1 leave, 120m OT. */
    protected function attendance(Staff $staff, string $month = '2027-03'): void
    {
        for ($d = 1; $d <= 20; $d++) {
            AttendanceRecord::create([
                'staff_id' => $staff->id, 'attendance_date' => sprintf('%s-%02d', $month, $d),
                'status' => 'present', 'worked_minutes' => 480,
                'overtime_minutes' => $d === 1 ? 120 : 0,
                'verification_status' => 'verified',
            ]);
        }
        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => "$month-21",
            'status' => 'absent', 'verification_status' => 'verified']);
        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => "$month-22",
            'status' => 'on_leave', 'verification_status' => 'verified']);
        // Pending row — must be invisible to payroll.
        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => "$month-23",
            'status' => 'absent', 'verification_status' => 'pending']);
    }

    public function test_guest_and_no_caps_denied(): void
    {
        $this->get('/hr/payroll')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03'])->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B13.4']);
    }

    public function test_prepare_calculates_payslips_from_profiles_and_attendance(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($staff);
        $this->attendance($staff);

        $response = $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        $response->assertRedirect(route('hr.payroll.show', $run));

        $this->assertStringStartsWith('PAY-', $run->run_number);
        $this->assertSame('calculated', $run->status);
        $this->assertSame(1, $run->staff_count);

        $slip = Payslip::firstOrFail();
        $this->assertStringStartsWith('PSLIP-', $slip->payslip_number);
        $this->assertSame('50000.00', $slip->base_salary);
        $this->assertSame('7000.00', $slip->allowances_total);
        $this->assertSame('2.00', $slip->overtime_hours);
        // OT = 2h × (50000/208) × 1.5
        $this->assertSame('721.15', $slip->overtime_pay);
        $this->assertSame('57721.15', $slip->gross_pay);
        $this->assertSame('3463.27', $slip->nssf);                 // 6% of gross
        $this->assertSame('1587.33', $slip->nhif);                 // 2.75% of gross
        $this->assertSame('865.82', $slip->housing_levy);          // 1.5%
        $this->assertSame('54257.88', $slip->taxable_pay);         // gross − NSSF
        $this->assertSame('8660.71', $slip->paye);                 // bands − relief
        $this->assertSame('1923.08', $slip->absence_deduction);    // 50000/26 × 1
        $this->assertSame('16500.21', $slip->deductions_total);
        $this->assertSame('41220.94', $slip->net_pay);
        $this->assertSame('20.0', $slip->days_worked);
        $this->assertSame('1.0', $slip->days_absent);
        $this->assertSame('1.0', $slip->days_leave);
    }

    public function test_duplicate_month_and_no_payable_staff_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        // Nobody has a salary profile → refuse.
        Staff::factory()->create(['company_id' => $user->company_id]);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03'])
            ->assertSessionHasErrors('staff');
        $this->assertSame(0, PayrollRun::count());

        // With a profile → creates; second month attempt → refused.
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($staff);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03'])
            ->assertSessionHasErrors('period_month');
        $this->assertSame(1, PayrollRun::count());
    }

    public function test_z4_preparer_cannot_approve_but_approver_posts_balanced_je(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create', 'edit', 'approve']);
        $approver = $this->peer($preparer, ['view', 'approve']);

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id]);
        $this->profile($staff);
        $this->attendance($staff);

        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        // Z-4: preparer refused even WITH the approve cap.
        $this->actingAs($preparer)->post("/hr/payroll/{$run->id}/approve")
            ->assertSessionHasErrors('run');
        $this->assertSame('calculated', $run->fresh()->status);

        // Approver posts the accrual voucher.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve")
            ->assertSessionHas('success');

        $run->refresh();
        $this->assertSame('approved', $run->status);
        $this->assertNotNull($run->journal_entry_id);
        $this->assertNotNull($run->fiscal_period_id);
        $this->assertSame('approved', $run->payslips->first()->status);

        $je = $run->journalEntry;
        $this->assertSame('posted', $je->status);
        $this->assertSame('2027-03-31', $je->entry_date->toDateString());
        $this->assertSame(PayrollRun::class, $je->source_type);
        $this->assertSame($run->id, $je->source_id);

        $dr5400 = $je->lines->firstWhere('debit', '>', 0);
        $this->assertEqualsWithDelta(55798.07, (float) $dr5400->debit, 0.001); // gross − absence
        $cr2300 = $je->lines->firstWhere('gl_account_id', GlAccount::where('code', '2300')->first()->id);
        $this->assertEqualsWithDelta(14577.13, (float) $cr2300->credit, 0.001); // PAYE+NSSF+SHIF+levy
        $cr2400 = $je->lines->firstWhere('gl_account_id', GlAccount::where('code', '2400')->first()->id);
        $this->assertEqualsWithDelta(41220.94, (float) $cr2400->credit, 0.001); // net accrued
        $this->assertEqualsWithDelta(
            (float) $je->lines->sum('debit'), (float) $je->lines->sum('credit'), 0.001);

        // Sealed: recalculate now refused (F-1) — and this approver lacks
        // the edit cap anyway (denied at the middleware).
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/recalculate")
            ->assertForbidden();
        // Even a user WITH the edit cap can't recalculate a sealed run.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($preparer)->post("/hr/payroll/{$run->id}/recalculate")
            ->assertSessionHasErrors('run');
    }

    public function test_mark_paid_posts_settlement_je_and_seals_slips(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['view', 'approve']);
        $payer = $this->peer($preparer, ['view', 'approve']);

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id]);
        $this->profile($staff);
        $this->attendance($staff);
        $bank = BankAccount::create([
            'company_id' => $preparer->company_id, 'code' => 'BANK-T1',
            'name' => 'Test Operating', 'bank_name' => 'KCB', 'account_number' => '111222333',
            'gl_account_id' => GlAccount::where('company_id', $preparer->company_id)->where('code', '1110')->first()->id,
            'active' => true,
        ]);

        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($payer)->post("/hr/payroll/{$run->id}/pay", ['bank_account_id' => $bank->id])
            ->assertSessionHas('success');

        $run->refresh();
        $this->assertSame('paid', $run->status);
        $this->assertSame('paid', $run->payslips->first()->status);
        $payJe = $run->paymentJournalEntry;
        $this->assertNotNull($payJe);
        $this->assertEqualsWithDelta(41220.94, (float) $payJe->lines->sum('debit'), 0.01);
        // Credits the bank account's GL.
        $crLine = $payJe->lines->firstWhere('credit', '>', 0);
        $this->assertSame($bank->gl_account_id ?? GlAccount::where('code', '1110')->first()->id, $crLine->gl_account_id);
    }

    public function test_f7_closed_period_refuses_approval(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['view', 'approve']);

        FiscalPeriod::create([
            'company_id' => $preparer->company_id, 'code' => 'FY2027',
            'name' => 'FY 2027', 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31',
            'status' => 'closed',
        ]);

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id]);
        $this->profile($staff);
        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve")
            ->assertSessionHasErrors('entry_date');
        $this->assertSame('calculated', $run->fresh()->status);
        $this->assertNull($run->journal_entry_id);
    }

    public function test_cancel_only_unsealed_with_reason(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'void', 'approve']);
        $approver = $this->peer($user, ['approve']);

        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($staff);

        // Reason required.
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        $this->actingAs($user)->post("/hr/payroll/{$run->id}/cancel", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->post("/hr/payroll/{$run->id}/cancel", ['reason' => 'Wrong month'])
            ->assertRedirect(route('hr.payroll.index'));
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertSame(0, Payslip::count()); // draft slips removed

        // A cancelled month can be re-run; an approved run can't cancel.
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run2 = PayrollRun::where('status', 'calculated')->firstOrFail();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run2->id}/approve");
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->post("/hr/payroll/{$run2->id}/cancel", ['reason' => 'nope'])
            ->assertSessionHasErrors('run');
    }

    public function test_hourly_staff_paid_by_verified_minutes_no_absence(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($staff, [
            'salary_type' => 'hourly', 'base_salary' => 0, 'hourly_rate' => 300,
            'fixed_allowances' => [],
        ]);
        $this->attendance($staff); // 20 × 480m = 9600m = 160h

        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $slip = Payslip::firstOrFail();
        $this->assertSame('48000.00', $slip->base_salary);       // 160h × 300
        $this->assertSame('0.00', $slip->absence_deduction);     // hourly: no double-count
        // OT = 2h × 300 × 1.5 = 900
        $this->assertSame('900.00', $slip->overtime_pay);
        $this->assertSame('48900.00', $slip->gross_pay);
    }

    public function test_staff_without_profile_skipped_with_warning(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $with = Staff::factory()->create(['company_id' => $user->company_id]);
        $without = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($with);

        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $this->assertSame(1, PayrollRun::firstOrFail()->staff_count);
        $this->assertSame($with->id, Payslip::firstOrFail()->staff_id);
    }

    public function test_bank_export_streams_account_rows_and_audits(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['approve']);
        $exporter = $this->peer($preparer, ['export']);
        $noExport = $this->peer($preparer, ['view']);

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id]);
        $this->profile($staff, ['bank_name' => 'KCB', 'bank_account_no' => '9988776655']);

        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        // Not yet approved → export refused by service.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($exporter)->get("/hr/payroll/{$run->id}/bank-export")
            ->assertSessionHasErrors('run');

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");

        // Export cap still enforced.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($noExport)->get("/hr/payroll/{$run->id}/bank-export")->assertForbidden();

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $response = $this->actingAs($exporter)->get("/hr/payroll/{$run->id}/bank-export");
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('9988776655', $csv); // P-6: explicit server-side read
        $this->assertStringContainsString($run->run_number, $csv);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B13.4']);
    }

    public function test_payslip_self_view_only_for_owning_employee(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['approve']);

        $owner = $this->peer($preparer, []);   // employee, no HR caps
        $other = $this->peer($preparer, []);   // different employee

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id, 'user_id' => $owner->id]);
        $this->profile($staff);

        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");
        $slip = Payslip::firstOrFail();

        // Other employee → 403 + denied audit.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($other)->get("/hr/payroll/payslips/{$slip->id}")->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B13.4']);

        $svc = app(PayrollService::class);
        $this->assertTrue($svc->visibleToEmployee($slip, $owner));
        $this->assertFalse($svc->visibleToEmployee($slip, $other));
    }

    public function test_foreign_run_is_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $this->profile($staff);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        $stranger = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $otherCo = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $stranger->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($stranger, ['view', 'approve']);
        TenantContext::set($otherCo->id, $otherBranch->id);

        $this->actingAs($stranger)->post("/hr/payroll/{$run->id}/approve")->assertNotFound();
        $this->actingAs($stranger)->get("/hr/payroll/{$run->id}/bank-export")->assertNotFound();
    }

    public function test_pages_render_and_print_counts_copies(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['approve']);
        $viewer = $this->peer($preparer, ['view']);

        $staff = Staff::factory()->create(['company_id' => $preparer->company_id]);
        $this->profile($staff);
        $this->attendance($staff);
        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");
        $slip = Payslip::firstOrFail();

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($viewer)->get('/hr/payroll')->assertOk();
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($viewer)->get("/hr/payroll/{$run->id}")->assertOk();
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($viewer)->get("/hr/payroll/payslips/{$slip->id}")->assertOk();

        // First print → original; second → COPY watermark state.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($viewer)->get("/hr/payroll/payslips/{$slip->id}/print")->assertOk();
        $this->assertSame(1, $slip->fresh()->printed_count);
        $this->assertFalse($slip->fresh()->isCopy());
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($viewer)->get("/hr/payroll/payslips/{$slip->id}/print")->assertOk();
        $this->assertTrue($slip->fresh()->isCopy());
    }

    public function test_my_payslips_shows_only_own_approved(): void
    {
        $preparer = $this->makeUser();
        $this->grant($preparer, ['view', 'create']);
        $approver = $this->peer($preparer, ['approve']);

        $employee = $this->peer($preparer, []);
        $staff = Staff::factory()->create(['company_id' => $preparer->company_id, 'user_id' => $employee->id]);
        $this->profile($staff);

        $this->actingAs($preparer)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        // Before approval the employee sees nothing.
        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $res = $this->actingAs($employee)->get('/hr/my-payslips')->assertOk();
        $this->assertCount(0, $res->original->getData()['page']['props']['payslips']['data'] ?? []);

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");

        TenantContext::set($preparer->company_id, $preparer->branch_id);
        $res = $this->actingAs($employee)->get('/hr/my-payslips')->assertOk();
        $slips = $res->original->getData()['page']['props']['payslips']['data'];
        $this->assertCount(1, $slips);
        $this->assertSame($staff->id, Payslip::find($slips[0]['id'])->staff_id);
    }

    public function test_profile_save_encrypts_and_keeps_blank_secrets(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['edit']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->put("/hr/payroll/profiles/{$staff->id}", [
            'salary_type' => 'monthly', 'base_salary' => 80000,
            'bank_account_no' => '1234567890', 'tax_pin' => 'A009988776',
        ])->assertSessionHas('success');

        $profile = StaffSalaryProfile::firstOrFail();
        $raw = $profile->getRawOriginal('bank_account_no');
        $this->assertStringNotContainsString('1234567890', $raw);  // encrypted at rest
        $this->assertSame('1234567890', $profile->bank_account_no); // decrypts on read

        // Blank secrets keep the stored ciphertext.
        $this->actingAs($user)->put("/hr/payroll/profiles/{$staff->id}", [
            'salary_type' => 'monthly', 'base_salary' => 90000,
            'bank_account_no' => '', 'tax_pin' => '',
        ])->assertSessionHas('success');
        $this->assertSame('1234567890', $profile->fresh()->bank_account_no);
        $this->assertSame('90000.00', (string) $profile->fresh()->base_salary);
    }
}
