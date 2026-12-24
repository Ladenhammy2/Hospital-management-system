<?php

namespace Tests\Feature\HR;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\DutyRoster;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ShiftDefinition;
use App\Models\Staff;
use App\Models\StaffSalaryProfile;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Step 9 — cross-slice edge coverage: tenant binding on nested
 *  resources, format guards, self-service escalation paths, and
 *  recalculation picking up newly-verified attendance. */
class HrEdgeCasesTest extends TestCase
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

    protected function grant(User $user, string $pageKey, array $caps = ['view']): void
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
    }

    protected function stranger(User $user, string $pageKey, array $caps): User
    {
        $otherCo = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $u = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $u->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($u, $pageKey, $caps);
        TenantContext::set($otherCo->id, $otherBranch->id);

        return $u;
    }

    // ---------------- B13.3 Roster edges ----------------

    public function test_roster_rejects_malformed_month(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.3', ['view', 'create']);
        $dept = Department::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id, 'period_month' => '2027-13',
        ])->assertSessionHasErrors('period_month');
        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id, 'period_month' => 'bad',
        ])->assertSessionHasErrors('period_month');
        $this->assertSame(0, DutyRoster::count());
    }

    public function test_roster_export_is_tenant_bound(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.3', ['view', 'create', 'export']);
        $roster = DutyRoster::create([
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
            'period_month' => '2027-05', 'title' => 'R', 'status' => 'draft',
        ]);

        $stranger = $this->stranger($user, 'B13.3', ['export']);
        $this->actingAs($stranger)->get("/hr/roster/{$roster->id}/export")->assertNotFound();
    }

    // ---------------- B13.2 Leave edges ----------------

    public function test_leave_document_streamed_for_tenant_and_404_foreign(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, 'B13.2', ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $type = LeaveType::factory()->create(['company_id' => $user->company_id, 'requires_document' => true]);

        $this->actingAs($user)->post('/hr/leaves', [
            'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'starts_at' => '2027-04-01', 'ends_at' => '2027-04-02', 'reason' => 'x',
            'document' => UploadedFile::fake()->create('note.pdf', 64, 'application/pdf'),
        ]);
        $leave = LeaveRequest::firstOrFail();
        $this->assertNotNull($leave->attachment_path);

        // Same-tenant HR viewer may stream it.
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->get("/hr/leaves/{$leave->id}/document")->assertOk();

        // Foreign tenant binds nothing → 404 even with the cap.
        $stranger = $this->stranger($user, 'B13.2', ['view']);
        $this->actingAs($stranger)->get("/hr/leaves/{$leave->id}/document")->assertNotFound();
    }

    public function test_leave_cancel_refuses_rejected_requests(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.2', ['view', 'create', 'void']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        $type = LeaveType::factory()->create(['company_id' => $user->company_id, 'requires_approval' => false]);

        $leave = LeaveRequest::create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'starts_at' => '2027-04-10', 'ends_at' => '2027-04-11',
            'days_count' => 2, 'reason' => 'x', 'status' => 'rejected',
        ]);

        $this->actingAs($user)->post("/hr/leaves/{$leave->id}/cancel", ['cancel_reason' => 'undo'])
            ->assertSessionHasErrors('request');
        $this->assertSame('rejected', $leave->fresh()->status);
    }

    // ---------------- B13.1 Attendance edges ----------------

    public function test_clock_refuses_exited_and_suspended_staff(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.1', ['create']);

        foreach (['exited', 'suspended'] as $status) {
            $staff = Staff::factory()->create(['company_id' => $user->company_id, 'employment_status' => $status]);
            $this->actingAs($user)->post('/hr/attendance/clock', [
                'staff_id' => $staff->id, 'direction' => 'in',
            ])->assertSessionHasErrors('staff_id');
        }
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_verify_rejects_bad_period_format(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.1', ['approve']);

        foreach (['2027', '2027-13-99', 'hello', '2027-03-4x'] as $bad) {
            $this->actingAs($user)->post('/hr/attendance/verify', ['period' => $bad])
                ->assertSessionHasErrors('period');
        }
    }

    public function test_unrostered_clock_in_is_present_not_late(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.1', ['create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);

        // No rostered shift — no baseline to be late against.
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-10 11:40:00',
        ])->assertSessionHas('success');

        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame('present', $rec->status);
        $this->assertSame(0, $rec->late_minutes);
        $this->assertNull($rec->duty_roster_shift_id);
        $this->assertNull($rec->shift_definition_id);
    }

    // ---------------- B13.4 Payroll edges ----------------

    public function test_payslip_view_and_print_are_tenant_bound(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.4', ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        StaffSalaryProfile::create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'salary_type' => 'monthly', 'base_salary' => 50000, 'active' => true,
        ]);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $slip = Payslip::firstOrFail();

        $stranger = $this->stranger($user, 'B13.4', ['view']);
        $this->actingAs($stranger)->get("/hr/payroll/payslips/{$slip->id}")->assertNotFound();
        $this->actingAs($stranger)->get("/hr/payroll/payslips/{$slip->id}/print")->assertNotFound();
        $this->assertSame(0, $slip->fresh()->printed_count);
    }

    public function test_employee_can_print_own_payslip_without_b134_cap(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.4', ['view', 'create']);
        $approver = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $approver->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($approver, 'B13.4', ['approve']);

        $employee = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $employee->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $staff = Staff::factory()->create(['company_id' => $user->company_id, 'user_id' => $employee->id]);
        StaffSalaryProfile::create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'salary_type' => 'monthly', 'base_salary' => 50000, 'active' => true,
        ]);

        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");
        $slip = Payslip::firstOrFail();

        // Employee has NO B13.4 caps — self-view + print still works.
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($employee)->get("/hr/payroll/payslips/{$slip->id}")->assertOk();
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($employee)->get("/hr/payroll/payslips/{$slip->id}/print")->assertOk();
        $this->assertSame(1, $slip->fresh()->printed_count);
    }

    public function test_double_approve_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.4', ['view', 'create']);
        $approver = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $approver->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($approver, 'B13.4', ['approve']);

        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        StaffSalaryProfile::create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'salary_type' => 'monthly', 'base_salary' => 50000, 'active' => true,
        ]);
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve");
        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($approver)->post("/hr/payroll/{$run->id}/approve")
            ->assertSessionHasErrors('run');

        // Exactly one accrual JE exists.
        $this->assertSame(1, $run->fresh()->journalEntry()->count());
    }

    public function test_recalculation_picks_up_newly_verified_attendance(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.4', ['view', 'create', 'edit']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        StaffSalaryProfile::create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'salary_type' => 'monthly', 'base_salary' => 52000, 'active' => true,
        ]);

        // Round 1: no attendance → no absence, no OT.
        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $run = PayrollRun::firstOrFail();
        $slip = $run->payslips->first();
        $this->assertSame('0.0', $slip->days_absent);
        $this->assertSame('0.00', $slip->absence_deduction);

        // Verify two absences → recalc must reflect them.
        foreach (['2027-03-05', '2027-03-06'] as $d) {
            AttendanceRecord::create([
                'staff_id' => $staff->id, 'attendance_date' => $d,
                'status' => 'absent', 'verification_status' => 'verified',
            ]);
        }
        $this->actingAs($user)->post("/hr/payroll/{$run->id}/recalculate")->assertSessionHas('success');

        $slip = Payslip::firstOrFail();
        $this->assertSame('2.0', $slip->days_absent);
        $this->assertSame('4000.00', $slip->absence_deduction); // 52000/26 × 2
    }

    public function test_profile_save_is_tenant_bound(): void
    {
        $user = $this->makeUser();
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);

        $stranger = $this->stranger($user, 'B13.4', ['edit']);
        $this->actingAs($stranger)->put("/hr/payroll/profiles/{$staff->id}", [
            'salary_type' => 'monthly', 'base_salary' => 99999,
        ])->assertNotFound();
        $this->assertNull($staff->salaryProfile);
    }

    public function test_contract_staff_statutory_same_path(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'B13.4', ['view', 'create']);
        $staff = Staff::factory()->create(['company_id' => $user->company_id]);
        StaffSalaryProfile::create([
            'company_id' => $user->company_id, 'staff_id' => $staff->id,
            'salary_type' => 'contract', 'base_salary' => 30000,
            'fixed_allowances' => [], 'active' => true,
        ]);

        $this->actingAs($user)->post('/hr/payroll', ['period_month' => '2027-03']);
        $slip = Payslip::firstOrFail();
        $this->assertSame('30000.00', $slip->gross_pay);
        // 30k gross → NSSF 1800, SHIF 825, levy 450, taxable 28200,
        // PAYE = (24000×.10 + 4200×.25) − 2400 = 3450 − 2400 = 1050
        $this->assertSame('1800.00', $slip->nssf);
        $this->assertSame('825.00', $slip->nhif);
        $this->assertSame('450.00', $slip->housing_levy);
        $this->assertSame('1050.00', $slip->paye);
        $this->assertSame('25875.00', $slip->net_pay);
    }
}
