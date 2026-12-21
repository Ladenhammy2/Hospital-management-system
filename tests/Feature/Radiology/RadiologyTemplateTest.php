<?php

namespace Tests\Feature\Radiology;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ImagingModality;
use App\Models\ImagingOrder;
use App\Models\ImagingOrderItem;
use App\Models\ImagingReportTemplate;
use App\Models\ImagingTest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A7.4 — report templates: the shared-master CRUD behind its own
 *  page caps, and the report desk's picker feed — branch-visible
 *  templates for the study's modality plus the generic set. */
class RadiologyTemplateTest extends TestCase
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

    public function test_master_crud_behind_a74_caps(): void
    {
        $user = $this->makeUser();

        // No cap — nothing.
        $this->actingAs($user)->get('/masters/imaging-report-templates')->assertForbidden();
        $this->actingAs($user)->post('/masters/imaging-report-templates', [
            'code' => 'cxr-norm', 'name' => 'CXR normal',
        ])->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A7.4']);

        $this->grant($user, ['A7.4' => ['view', 'create', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);
        $modality = ImagingModality::factory()->create(['company_id' => $user->company_id]);

        $this->withoutVite();
        $this->actingAs($user)->get('/masters/imaging-report-templates')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Masters/ImagingReportTemplates'));

        $this->actingAs($user)->post('/masters/imaging-report-templates', [
            'code' => 'cxr-norm', 'name' => 'CXR normal',
            'imaging_modality_id' => $modality->id,
            'findings_template' => 'Lungs clear.', 'impression_template' => 'Normal.',
        ])->assertRedirect();

        $tpl = ImagingReportTemplate::sole();
        $this->assertSame($modality->id, $tpl->imaging_modality_id);
        $this->assertSame('Lungs clear.', $tpl->findings_template);
        // Blank display_order coalesces to the column default — the
        // shared NOT NULL column can't carry an explicit null.
        $this->assertSame(0, $tpl->display_order);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A7.4']);

        // Company-unique code/name enforced by the shared rules.
        $this->actingAs($user)->post('/masters/imaging-report-templates', [
            'code' => 'cxr-norm', 'name' => 'CXR normal',
        ])->assertSessionHasErrors(['code', 'name']);
    }

    public function test_report_desk_feeds_modality_and_branch_scoped_templates(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['B7.3' => ['view']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $xray = ImagingModality::factory()->create(['company_id' => $user->company_id, 'name' => 'X-ray']);
        $ct = ImagingModality::factory()->create(['company_id' => $user->company_id, 'name' => 'CT']);

        $generic = ImagingReportTemplate::factory()->create([
            'company_id' => $user->company_id, 'name' => 'Generic normal',
        ]);
        $chestTpl = ImagingReportTemplate::factory()->create([
            'company_id' => $user->company_id, 'name' => 'CXR normal',
            'imaging_modality_id' => $xray->id,
        ]);
        ImagingReportTemplate::factory()->create([ // wrong modality
            'company_id' => $user->company_id, 'name' => 'CT head',
            'imaging_modality_id' => $ct->id,
        ]);
        ImagingReportTemplate::factory()->create([ // inactive — never offered
            'company_id' => $user->company_id, 'name' => 'Retired',
            'imaging_modality_id' => $xray->id, 'active' => false,
        ]);
        $foreignBranchTpl = ImagingReportTemplate::factory()->create([ // other branch's
            'company_id' => $user->company_id, 'name' => 'Site B only',
            'imaging_modality_id' => $xray->id,
        ]);
        $foreignBranchTpl->facilities()->sync([Branch::factory()->create(['company_id' => $user->company_id])->id]);

        $item = ImagingOrderItem::factory()->create([
            'imaging_order_id' => ImagingOrder::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
                'ordered_by' => $user->id,
            ])->id,
            'imaging_test_id' => ImagingTest::factory()->create([
                'company_id' => $user->company_id, 'imaging_modality_id' => $xray->id,
            ])->id,
            'status' => 'performed',
        ]);

        $this->withoutVite();
        $this->actingAs($user)->get("/radiology/items/{$item->id}/report")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('templates', 2)
                // display_order 0 ties → name sort: 'CXR normal' first.
                ->where('templates.0.id', $chestTpl->id)
                ->where('templates.0.findings', $chestTpl->findings_template)
                ->where('templates.1.id', $generic->id));
    }
}
