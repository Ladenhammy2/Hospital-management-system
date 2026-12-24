<?php

namespace Tests\Feature\HR;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\DutyRoster;
use App\Models\DutyRosterShift;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ShiftDefinition;
use App\Models\Staff;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** B13.1 — Attendance: punch lifecycle, shift-derived late/overtime,
 *  roster + leave context, close-day stamping, corrections with reason,
 *  the verification freeze payroll reads, isolation and export. */
class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);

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
            ['role_id' => $role->id, 'page_key' => 'B13.1'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();
    }

    protected function staff(User $user): Staff
    {
        return Staff::factory()->create(['company_id' => $user->company_id]);
    }

    /** Shift 08:00–14:00, 30m break; published roster shift on $date. */
    protected function rostered(User $user, Staff $staff, string $date, array $defOverrides = []): ShiftDefinition
    {
        $def = ShiftDefinition::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'start_time' => '08:00', 'end_time' => '14:00', 'break_minutes' => 30,
        ], $defOverrides));

        $roster = DutyRoster::create([
            'department_id' => Department::factory()->create(['company_id' => $user->company_id])->id,
            'period_month' => substr($date, 0, 7), 'title' => 'R', 'status' => 'published',
        ]);
        DutyRosterShift::create([
            'duty_roster_id' => $roster->id, 'staff_id' => $staff->id,
            'shift_definition_id' => $def->id, 'shift_date' => $date,
        ]);

        return $def;
    }

    public function test_guest_redirected_and_no_caps_denied(): void
    {
        $this->get('/hr/attendance')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/hr/attendance')->assertForbidden();
        $this->actingAs($user)->post('/hr/attendance/clock', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B13.1']);
    }

    public function test_clock_in_resolves_roster_and_marks_late(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $this->rostered($user, $staff, '2027-01-05');

        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-05 08:45:00',
        ])->assertSessionHas('success');

        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame('late', $rec->status);
        $this->assertSame(45, $rec->late_minutes);
        $this->assertNotNull($rec->duty_roster_shift_id);
        $this->assertNotNull($rec->shift_definition_id);
        $this->assertSame($user->branch_id, $rec->branch_id);

        // Second clock-in refused.
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-05 09:00:00',
        ])->assertSessionHasErrors('staff_id');
    }

    public function test_clock_out_computes_worked_and_overtime(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $this->rostered($user, $staff, '2027-01-05');

        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-05 08:00:00',
        ]);
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'out', 'at' => '2027-01-05 16:30:00',
        ])->assertSessionHas('success');

        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame(480, $rec->worked_minutes);  // 8h30 − 30m break
        $this->assertSame(150, $rec->overtime_minutes); // 14:00 → 16:30
        $this->assertSame('present', $rec->status);

        // Second clock-out refused; out-before-in refused.
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'out', 'at' => '2027-01-05 17:00:00',
        ])->assertSessionHasErrors('staff_id');
    }

    public function test_overnight_shift_overtime_rolls_to_next_day(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $this->rostered($user, $staff, '2027-01-05', ['start_time' => '20:00', 'end_time' => '06:00', 'break_minutes' => 0]);

        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-05 20:00:00',
        ]);
        // Out-punch lands on the NEXT calendar day — pairs with the open
        // record from the 5th, not a new row on the 6th.
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'out', 'at' => '2027-01-06 07:15:00',
        ])->assertSessionHas('success');

        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame('2027-01-05', $rec->attendance_date->toDateString());
        $this->assertSame(675, $rec->worked_minutes);    // 20:00 → 07:15
        $this->assertSame(75, $rec->overtime_minutes);   // shift end 06:00(+1) → 07:15
        $this->assertNull(AttendanceRecord::whereDate('attendance_date', '2027-01-06')->first());
    }

    public function test_half_day_when_under_half_the_shift(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $this->rostered($user, $staff, '2027-01-05'); // 6h shift, 30m break → 360m

        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-05 08:00:00',
        ]);
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'out', 'at' => '2027-01-05 10:30:00',
        ]);

        $this->assertSame('half_day', AttendanceRecord::firstOrFail()->status); // 120m worked < 180m
    }

    public function test_bulk_sheet_and_close_day_stamp_absent_and_leave(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staffA = $this->staff($user);
        $staffB = $this->staff($user);
        $staffC = $this->staff($user);
        $this->rostered($user, $staffA, '2027-01-06');
        $this->rostered($user, $staffB, '2027-01-06');
        $this->rostered($user, $staffC, '2027-01-06');

        // A punches in; C on approved leave.
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staffA->id, 'direction' => 'in', 'at' => '2027-01-06 08:05:00',
        ]);
        LeaveRequest::create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'staff_id' => $staffC->id,
            'leave_type_id' => LeaveType::factory()->create(['company_id' => $user->company_id])->id,
            'starts_at' => '2027-01-06', 'ends_at' => '2027-01-06', 'days_count' => 1,
            'reason' => 'x', 'status' => 'approved',
        ]);

        $this->actingAs($user)->post('/hr/attendance/close-day', ['date' => '2027-01-06'])
            ->assertSessionHas('success');

        $this->assertSame('late', AttendanceRecord::where('staff_id', $staffA->id)->firstOrFail()->status); // 08:05 vs 08:00 start
        $absentB = AttendanceRecord::where('staff_id', $staffB->id)->firstOrFail();
        $this->assertSame('absent', $absentB->status);
        $this->assertNotNull($absentB->duty_roster_shift_id);
        $leaveC = AttendanceRecord::where('staff_id', $staffC->id)->firstOrFail();
        $this->assertSame('on_leave', $leaveC->status);
        $this->assertNotNull($leaveC->leave_request_id);

        // Idempotent — closing again changes nothing.
        $this->actingAs($user)->post('/hr/attendance/close-day', ['date' => '2027-01-06']);
        $this->assertSame(3, AttendanceRecord::whereDate('attendance_date', '2027-01-06')->count());
    }

    public function test_bulk_sheet_saves_supervisor_rows(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);

        $this->actingAs($user)->post('/hr/attendance/sheet', [
            'date' => '2027-01-07',
            'entries' => [
                ['staff_id' => $staff->id, 'status' => 'rest_day'],
            ],
        ])->assertSessionHas('success');

        $this->assertSame('rest_day', AttendanceRecord::firstOrFail()->status);
    }

    public function test_correction_needs_reason_and_verified_rows_are_locked(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'approve']);
        $staff = $this->staff($user);
        $this->rostered($user, $staff, '2027-01-08');
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'in', 'at' => '2027-01-08 08:00:00',
        ]);
        $rec = AttendanceRecord::firstOrFail();

        // Reason mandatory.
        $this->actingAs($user)->put("/hr/attendance/{$rec->id}", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($user)->put("/hr/attendance/{$rec->id}", [
            'clock_in_at' => '2027-01-08 08:30:00', 'reason' => 'Badge reader lag',
        ])->assertSessionHas('success');
        $this->assertSame(30, $rec->fresh()->late_minutes); // recomputed

        // Verify the month → record locks.
        $this->actingAs($user)->post('/hr/attendance/verify', ['period' => '2027-01'])
            ->assertSessionHas('success');
        $this->assertTrue($rec->fresh()->isVerified());

        $this->actingAs($user)->put("/hr/attendance/{$rec->id}", [
            'clock_in_at' => '2027-01-08 09:00:00', 'reason' => 'late fix',
        ])->assertSessionHasErrors('record');
        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staff->id, 'direction' => 'out', 'at' => '2027-01-08 15:00:00',
        ])->assertSessionHasErrors('staff_id');
    }

    public function test_payroll_inputs_read_verified_rows_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'approve']);
        $staff = $this->staff($user);

        AttendanceRecord::create([
            'staff_id' => $staff->id, 'attendance_date' => '2027-01-05',
            'status' => 'absent', 'verification_status' => 'verified',
        ]);
        AttendanceRecord::create([
            'staff_id' => $staff->id, 'attendance_date' => '2027-01-06',
            'status' => 'present', 'overtime_minutes' => 60,
        ]); // still pending

        $svc = app(AttendanceService::class);
        $inputs = $svc->payrollInputs($staff->id, '2027-01-01', '2027-01-31');
        $this->assertSame(0.0, $inputs['days_worked']); // pending row invisible
        $this->assertSame(1.0, $inputs['days_absent']);
        $this->assertSame(0, $inputs['overtime_minutes']);
    }

    public function test_daily_sheet_shows_expected_and_punched(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staffA = $this->staff($user);
        $staffB = $this->staff($user);
        $this->rostered($user, $staffA, '2027-01-05');
        $this->rostered($user, $staffB, '2027-01-05');

        $this->actingAs($user)->post('/hr/attendance/clock', [
            'staff_id' => $staffA->id, 'direction' => 'in', 'at' => '2027-01-05 08:00:00',
        ]);

        $response = $this->actingAs($user)->get('/hr/attendance?date=2027-01-05')->assertOk();
        $sheet = $response->original->getData()['page']['props']['sheet'];
        $a = collect($sheet)->firstWhere('staff_id', $staffA->id);
        $b = collect($sheet)->firstWhere('staff_id', $staffB->id);
        $this->assertSame('present', $a['record']['status']);
        $this->assertNotNull($a['rostered']);
        $this->assertNull($b['record']);            // expected, no punches
        $this->assertNotNull($b['rostered']);
    }

    public function test_foreign_record_is_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $staff = $this->staff($user);
        $rec = AttendanceRecord::create([
            'staff_id' => $staff->id, 'attendance_date' => '2027-01-05', 'status' => 'present',
        ]);

        $stranger = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $otherCo = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $stranger->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($stranger, ['edit']);
        TenantContext::set($otherCo->id, $otherBranch->id);

        $this->actingAs($stranger)->put("/hr/attendance/{$rec->id}", ['reason' => 'x', 'status' => 'absent'])
            ->assertNotFound();
    }

    public function test_export_requires_cap_and_streams_csv(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']); // no export
        $staff = $this->staff($user);
        AttendanceRecord::create([
            'staff_id' => $staff->id, 'attendance_date' => '2027-03-05', 'status' => 'present',
        ]);

        $this->actingAs($user)->get('/hr/attendance-export?month=2027-03')->assertForbidden();

        $exporter = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $exporter->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($exporter, ['export']);
        TenantContext::set($user->company_id, $user->branch_id);

        $response = $this->actingAs($exporter)->get('/hr/attendance-export?month=2027-03');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Late (min)', $csv);
        $this->assertStringContainsString($staff->code, $csv);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B13.1']);
    }
}
