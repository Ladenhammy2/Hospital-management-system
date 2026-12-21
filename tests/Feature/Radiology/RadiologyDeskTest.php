<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingTest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B7.x controller battery — every verb behind its own cap (Z-1/Z-3),
 *  bindings re-verified post-tenant-context (S-7), the worklist lanes
 *  and the report-desk GET under B7.1/B7.3 view. */
class RadiologyDeskTest extends TestCase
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
        $user->unsetRelation('primaryRole'); // refresh() skips loaded rels

        return $role;
    }

    /** A second user on the SAME branch — desk/dictator/approver work
     *  one tenant lane; cross-branch hiding has its own test. */
    protected function colleague(User $user): User
    {
        $other = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $other->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();

        return $other;
    }

    protected function orderedItem(User $user, array $itemOver = []): ImagingOrderItem
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return ImagingOrderItem::factory()->create(array_merge([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create([
                'company_id' => $user->company_id,
            ])->id,
        ], $itemOver));
    }

    public function test_every_verb_denied_without_its_cap(): void
    {
        $user = $this->makeUser();
        $item = $this->orderedItem($user, ['status' => 'scheduled']);
        TenantContext::set($user->company_id, $user->branch_id);
        $report = \App\Models\ImagingReport::factory()->create([
            'imaging_order_item_id' => $item->id, 'status' => 'final',
            'reported_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->get('/radiology')->assertForbidden();
        $this->actingAs($user)->post("/radiology/items/{$item->id}/schedule",
            ['scheduled_for' => '+1 hour'])->assertForbidden();
        $this->actingAs($user)->post("/radiology/items/{$item->id}/unschedule")->assertForbidden();
        $this->actingAs($user)->post("/radiology/items/{$item->id}/perform")->assertForbidden();
        $this->actingAs($user)->get("/radiology/items/{$item->id}/report")->assertForbidden();
        $this->actingAs($user)->post("/radiology/items/{$item->id}/report",
            ['impression' => 'x'])->assertForbidden();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/finalize")->assertForbidden();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/approve")->assertForbidden();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/reject",
            ['reason' => 'no'])->assertForbidden();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/amend",
            ['reason' => 'no'])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B7.1']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B7.3']);
    }

    public function test_worklist_lanes_render_under_b71_view(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.1' => ['view']]);
        $item = $this->orderedItem($desk);
        $item->update(['status' => 'scheduled', 'scheduled_for' => now()->addHour()]);

        $this->withoutVite();
        $this->actingAs($desk)->get('/radiology')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Radiology/Worklist')
                ->has('lanes.booked', 1)
                ->where('lanes.booked.0.id', $item->id)
                ->where('stats.booked', 1));
    }

    public function test_desk_verbs_run_over_http(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.1' => ['view'], 'B7.2' => ['edit']]);
        $item = $this->orderedItem($desk);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/schedule", [
            'scheduled_for' => '+2 hours',
        ])->assertRedirect();
        $this->assertSame('scheduled', $item->fresh()->status);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/perform", [
            'perform_note' => 'walk-in protocol',
        ])->assertRedirect();
        $item->refresh();
        $this->assertSame('performed', $item->status);
        $this->assertSame($desk->id, $item->performed_by);
    }

    public function test_dictation_and_approval_caps_are_separate(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit']]);
        $dictator = $this->colleague($desk);
        $this->grant($dictator, ['B7.3' => ['view', 'create', 'edit']]);
        $approver = $this->colleague($desk);
        $this->grant($approver, ['B7.3' => ['view', 'approve']]);

        $item = $this->orderedItem($desk, ['status' => 'performed']);
        TenantContext::set($desk->company_id, $desk->branch_id);

        // A desk clerk cannot dictate — B7.3 create is a different cap.
        $this->actingAs($desk)->post("/radiology/items/{$item->id}/report", [
            'impression' => 'x',
        ])->assertForbidden();

        // The dictator saves + submits; without approve he cannot sign.
        $this->actingAs($dictator)->post("/radiology/items/{$item->id}/report", [
            'findings' => 'Clear.', 'impression' => 'Normal.',
        ])->assertRedirect();
        $report = $item->fresh()->currentReport();
        $this->actingAs($dictator)->post("/radiology/reports/{$report->id}/finalize")
            ->assertRedirect();
        $this->actingAs($dictator)->post("/radiology/reports/{$report->fresh()->id}/approve")
            ->assertForbidden();

        // The approver signs; B7.2 edit on the desk is unrelated.
        $this->actingAs($approver)->post("/radiology/reports/{$report->id}/approve")
            ->assertRedirect();
        $this->assertSame('approved', $item->fresh()->status);
        $this->assertTrue($report->fresh()->isApproved());
    }

    public function test_report_desk_page_and_status_guard(): void
    {
        $dictator = $this->makeUser();
        $this->grant($dictator, ['B7.3' => ['view', 'create']]);

        // Not yet performed → bounced to the worklist.
        $early = $this->orderedItem($dictator);
        $this->actingAs($dictator)->get("/radiology/items/{$early->id}/report")
            ->assertRedirect(route('radiology.worklist'));

        $item = $this->orderedItem($dictator, ['status' => 'performed']);
        TenantContext::set($dictator->company_id, $dictator->branch_id);
        $this->withoutVite();
        $this->actingAs($dictator)->get("/radiology/items/{$item->id}/report")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Radiology/ReportForm')
                ->where('item.id', $item->id)
                ->where('item.status', 'performed')
                ->where('report', null));
    }

    public function test_cross_branch_items_and_reports_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B7.1' => ['view'], 'B7.2' => ['edit'], 'B7.3' => ['view', 'approve', 'edit']]);

        $other = $this->makeUser(); // different branch
        $item = $this->orderedItem($other, ['status' => 'performed']);
        TenantContext::set($other->company_id, $other->branch_id);
        $report = \App\Models\ImagingReport::factory()->create([
            'imaging_order_item_id' => $item->id, 'status' => 'final',
            'reported_by' => $other->id,
            'company_id' => $other->company_id, 'branch_id' => $other->branch_id,
        ]);

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($user)->post("/radiology/items/{$item->id}/perform")->assertNotFound();
        $this->actingAs($user)->get("/radiology/items/{$item->id}/report")->assertNotFound();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/approve")->assertNotFound();
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/amend",
            ['reason' => 'cross-tenant'])->assertNotFound();
    }

    public function test_validation_errors_surface_on_verbs(): void
    {
        $desk = $this->makeUser();
        $this->grant($desk, ['B7.2' => ['edit'], 'B7.3' => ['view', 'approve']]);
        $item = $this->orderedItem($desk);

        $this->actingAs($desk)->post("/radiology/items/{$item->id}/schedule", [])
            ->assertSessionHasErrors('scheduled_for');
        $this->actingAs($desk)->post("/radiology/items/{$item->id}/schedule", [
            'scheduled_for' => 'not a date at all',
        ])->assertSessionHasErrors('scheduled_for');

        // Reject demands a reason even with the right cap.
        TenantContext::set($desk->company_id, $desk->branch_id);
        $report = \App\Models\ImagingReport::factory()->create([
            'imaging_order_item_id' => $item->id, 'status' => 'final',
            'reported_by' => $this->makeUser()->id,
            'company_id' => $desk->company_id, 'branch_id' => $desk->branch_id,
        ]);
        $this->actingAs($desk)->post("/radiology/reports/{$report->id}/reject", [])
            ->assertSessionHasErrors('reason');
    }
}
