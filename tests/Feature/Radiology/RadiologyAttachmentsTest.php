<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingReport;
use App\Models\ImagingReportImage;
use App\Models\ImagingTest;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\ImagingReportService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** B7.4 attachments + B7.5 print + the chart read-back — the file
 *  allow-list/private-disk contract, print gated to approved versions
 *  with the C-5 banners, and the consult payload showing the report
 *  only once approved_at is stamped. */
class RadiologyAttachmentsTest extends TestCase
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
        $user->unsetRelation('primaryRole');

        return $role;
    }

    protected function colleague(User $user): User
    {
        $other = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $other->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();

        return $other;
    }

    protected function report(User $user, array $over = []): ImagingReport
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $item = ImagingOrderItem::factory()->create([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create([
                'company_id' => $user->company_id,
            ])->id,
            'status' => 'reported',
        ]);

        return ImagingReport::factory()->create(array_merge([
            'imaging_order_item_id' => $item->id, 'status' => 'final',
            'reported_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ], $over));
    }

    public function test_image_upload_download_detach_lifecycle(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B7.4' => ['view', 'create', 'edit']]);
        $report = $this->report($user);

        // Upload — allowed extension, file lands on the private disk.
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
            'image' => UploadedFile::fake()->image('cxr-plate.jpg'),
        ])->assertRedirect();

        $image = ImagingReportImage::sole();
        $this->assertSame('cxr-plate.jpg', $image->original_name);
        Storage::disk('local')->assertExists($image->path);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'page_key' => 'B7.4',
        ]);

        // Download — through the scoped route, never a public URL.
        $this->actingAs($user)->get("/radiology/images/{$image->id}")
            ->assertOk()
            ->assertHeader('content-disposition');

        // Detach — the row soft-deletes; the binary stays as evidence.
        $this->actingAs($user)->delete("/radiology/images/{$image->id}")
            ->assertRedirect();
        $this->assertSoftDeleted('imaging_report_images', ['id' => $image->id]);
        Storage::disk('local')->assertExists($image->path);
    }

    public function test_image_verbs_denied_without_b74_caps(): void
    {
        $user = $this->makeUser();
        $report = $this->report($user);
        TenantContext::set($user->company_id, $user->branch_id);
        $image = ImagingReportImage::factory()->create([
            'imaging_report_id' => $report->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
            'image' => UploadedFile::fake()->image('x.jpg'),
        ])->assertForbidden();
        $this->actingAs($user)->get("/radiology/images/{$image->id}")->assertForbidden();
        $this->actingAs($user)->delete("/radiology/images/{$image->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B7.4']);
    }

    public function test_image_upload_refuses_disallowed_extensions(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B7.4' => ['create']]);
        $report = $this->report($user);

        foreach (['evil.svg', 'evil.exe', 'evil.html'] as $name) {
            $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
                'image' => UploadedFile::fake()->create($name, 100),
            ])->assertSessionHasErrors('image');
        }
        $this->assertSame(0, ImagingReportImage::count());

        // A DICOM frame is on the allow-list.
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
            'image' => UploadedFile::fake()->create('series-1.dcm', 200, 'application/dicom'),
        ])->assertRedirect();
        $this->assertSame(1, ImagingReportImage::count());
    }

    /** `images[]` lands every file in one request — the batch is
     *  all-or-nothing: a bad extension refuses the whole set. */
    public function test_multi_image_upload_lands_the_whole_batch(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $this->grant($user, ['B7.4' => ['view', 'create']]);
        $report = $this->report($user);

        $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
            'images' => [
                UploadedFile::fake()->image('ap.jpg'),
                UploadedFile::fake()->image('lat.png'),
                UploadedFile::fake()->create('series.dcm', 100, 'application/dicom'),
            ],
        ])->assertRedirect();

        $this->assertSame(3, ImagingReportImage::count());
        foreach (['ap.jpg', 'lat.png', 'series.dcm'] as $name) {
            $this->assertDatabaseHas('imaging_report_images', ['original_name' => $name]);
        }
        foreach (ImagingReportImage::all() as $im) {
            Storage::disk('local')->assertExists($im->path);
        }

        // A bad file in the batch aborts everything.
        $this->actingAs($user)->post("/radiology/reports/{$report->id}/images", [
            'images' => [
                UploadedFile::fake()->image('fine.jpg'),
                UploadedFile::fake()->create('evil.svg', 50),
            ],
        ])->assertSessionHasErrors('images');
        $this->assertSame(3, ImagingReportImage::count()); // nothing new wrote
    }

    public function test_print_renders_approved_versions_only(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B7.5' => ['view']]);

        $draft = $this->report($user, ['status' => 'draft', 'approved_at' => null]);
        $unsigned = $this->report($user, ['status' => 'final', 'approved_at' => null]);
        $signed = $this->report($user, [
            'status' => 'final', 'impression' => 'No acute finding.',
            'approved_at' => now(), 'approved_by' => $user->id,
        ]);

        $this->actingAs($user)->get("/radiology/reports/{$draft->id}/print")->assertNotFound();
        $this->actingAs($user)->get("/radiology/reports/{$unsigned->id}/print")->assertNotFound();

        $this->withoutVite();
        $this->actingAs($user)->get("/radiology/reports/{$signed->id}/print")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Radiology/PrintReport')
                ->where('report.id', $signed->id)
                ->where('report.impression', 'No acute finding.')
                ->where('report.approved_by', $user->name));
    }

    public function test_print_denied_without_b75_and_cross_branch(): void
    {
        $user = $this->makeUser(); // no grant at all
        $signed = $this->report($user, ['approved_at' => now(), 'approved_by' => $user->id]);
        $this->actingAs($user)->get("/radiology/reports/{$signed->id}/print")->assertForbidden();

        $other = $this->makeUser();
        $this->grant($other, ['B7.5' => ['view']]);
        $foreign = $this->report($other, ['approved_at' => now(), 'approved_by' => $other->id]);

        TenantContext::set($user->company_id, $user->branch_id);
        $this->actingAs($other)->get("/radiology/reports/{$signed->id}/print")->assertNotFound();
    }

    public function test_amended_chain_prints_both_banners(): void
    {
        $reporter = $this->makeUser();
        $approver = $this->colleague($reporter);
        $this->grant($approver, ['B7.5' => ['view']]);
        $service = app(ImagingReportService::class);

        $v1 = $this->report($reporter, [
            'status' => 'final', 'impression' => 'Clear chest.',
            'approved_at' => now(), 'approved_by' => $approver->id,
        ]);
        $v2 = $service->amend($v1, 'missed rib fracture', $reporter);
        $service->finalize($v2->fresh(), $reporter);
        $service->approve($v2->fresh(), $approver);

        $this->withoutVite();
        // The superseded version announces it.
        $this->actingAs($approver)->get("/radiology/reports/{$v1->id}/print")
            ->assertInertia(fn ($page) => $page
                ->where('report.superseded_by_version', 2));
        // The amendment announces what it supersedes + why.
        $this->actingAs($approver)->get("/radiology/reports/{$v2->id}/print")
            ->assertInertia(fn ($page) => $page
                ->where('report.amends_version', 1)
                ->where('report.amendment_reason', 'missed rib fracture'));
    }

    public function test_chart_read_back_shows_report_only_when_approved(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B5.2' => ['view']]);
        $visit = $this->consulting($user);
        $encounter = $visit->encounters->first();
        TenantContext::set($user->company_id, $user->branch_id);

        $item = ImagingOrderItem::factory()->create([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'encounter_id' => $encounter->id, 'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create([
                'company_id' => $user->company_id,
            ])->id,
            'status' => 'reported',
        ]);
        $report = ImagingReport::factory()->create([
            'imaging_order_item_id' => $item->id, 'status' => 'final',
            'impression' => 'Consolidation, right lower lobe.',
            'reported_by' => $user->id,
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
        ]);

        $this->withoutVite();
        // Unsigned final — the chart sees the status, not the body.
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.imaging_orders.0.items.0.report', null));

        // Signed — the impression reaches the chart.
        $report->forceFill(['approved_at' => now(), 'approved_by' => $user->id])->save();
        $this->actingAs($user)->get("/visits/{$visit->id}/consult")
            ->assertInertia(fn ($page) => $page
                ->where('encounter.imaging_orders.0.items.0.report.impression',
                    'Consolidation, right lower lobe.')
                ->where('encounter.imaging_orders.0.items.0.report.approved_by', $user->name));
    }

    protected function consulting(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $service = app(VisitService::class);

        $visit = $service->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);

        $t = $this->callAtReception($visit, $user);
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        return $visit->fresh();
    }
}
