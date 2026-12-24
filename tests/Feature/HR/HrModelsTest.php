<?php

namespace Tests\Feature\HR;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\DutyRoster;
use App\Models\DutyRosterShift;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\NumberSequence;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\ShiftDefinition;
use App\Models\Staff;
use App\Models\StaffSalaryProfile;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** B13 step 2 — model layer: tenant auto-fill + isolation, the roster
 *  shift tenant scope, derived leave balances (F-10), P-2 encryption +
 *  P-5 masking of salary identifiers, the F-1 payroll seal, staff
 *  in-use pinning (D-7) and the PAY/PSLIP sequences (F-9). */
class HrModelsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function staff(?Company $company = null): Staff
    {
        return Staff::factory()->create(['company_id' => ($company ?? $this->company)->id]);
    }

    protected function roster(array $overrides = []): DutyRoster
    {
        return DutyRoster::create(array_merge([
            'department_id' => Department::factory()->create(['company_id' => $this->company->id])->id,
            'title' => 'OPD Nurses — Jan',
            'period_month' => '2027-01',
        ], $overrides));
    }

    protected function otherTenant(): array
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        return [$company, $branch];
    }

    public function test_tenant_columns_autofill_and_foreign_rows_are_invisible(): void
    {
        $staff = $this->staff();
        $roster = $this->roster();
        $leave = LeaveRequest::create([
            'staff_id' => $staff->id,
            'leave_type_id' => LeaveType::factory()->create(['company_id' => $this->company->id])->id,
            'starts_at' => '2027-01-10', 'ends_at' => '2027-01-12', 'days_count' => 3, 'reason' => 'Rest',
        ]);
        $att = AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => '2027-01-05']);
        $run = PayrollRun::create(['run_number' => 'PAY-T1', 'period_month' => '2027-01']);

        foreach ([$roster, $leave, $att, $run] as $m) {
            $this->assertSame($this->company->id, $m->company_id, class_basename($m));
            $this->assertSame($this->branch->id, $m->branch_id, class_basename($m));
        }

        // Switch to another tenant — none of them resolve (S-1).
        [$oc, $ob] = $this->otherTenant();
        TenantContext::set($oc->id, $ob->id);
        $this->assertNull(DutyRoster::find($roster->id));
        $this->assertNull(LeaveRequest::find($leave->id));
        $this->assertNull(AttendanceRecord::find($att->id));
        $this->assertNull(PayrollRun::find($run->id));
    }

    public function test_roster_shift_scope_hides_foreign_tenant_shifts(): void
    {
        $shiftDef = ShiftDefinition::factory()->create(['company_id' => $this->company->id]);
        $roster = $this->roster();
        $shift = DutyRosterShift::create([
            'duty_roster_id' => $roster->id, 'staff_id' => $this->staff()->id,
            'shift_definition_id' => $shiftDef->id, 'shift_date' => '2027-01-03',
        ]);

        $this->assertNotNull(DutyRosterShift::find($shift->id));
        $this->assertSame(1, $roster->shifts()->count());

        [$oc, $ob] = $this->otherTenant();
        TenantContext::set($oc->id, $ob->id);
        $this->assertNull(DutyRosterShift::find($shift->id));
        $this->assertSame(0, DutyRosterShift::count());
    }

    public function test_one_shift_per_staff_per_day_per_roster(): void
    {
        $shiftDef = ShiftDefinition::factory()->create(['company_id' => $this->company->id]);
        $roster = $this->roster();
        $staff = $this->staff();
        $row = ['duty_roster_id' => $roster->id, 'staff_id' => $staff->id,
            'shift_definition_id' => $shiftDef->id, 'shift_date' => '2027-01-03'];

        DutyRosterShift::create($row);
        $this->expectException(QueryException::class);
        DutyRosterShift::create($row);
    }

    public function test_one_attendance_record_per_staff_per_day(): void
    {
        $staff = $this->staff();
        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => '2027-01-05']);
        $this->expectException(QueryException::class);
        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => '2027-01-05']);
    }

    public function test_leave_balance_is_derived_from_requests(): void
    {
        $staff = $this->staff();
        $type = LeaveType::factory()->create(['company_id' => $this->company->id]);
        $balance = LeaveBalance::create([
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => 2027,
            'entitled_days' => 21, 'carried_forward_days' => 3, 'manual_adjustment_days' => -1,
        ]);

        $mk = fn ($from, $to, $days, $status) => LeaveRequest::create([
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'starts_at' => $from,
            'ends_at' => $to, 'days_count' => $days, 'reason' => 'x', 'status' => $status,
        ]);
        $mk('2027-02-01', '2027-02-05', 5, 'approved');
        $mk('2027-03-01', '2027-03-02', 2, 'pending');
        $mk('2027-04-01', '2027-04-04', 4, 'rejected');   // ignored
        $mk('2027-05-01', '2027-05-01', 1, 'cancelled');  // ignored
        $mk('2026-12-01', '2026-12-03', 3, 'approved');   // other year — ignored

        // Filed at a second branch of the same company still counts (staff are company-level).
        $branch2 = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $branch2->id);
        $mk('2027-06-01', '2027-06-01', 1, 'approved');
        TenantContext::set($this->company->id, $this->branch->id);

        $this->assertSame(23.0, $balance->totalEntitlement());
        $this->assertSame(6.0, $balance->takenDays());
        $this->assertSame(2.0, $balance->pendingDays());
        $this->assertSame(15.0, $balance->remainingDays());
    }

    public function test_leave_request_scopes_and_hidden_attachment_path(): void
    {
        $staff = $this->staff();
        $type = LeaveType::factory()->create(['company_id' => $this->company->id]);
        $req = LeaveRequest::create([
            'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'starts_at' => '2027-01-10', 'ends_at' => '2027-01-14', 'days_count' => 5,
            'reason' => 'Medical', 'attachment_path' => 'leave/1/note.pdf', 'attachment_name' => 'note.pdf',
        ]);

        $this->assertArrayNotHasKey('attachment_path', $req->toArray()); // S-17
        $this->assertTrue($req->hasAttachment());
        $this->assertSame(1, LeaveRequest::overlapping('2027-01-14', '2027-01-20')->count());
        $this->assertSame(0, LeaveRequest::overlapping('2027-01-15', '2027-01-20')->count());
        $this->assertSame(1, LeaveRequest::counting()->count());
    }

    public function test_salary_identifiers_encrypted_at_rest_hidden_and_masked(): void
    {
        $profile = StaffSalaryProfile::create([
            'staff_id' => $this->staff()->id, 'base_salary' => 80000,
            'bank_account_no' => '0123456789', 'tax_pin' => 'A001234567Z',
            'nssf_no' => 'NS998877', 'nhif_no' => 'NH112233',
            'fixed_allowances' => [['code' => 'HSE', 'name' => 'House', 'amount' => 12000, 'taxable' => true],
                ['code' => 'TRN', 'name' => 'Transport', 'amount' => 5000, 'taxable' => true]],
            'fixed_deductions' => [['code' => 'SACCO', 'name' => 'Sacco', 'amount' => 3000]],
        ]);

        $raw = DB::table('staff_salary_profiles')->where('id', $profile->id)->first();
        foreach (['bank_account_no' => '0123456789', 'tax_pin' => 'A001234567Z',
            'nssf_no' => 'NS998877', 'nhif_no' => 'NH112233'] as $col => $plain) {
            $this->assertNotSame($plain, $raw->{$col}, "{$col} stored in clear (P-2)");
            $this->assertStringNotContainsString($plain, $raw->{$col});
            $this->assertSame($plain, $profile->fresh()->{$col});
        }

        $arr = $profile->fresh()->toArray();
        foreach (StaffSalaryProfile::ENCRYPTED as $col) {
            $this->assertArrayNotHasKey($col, $arr, "{$col} leaked in serialisation (P-6)");
        }

        $this->assertSame('••••••6789', $profile->maskedBankAccount());
        $this->assertSame('•••••••567Z', $profile->maskedTaxPin());
        $this->assertNull(StaffSalaryProfile::mask(null));
        $this->assertSame('•••', StaffSalaryProfile::mask('abc'));
        $this->assertSame(17000.0, $profile->fixedAllowancesTotal());
        $this->assertSame(3000.0, $profile->fixedDeductionsTotal());
    }

    public function test_payroll_run_seal_blocks_money_edits_and_delete(): void
    {
        $run = PayrollRun::create(['run_number' => 'PAY-T2', 'period_month' => '2027-01', 'total_net' => 1000]);
        $run->update(['total_net' => 1200, 'status' => 'calculated']); // editable before approval
        $run->update(['status' => 'approved']);

        // Payment-stage columns still allowed.
        $run->update(['status' => 'paid', 'paid_at' => now()]);
        $this->assertSame('paid', $run->fresh()->status);
        $this->assertTrue($run->isSealed());

        try {
            $run->update(['total_net' => 999]);
            $this->fail('Sealed run accepted a money edit');
        } catch (LogicException $e) {
            $this->assertStringContainsString('total_net', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $run->fresh()->delete();
    }

    public function test_payslip_seal_allows_status_and_print_count_only(): void
    {
        $staff = $this->staff();
        $run = PayrollRun::create(['run_number' => 'PAY-T3', 'period_month' => '2027-01']);
        $slip = Payslip::create([
            'payroll_run_id' => $run->id, 'staff_id' => $staff->id,
            'payslip_number' => 'PSLIP-T1', 'net_pay' => 50000, 'status' => 'approved',
            'allowances' => [['code' => 'HSE', 'amount' => 1000]],
        ]);

        $slip->increment('printed_count');
        $slip->increment('printed_count');
        $this->assertTrue($slip->fresh()->isCopy());
        $slip->update(['status' => 'paid']);
        $this->assertSame([['code' => 'HSE', 'amount' => 1000]], $slip->fresh()->allowances);

        try {
            $slip->update(['net_pay' => 1]);
            $this->fail('Sealed payslip accepted a money edit');
        } catch (LogicException $e) {
            $this->assertStringContainsString('net_pay', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $slip->fresh()->delete();
    }

    public function test_staff_relations_and_hr_history_pins_record(): void
    {
        $staff = $this->staff();
        $this->assertFalse($staff->isInUse());

        AttendanceRecord::create(['staff_id' => $staff->id, 'attendance_date' => '2027-01-05']);
        StaffSalaryProfile::create(['staff_id' => $staff->id, 'base_salary' => 50000]);

        $staff->refresh();
        $this->assertSame(1, $staff->attendanceRecords()->count());
        $this->assertNotNull($staff->salaryProfile);
        $this->assertTrue($staff->isInUse()); // D-7 — deactivate, never delete
    }

    public function test_pay_and_pslip_sequences_are_gap_aware(): void
    {
        DB::transaction(function () {
            $this->assertSame('PAY-000001', NumberSequence::next($this->company->id, 'PAY'));
            $this->assertSame('PAY-000002', NumberSequence::next($this->company->id, 'PAY'));
            $this->assertSame('PSLIP-000001', NumberSequence::next($this->company->id, 'PSLIP'));
        });
    }
}
