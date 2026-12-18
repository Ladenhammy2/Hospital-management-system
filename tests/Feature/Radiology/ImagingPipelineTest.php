<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingReport;
use App\Models\ImagingTest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ImagingReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B7.1–B7.3 service battery — the radiology pipeline's write verbs:
 *  schedule → perform → dictate → submit → approve, with the SoD
 *  second signature (Z-4, B7.3S override), the C-5 amendment chain,
 *  rejection bounce, and the parent-order rollup at every hop. */
class ImagingPipelineTest extends TestCase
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

        return $role;
    }

    /** An ordered study line under the user's branch, TenantContext set. */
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

    private function svc(): ImagingReportService
    {
        return app(ImagingReportService::class);
    }

    private function performedItem(User $user): ImagingOrderItem
    {
        $item = $this->orderedItem($user);
        $this->svc()->schedule($item, '+1 hour', $user);

        return $this->svc()->perform($item->fresh(), null, $user);
    }

    private function finalReport(User $user): array
    {
        $item = $this->performedItem($user);
        $report = $this->svc()->enter($item, [
            'findings' => 'No acute bony abnormality.',
            'impression' => 'Normal study.',
        ], $user);
        $this->svc()->finalize($report, $user);

        return [$item->fresh(), $report->fresh()];
    }

    public function test_full_pipeline_reaches_approved_and_rolls_the_order_up(): void
    {
        $user = $this->makeUser();
        $approver = $this->makeUser();
        $item = $this->orderedItem($user);

        $item = $this->svc()->schedule($item, '+2 hours', $user);
        $this->assertSame('scheduled', $item->status);
        $this->assertSame($user->id, $item->scheduled_by);
        $this->assertSame('in_progress', $item->order->fresh()->status);

        $item = $this->svc()->perform($item, 'supine, breath-hold', $user);
        $this->assertSame('performed', $item->status);
        $this->assertSame($user->id, $item->performed_by);       // C-9
        $this->assertNotNull($item->performed_at);
        $this->assertSame('supine, breath-hold', $item->perform_note);

        $report = $this->svc()->enter($item, [
            'technique' => 'PA + lateral views',
            'findings' => 'Lungs clear.',
            'impression' => 'Normal chest.',
        ], $user);
        $this->assertSame('draft', $report->status);
        $this->assertSame(1, $report->version);
        $this->assertSame($user->id, $report->reported_by);      // C-9
        $this->assertSame('performed', $item->fresh()->status); // draft doesn't move the line

        $report = $this->svc()->finalize($report, $user);
        $this->assertSame('final', $report->status);
        $this->assertSame('reported', $item->fresh()->status);

        $report = $this->svc()->approve($report, $approver);
        $this->assertTrue($report->isApproved());
        $this->assertSame($approver->id, $report->approved_by);  // C-9
        $this->assertSame('approved', $item->fresh()->status);
        $this->assertSame('completed', $item->order->fresh()->status);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'module' => 'radiology', 'page_key' => 'B7.3',
            'record_type' => ImagingReport::class,
        ]);
    }

    public function test_walk_in_perform_skips_the_booking_lane(): void
    {
        $user = $this->makeUser();
        $item = $this->svc()->perform($this->orderedItem($user), 'walk-in STAT', $user);

        $this->assertSame('performed', $item->status);
        $this->assertNotNull($item->scheduled_for); // implicit slot stamped
        $this->assertSame($user->id, $item->performed_by);
    }

    public function test_unschedule_and_reschedule_audit_the_slot(): void
    {
        $user = $this->makeUser();
        $item = $this->svc()->schedule($this->orderedItem($user), '+1 hour', $user);

        $item = $this->svc()->schedule($item, '+3 hours', $user); // reschedule
        $this->assertSame('scheduled', $item->status);

        $item = $this->svc()->unschedule($item, $user, 'scanner down');
        $this->assertSame('ordered', $item->status);
        $this->assertNull($item->scheduled_for);

        // An unbooked line has nothing to drop.
        $this->expectException(ValidationException::class);
        $this->svc()->unschedule($item, $user, null);
    }

    public function test_schedule_and_perform_refuse_lines_past_the_desk(): void
    {
        $user = $this->makeUser();
        [$item] = $this->finalReport($user);

        try {
            $this->svc()->schedule($item, '+1 hour', $user);
            $this->fail('schedule accepted a reported line');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('item', $e->errors());
        }
        try {
            $this->svc()->perform($item, null, $user);
            $this->fail('perform accepted a reported line');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('item', $e->errors());
        }
    }

    public function test_sod_blocks_self_approval_and_b73s_overrides(): void
    {
        $reporter = $this->makeUser();
        $this->grant($reporter, ['B7.3' => ['create', 'edit']]);
        [, $report] = $this->finalReport($reporter);

        try {
            $this->svc()->approve($report, $reporter);
            $this->fail('reporter approved their own dictation');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('second signature', $e->errors()['report'][0]);
        }

        // The B7.3S override lets the same radiologist self-approve.
        $solo = $this->makeUser();
        $this->grant($solo, ['B7.3' => ['create', 'edit', 'approve'], 'B7.3S' => ['approve']]);
        [, $soloReport] = $this->finalReport($solo);
        $approved = $this->svc()->approve($soloReport, $solo);
        $this->assertTrue($approved->isApproved());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'module' => 'radiology',
            'record_type' => ImagingReport::class,
        ]);
    }

    public function test_reject_bounces_to_draft_with_reason(): void
    {
        $user = $this->makeUser();
        $approver = $this->makeUser();
        [$item, $report] = $this->finalReport($user);

        try {
            $this->svc()->reject($report, '  ', $approver);
            $this->fail('empty rejection reason accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $report = $this->svc()->reject($report, 'missing lateral views — redictate', $approver);
        $this->assertSame('draft', $report->status);
        $this->assertSame('missing lateral views — redictate', $report->rejected_reason);
        $this->assertSame('performed', $item->fresh()->status);

        // The author re-dictates on the same version.
        $report = $this->svc()->enter($item->fresh(), [
            'findings' => 'Lateral views reviewed — clear.', 'impression' => 'Normal.',
        ], $user);
        $this->assertSame(1, $report->version);
        $this->assertNull($report->rejected_reason);
    }

    public function test_amend_preserves_the_approved_version_and_chains(): void
    {
        $reporter = $this->makeUser();
        $approver = $this->makeUser();
        [$item, $report] = $this->finalReport($reporter);
        $report = $this->svc()->approve($report, $approver);

        try {
            $this->svc()->amend($report, '', $reporter);
            $this->fail('amendment without a reason accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $v2 = $this->svc()->amend($report, 'wrong laterality in impression', $reporter);
        $this->assertSame(2, $v2->version);
        $this->assertSame($report->id, $v2->amends_id);
        $this->assertSame('draft', $v2->status);
        $this->assertSame('amended', $report->fresh()->status);
        $this->assertSame('Normal study.', $v2->impression); // carried forward for editing
        $this->assertSame('reported', $item->fresh()->status); // correction in flight

        // v2 must finalize + be re-approved before the line completes.
        $this->svc()->finalize($v2, $reporter);
        $v2 = $this->svc()->approve($v2->fresh(), $approver);
        $this->assertTrue($v2->isApproved());
        $this->assertSame('approved', $item->fresh()->status);
        $this->assertSame('completed', $item->order->fresh()->status);
    }

    public function test_draft_ownership_and_finalize_guards(): void
    {
        $dictator = $this->makeUser();
        $other = $this->makeUser();
        $item = $this->performedItem($dictator);

        $report = $this->svc()->enter($item, ['findings' => 'WIP'], $dictator);

        // Another radiologist cannot touch the draft.
        try {
            $this->svc()->enter($item->fresh(), ['findings' => 'hijack'], $other);
            $this->fail('foreign draft rewrite accepted');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($dictator->name, $e->errors()['report'][0]);
        }

        // Or submit it.
        try {
            $this->svc()->finalize($report, $other);
            $this->fail('foreign finalize accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('report', $e->errors());
        }

        // Impression is mandatory at submission.
        try {
            $this->svc()->finalize($report, $dictator);
            $this->fail('impression-less report submitted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('impression', $e->errors());
        }
    }

    public function test_empty_report_and_double_approval_refused(): void
    {
        $user = $this->makeUser();
        $item = $this->performedItem($user);

        try {
            $this->svc()->enter($item, ['findings' => '', 'impression' => ''], $user);
            $this->fail('empty report accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('findings', $e->errors());
        }

        $report = $this->svc()->enter($item, ['impression' => 'Normal.'], $user);
        $this->svc()->finalize($report, $user);
        $approver = $this->makeUser();
        $report = $this->svc()->approve($report->fresh(), $approver);

        try {
            $this->svc()->approve($report, $approver);
            $this->fail('double approval accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('report', $e->errors());
        }
    }

    public function test_version_uniqueness_backstop_holds(): void
    {
        $user = $this->makeUser();
        $item = $this->performedItem($user);
        $report = $this->svc()->enter($item, ['impression' => 'x'], $user);

        $this->expectException(\Throwable::class);
        ImagingReport::create([
            'imaging_order_item_id' => $item->id, 'version' => $report->version,
            'status' => 'draft', 'reported_by' => $user->id, 'reported_at' => now(),
        ]);
    }
}
