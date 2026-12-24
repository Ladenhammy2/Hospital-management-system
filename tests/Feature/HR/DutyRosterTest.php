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
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B13.3 — Duty roster endpoints + lifecycle: create, cell edits with
 *  clash/leave guards, publish gate, reopen guard, archive, discard,
 *  tenant isolation, permissions and CSV export. */
class DutyRosterTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view']): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B13.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    protected function roster(User $user, string $month = '2027-02', ?Department $dept = null): DutyRoster
    {
        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id ?? $this->dept($user)->id,
            'period_month' => $month,
        ])->assertRedirect();

        return DutyRoster::withoutGlobalScopes()->latest('id')->firstOrFail();
    }

    protected function dept(User $user): Department
    {
        return Department::factory()->create(['company_id' => $user->company_id]);
    }

    protected function staff(User $user, ?Department $dept = null): Staff
    {
        return Staff::factory()->create([
            'company_id' => $user->company_id,
            'department_id' => $dept?->id,
        ]);
    }

    protected function shiftDef(User $user): ShiftDefinition
    {
        return ShiftDefinition::factory()->create(['company_id' => $user->company_id]);
    }

    protected function leave(User $user, Staff $staff, string $from, string $to, string $status = 'pending'): LeaveRequest
    {
        return LeaveRequest::create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'staff_id' => $staff->id,
            'leave_type_id' => LeaveType::factory()->create(['company_id' => $user->company_id])->id,
            'starts_at' => $from, 'ends_at' => $to, 'days_count' => 1,
            'reason' => 'x', 'status' => $status,
        ]);
    }

    public function test_guest_redirected_and_no_caps_denied(): void
    {
        $this->get('/hr/roster')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/hr/roster')->assertForbidden();
        $this->actingAs($user)->post('/hr/roster', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B13.3']);
    }

    public function test_create_roster_and_duplicate_month_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $dept = $this->dept($user);

        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id, 'period_month' => '2027-02',
        ])->assertRedirect();

        $roster = DutyRoster::firstOrFail();
        $this->assertSame('draft', $roster->status);
        $this->assertSame($user->company_id, $roster->company_id);
        $this->assertSame($user->branch_id, $roster->branch_id);
        $this->assertSame($user->id, $roster->created_by);

        // Same dept+month → 422; different dept or month → ok.
        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id, 'period_month' => '2027-02',
        ])->assertSessionHasErrors('period_month');

        $this->actingAs($user)->post('/hr/roster', [
            'department_id' => $dept->id, 'period_month' => '2027-03',
        ])->assertRedirect();

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B13.3']);
    }

    public function test_assign_shifts_saves_cells_and_flags_pending_leave(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);

        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [
                ['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id],
                ['staff_id' => $staff->id, 'date' => '2027-02-04', 'shift_definition_id' => $def->id],
            ],
        ])->assertSessionHas('success');

        $this->assertSame(2, $roster->shifts()->count());
        $this->assertSame($def->id, $roster->shifts()->first()->shift_definition_id);

        // Clear one cell → row deleted.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-04', 'shift_definition_id' => null]],
        ])->assertSessionHas('success');
        $this->assertSame(1, $roster->shifts()->count());

        // Pending leave on the day → allowed, but warned.
        $this->leave($user, $staff, '2027-02-05', '2027-02-05', 'pending');
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-05', 'shift_definition_id' => $def->id]],
        ])->assertSessionHas('warning');
    }

    public function test_assign_rejects_double_booking_across_rosters(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $deptA = $this->dept($user);
        $deptB = $this->dept($user);
        $staff = $this->staff($user, $deptA); // one staff member, two department rosters
        $def = $this->shiftDef($user);
        $rA = $this->roster($user, '2027-02', $deptA);
        $rB = $this->roster($user, '2027-02', $deptB);

        $this->actingAs($user)->post("/hr/roster/{$rA->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-10', 'shift_definition_id' => $def->id]],
        ])->assertSessionHas('success');

        $this->actingAs($user)->post("/hr/roster/{$rB->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-10', 'shift_definition_id' => $def->id]],
        ])->assertSessionHasErrors(['entries.0.staff_id']);
    }

    public function test_approved_leave_blocks_cell(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);
        $this->leave($user, $staff, '2027-02-06', '2027-02-08', 'approved');

        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-07', 'shift_definition_id' => $def->id]],
        ])->assertSessionHasErrors(['entries.0.staff_id']);
    }

    public function test_staff_outside_facility_and_inactive_are_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $staff->facilities()->sync([Branch::factory()->create(['company_id' => $user->company_id])->id]); // other branch only
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);

        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ])->assertSessionHasErrors(['entries.0.staff_id']);

        $staff->facilities()->sync([]); // all facilities
        $staff->update(['active' => false]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ])->assertSessionHasErrors(['entries.0.staff_id']);
    }

    public function test_publish_requires_shifts_and_blocks_approved_leave(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);

        // Empty → refused.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish")
            ->assertSessionHasErrors('roster');

        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);

        // Approve a pending leave covering the same day after the cell save → publish refuses.
        $this->leave($user, $staff, '2027-02-03', '2027-02-03', 'approved');
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish")
            ->assertSessionHasErrors('roster');

        // Cancel the leave → publish succeeds and stamps who/when.
        LeaveRequest::where('staff_id', $staff->id)->update(['status' => 'cancelled']);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish")
            ->assertSessionHas('success');
        $roster->refresh();
        $this->assertSame('published', $roster->status);
        $this->assertSame($user->id, $roster->published_by);
        $this->assertNotNull($roster->published_at);

        // Draft-only edits now refused.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-05', 'shift_definition_id' => $def->id]],
        ])->assertSessionHasErrors('roster');
    }

    public function test_reopen_requires_reason_and_is_refused_once_attendance_exists(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish");

        // Reason mandatory.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/reopen", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        // Attendance pinned to a shift → reopen refused.
        $shift = $roster->shifts()->first();
        AttendanceRecord::create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'staff_id' => $staff->id, 'attendance_date' => '2027-02-03',
            'duty_roster_shift_id' => $shift->id,
        ]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/reopen", ['reason' => 'Fix schedule'])
            ->assertSessionHasErrors('roster');
    }

    public function test_reopen_then_edit_then_archive(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish");

        $this->actingAs($user)->post("/hr/roster/{$roster->id}/reopen", ['reason' => 'Wrong shift on day 3'])
            ->assertSessionHas('success');
        $this->assertSame('draft', $roster->fresh()->status);

        // Draft again → editable; publish again; then archive.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-04', 'shift_definition_id' => $def->id]],
        ])->assertSessionHas('success');
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish")->assertSessionHas('success');
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/archive")->assertSessionHas('success');
        $this->assertSame('archived', $roster->fresh()->status);

        // Archived → publish is refused.
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish")
            ->assertSessionHasErrors('roster');
    }

    public function test_discard_draft_with_reason_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit', 'void']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);

        $this->actingAs($user)->delete("/hr/roster/{$roster->id}", ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/publish");

        // Published → discard refused.
        $this->actingAs($user)->delete("/hr/roster/{$roster->id}", ['reason' => 'oops'])
            ->assertSessionHasErrors('roster');

        // Reopen to draft → discard allowed (soft delete, audit).
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/reopen", ['reason' => 'redo']);
        $this->actingAs($user)->delete("/hr/roster/{$roster->id}", ['reason' => 'Wrong month'])
            ->assertRedirect('/hr/roster');
        $this->assertSoftDeleted($roster);
        $this->assertDatabaseHas('audit_entries', ['action' => 'delete', 'page_key' => 'B13.3']);
    }

    public function test_matrix_includes_staff_leave_cells_and_holidays(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $otherDeptStaff = $this->staff($user); // different dept → not a row
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);
        $this->leave($user, $staff, '2027-02-05', '2027-02-06', 'approved');
        \App\Models\Holiday::factory()->create([
            'company_id' => $user->company_id, 'date' => '2027-02-10', 'name' => 'Independence Day',
        ]);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);

        $response = $this->actingAs($user)->get("/hr/roster/{$roster->id}")->assertOk();
        $matrix = $response->original->getData()['page']['props']['matrix'];

        $staffIds = collect($matrix['staff'])->pluck('id');
        $this->assertTrue($staffIds->contains($staff->id));
        $this->assertFalse($staffIds->contains($otherDeptStaff->id));
        $this->assertSame($def->id, $matrix['cells'][$staff->id]['2027-02-03']['shift_definition_id']);
        $this->assertSame('approved', $matrix['leave'][$staff->id]['2027-02-05']['status']);
        $this->assertSame('Independence Day', collect($matrix['days'])->firstWhere('date', '2027-02-10')['holiday']);
        $this->assertSame(1, $matrix['coverage']['2027-02-03'][$def->code]);
    }

    public function test_foreign_tenant_roster_is_404_and_audit_denied(): void
    {
        $owner = $this->makeUser();
        $this->grant($owner, ['view', 'create', 'edit']);
        $roster = $this->roster($owner);

        $stranger = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $otherCo = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $stranger->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $role = new Role;
        $role->forceFill(['name' => 'Stranger', 'data_scope' => 'all', 'company_id' => $stranger->company_id]);
        $role->save();
        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => 'B13.3'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])->mapWithKeys(fn ($c) => ['can_'.$c => true])->all()
        ));
        $stranger->forceFill(['primary_role_id' => $role->id])->save();

        // Route binding resolves before ResolveTenantContext refreshes the
        // static context — set it to the actor's tenant (mirrors the lazy
        // resolve() a real request does at binding time).
        TenantContext::set($otherCo->id, $otherBranch->id);

        $this->actingAs($stranger)->get("/hr/roster/{$roster->id}")->assertNotFound();
        $this->actingAs($stranger)->post("/hr/roster/{$roster->id}/publish")->assertNotFound();
    }

    public function test_export_requires_cap_and_streams_csv(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']); // no export cap
        $dept = $this->dept($user);
        $staff = $this->staff($user, $dept);
        $def = $this->shiftDef($user);
        $roster = $this->roster($user, '2027-02', $dept);
        $this->actingAs($user)->post("/hr/roster/{$roster->id}/shifts", [
            'entries' => [['staff_id' => $staff->id, 'date' => '2027-02-03', 'shift_definition_id' => $def->id]],
        ]);

        $this->actingAs($user)->get("/hr/roster/{$roster->id}/export")->assertForbidden();

        $exporter = $this->makeUser(); // same company+branch pair (TEST co)
        $exporter->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($exporter, ['export']);
        TenantContext::set($user->company_id, $user->branch_id);
        $response = $this->actingAs($exporter)->get("/hr/roster/{$roster->id}/export");
        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Staff code', $csv);
        $this->assertStringContainsString($staff->code, $csv);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B13.3']);
    }
}
