<?php

namespace Tests\Feature\HR;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Staff;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** B13.2 — Leave management: submission rules (overlap, caps, gender,
 *  consecutive max, mandatory document), Z-4 approval, reject/cancel,
 *  balance adjustments, tenant isolation and export. */
class LeaveManagementTest extends TestCase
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

    protected function secondUser(User $first): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $first->company_id, 'branch_id' => $first->branch_id])->save();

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
            ['role_id' => $role->id, 'page_key' => 'B13.2'],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();
    }

    protected function staff(User $user, array $overrides = []): Staff
    {
        return Staff::factory()->create(array_merge(['company_id' => $user->company_id], $overrides));
    }

    protected function type(User $user, array $overrides = []): LeaveType
    {
        return LeaveType::factory()->create(array_merge([
            'company_id' => $user->company_id,
            'annual_entitlement_days' => 21,
        ], $overrides));
    }

    protected function submit(User $user, Staff $staff, LeaveType $type, string $from, string $to, $document = 'skip')
    {
        $payload = [
            'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'starts_at' => $from, 'ends_at' => $to, 'reason' => 'family',
        ];
        if ($document !== 'skip') {
            $payload['document'] = $document;
        }

        return $this->actingAs($user)->post('/hr/leaves', $payload);
    }

    public function test_guest_redirected_and_no_caps_denied(): void
    {
        $this->get('/hr/leaves')->assertRedirect('/login');

        $user = $this->makeUser();
        $this->actingAs($user)->get('/hr/leaves')->assertForbidden();
        $this->actingAs($user)->post('/hr/leaves', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B13.2']);
    }

    public function test_submit_creates_pending_with_server_derived_days(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user);

        // Jan 10 → Jan 14 = 5 inclusive days; client can't dictate days_count.
        $this->submit($user, $staff, $type, '2027-01-10', '2027-01-14')->assertSessionHas('success');

        $req = LeaveRequest::firstOrFail();
        $this->assertSame('pending', $req->status);
        $this->assertSame(5.0, (float) $req->days_count);
        $this->assertSame($user->company_id, $req->company_id);
        $this->assertSame($user->branch_id, $req->branch_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B13.2']);
    }

    public function test_end_before_start_and_overlap_refused(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user);

        $this->submit($user, $staff, $type, '2027-01-14', '2027-01-10')
            ->assertSessionHasErrors('ends_at');

        $this->submit($user, $staff, $type, '2027-01-10', '2027-01-14')->assertSessionHas('success');

        // Touching the same window — even a different type — is refused.
        $other = $this->type($user, ['annual_entitlement_days' => null]);
        $this->submit($user, $staff, $other, '2027-01-14', '2027-01-15')
            ->assertSessionHasErrors('starts_at');
    }

    public function test_entitlement_cap_and_max_consecutive_enforced(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user, ['annual_entitlement_days' => 10, 'max_consecutive_days' => 12]);

        $this->submit($user, $staff, $type, '2027-01-01', '2027-01-25') // 25 > 12
            ->assertSessionHasErrors('ends_at');

        $this->submit($user, $staff, $type, '2027-01-01', '2027-01-11') // 11 > 10 balance
            ->assertSessionHasErrors('ends_at');

        // Adjustment raises the balance → passes cap, still under consecutive max.
        $admin = $this->secondUser($user);
        $this->grant($admin, ['edit']);
        $this->actingAs($admin)->post('/hr/leaves/balances/adjust', [
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => 2027,
            'manual_adjustment_days' => 2, 'notes' => 'Prorated joiner credit',
        ])->assertSessionHas('success');

        $this->submit($user, $staff, $type, '2027-01-01', '2027-01-11')->assertSessionHas('success');

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B13.2']);
    }

    public function test_gender_applicability_and_document_requirement(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user, ['gender_id' => \App\Models\Gender::factory()->create(['company_id' => $user->company_id])->id]);
        $otherGender = \App\Models\Gender::factory()->create(['company_id' => $user->company_id]);

        // Gender-restricted type refused for a different gender.
        $maternity = $this->type($user, ['gender_id' => $otherGender->id, 'annual_entitlement_days' => null]);
        $this->submit($user, $staff, $maternity, '2027-02-01', '2027-02-05')
            ->assertSessionHasErrors('leave_type_id');

        // requires_document → refused without file; stored on private disk with file.
        $docType = $this->type($user, ['requires_document' => true]);
        $this->submit($user, $staff, $docType, '2027-03-01', '2027-03-03')
            ->assertSessionHasErrors('document');

        $file = UploadedFile::fake()->create('note.pdf', 100, 'application/pdf');
        $this->submit($user, $staff, $docType, '2027-03-01', '2027-03-03', $file)
            ->assertSessionHas('success');

        $req = LeaveRequest::where('leave_type_id', $docType->id)->firstOrFail();
        $this->assertTrue($req->hasAttachment());
        Storage::disk('private')->assertExists($req->attachment_path);
        $this->assertArrayNotHasKey('attachment_path', $req->toArray()); // S-17
    }

    public function test_approve_recheck_and_z4_self_approval_refused(): void
    {
        $user = $this->makeUser();     // requester — linked to the staff member
        $manager = $this->secondUser($user);
        $this->grant($user, ['view', 'create', 'approve']);
        $this->grant($manager, ['view', 'approve']);

        $staff = $this->staff($user, ['user_id' => $user->id]); // requester's own staff record
        $type = $this->type($user);
        $this->submit($user, $staff, $type, '2027-04-06', '2027-04-08')->assertSessionHas('success');
        $req = LeaveRequest::firstOrFail();

        // Z-4 — own request cannot be self-approved.
        $this->actingAs($user)->post("/hr/leaves/{$req->id}/approve")
            ->assertSessionHasErrors('request');
        $this->assertSame('pending', $req->fresh()->status);

        // Second authorised user approves.
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/approve")->assertSessionHas('success');
        $req->refresh();
        $this->assertSame('approved', $req->status);
        $this->assertSame($manager->id, $req->approved_by);
        $this->assertNotNull($req->approved_at);

        // Approved → no longer approvable.
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/approve")
            ->assertSessionHasErrors('request');
    }

    public function test_approve_rechecks_balance_after_concurrent_take(): void
    {
        $user = $this->makeUser();
        $manager = $this->secondUser($user);
        $this->grant($user, ['view', 'create']);
        $this->grant($manager, ['view', 'approve']);
        $staff = $this->staff($user);
        $type = $this->type($user, ['annual_entitlement_days' => 10]);

        $this->submit($user, $staff, $type, '2027-05-01', '2027-05-06')->assertSessionHas('success'); // 6d pending
        $req = LeaveRequest::firstOrFail();

        // Another approved request eats the balance meanwhile (different window).
        LeaveRequest::create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'staff_id' => $staff->id, 'leave_type_id' => $type->id,
            'starts_at' => '2027-06-01', 'ends_at' => '2027-06-07', 'days_count' => 7,
            'reason' => 'x', 'status' => 'approved', 'approved_by' => $manager->id, 'approved_at' => now(),
        ]);

        // 6 + 7 > 10 → approve refuses despite the request being fine at submission.
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/approve")
            ->assertSessionHasErrors('request');
    }

    public function test_reject_requires_reason_and_clears_pending(): void
    {
        $user = $this->makeUser();
        $manager = $this->secondUser($user);
        $this->grant($user, ['view', 'create']);
        $this->grant($manager, ['view', 'edit']);
        $staff = $this->staff($user);
        $type = $this->type($user);
        $this->submit($user, $staff, $type, '2027-07-01', '2027-07-03');
        $req = LeaveRequest::firstOrFail();

        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/reject", ['rejection_reason' => ''])
            ->assertSessionHasErrors('rejection_reason');

        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/reject", ['rejection_reason' => 'Understaffed'])
            ->assertSessionHas('success');
        $req->refresh();
        $this->assertSame('rejected', $req->status);
        $this->assertSame($manager->id, $req->rejected_by);
        $this->assertSame('Understaffed', $req->rejection_reason);
    }

    public function test_cancel_frees_days_and_needs_reason(): void
    {
        $user = $this->makeUser();
        $manager = $this->secondUser($user);
        $this->grant($user, ['view', 'create']);
        $this->grant($manager, ['view', 'approve', 'void']);
        $staff = $this->staff($user);
        $type = $this->type($user);
        $this->submit($user, $staff, $type, '2027-08-01', '2027-08-05');
        $req = LeaveRequest::firstOrFail();
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/approve");

        // Days held → cancellation frees them for a new request.
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/cancel", ['cancel_reason' => ''])
            ->assertSessionHasErrors('cancel_reason');
        $this->actingAs($manager)->post("/hr/leaves/{$req->id}/cancel", ['cancel_reason' => 'Plans changed'])
            ->assertSessionHas('success');
        $this->assertSame('cancelled', $req->fresh()->status);

        // Same window reusable now.
        $this->submit($user, $staff, $type, '2027-08-01', '2027-08-05')->assertSessionHas('success');
    }

    public function test_auto_approve_when_type_needs_no_approval(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user, ['requires_approval' => false]);

        $this->submit($user, $staff, $type, '2027-09-01', '2027-09-02')->assertSessionHas('success');
        $req = LeaveRequest::firstOrFail();
        $this->assertSame('approved', $req->status);
        $this->assertSame($user->id, $req->approved_by);
    }

    public function test_balance_adjustment_requires_reason_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'edit']);
        $staff = $this->staff($user);
        $type = $this->type($user);

        $this->actingAs($user)->post('/hr/leaves/balances/adjust', [
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => 2027,
            'manual_adjustment_days' => 3, 'notes' => '',
        ])->assertSessionHasErrors('notes');

        $this->actingAs($user)->post('/hr/leaves/balances/adjust', [
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => 2027,
            'manual_adjustment_days' => 3, 'notes' => 'Long-service award',
        ])->assertSessionHas('success');

        $balance = LeaveBalance::firstOrFail();
        $this->assertSame(21.0, (float) $balance->entitled_days);
        $this->assertSame(3.0, (float) $balance->manual_adjustment_days);
        $this->assertSame(24.0, $balance->totalEntitlement());
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'B13.2']);
    }

    public function test_document_endpoint_scopes_and_streams(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user, ['requires_document' => true, 'annual_entitlement_days' => null]);
        $file = UploadedFile::fake()->create('note.pdf', 100, 'application/pdf');
        $this->submit($user, $staff, $type, '2027-10-01', '2027-10-02', $file);
        $req = LeaveRequest::firstOrFail();

        $response = $this->actingAs($user)->get("/hr/leaves/{$req->id}/document");
        $response->assertOk();
        $response->assertHeader('content-disposition');

        // Foreign tenant → 404.
        $stranger = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $otherCo = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCo->id]);
        $stranger->forceFill(['company_id' => $otherCo->id, 'branch_id' => $otherBranch->id])->save();
        $this->grant($stranger, ['view']);
        TenantContext::set($otherCo->id, $otherBranch->id);

        $this->actingAs($stranger)->get("/hr/leaves/{$req->id}/document")->assertNotFound();
        $this->actingAs($stranger)->post("/hr/leaves/{$req->id}/approve")->assertNotFound();
    }

    public function test_index_shows_requests_and_balance_sheet(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);
        $staff = $this->staff($user);
        $type = $this->type($user);
        $this->submit($user, $staff, $type, '2027-11-03', '2027-11-05');

        $response = $this->actingAs($user)->get('/hr/leaves')->assertOk();
        $props = $response->original->getData()['page']['props'];
        $this->assertCount(1, $props['requests']);
        $this->assertSame('pending', $props['requests'][0]['status']);

        $response = $this->actingAs($user)->get("/hr/leaves?balance_staff_id={$staff->id}&year=2027")->assertOk();
        $balances = $response->original->getData()['page']['props']['balances'];
        $row = collect($balances)->firstWhere('leave_type_id', $type->id);
        $this->assertSame(3.0, $row['pending']);
        $this->assertSame(18.0, $row['remaining']); // 21 − 3 pending
    }

    public function test_export_requires_cap_and_streams_csv(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']); // no export
        $staff = $this->staff($user);
        $type = $this->type($user);
        $this->submit($user, $staff, $type, '2027-12-01', '2027-12-02');

        $this->actingAs($user)->get('/hr/leaves-export')->assertForbidden();

        $exporter = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $exporter->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($exporter, ['export']);
        TenantContext::set($user->company_id, $user->branch_id);

        $response = $this->actingAs($exporter)->get('/hr/leaves-export?year=2027');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Staff code', $csv);
        $this->assertStringContainsString($staff->code, $csv);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B13.2']);
    }
}
