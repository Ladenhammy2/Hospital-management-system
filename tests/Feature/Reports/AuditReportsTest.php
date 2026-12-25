<?php

namespace Tests\Feature\Reports;

use App\Models\AuditEntry;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\AuditReportService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B14.12 — Audit consolidation: explicit tenant scoping (the model
 *  has no tenant traits), action pivot + module×action matrix, the
 *  denied and export registers, per-user activity, hotspots, caps. */
class AuditReportsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        $this->actor = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $this->actor->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function makeUser(array $caps = []): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();

        if ($caps) {
            $role = new Role;
            $role->forceFill([
                'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
                'data_scope' => 'facility', 'active' => true, 'company_id' => $this->company->id,
            ]);
            $role->save();
            foreach ($caps as $key => $list) {
                RolePermission::create(array_merge(
                    ['role_id' => $role->id, 'page_key' => $key],
                    collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                        ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $list)])->all()
                ));
            }
            $user->forceFill(['primary_role_id' => $role->id])->save();
        }

        return $user;
    }

    protected function entry(array $attrs = []): AuditEntry
    {
        return AuditEntry::create(array_merge([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->actor->id,
            'module' => 'reporting',
            'page_key' => 'B14.1',
            'action' => 'view',
            'ip' => '127.0.0.1',
            'created_at' => now()->toDateTimeString(),
            'entry_hash' => hash('sha256', fake()->unique()->uuid()),
        ], $attrs));
    }

    protected function seedActivity(): void
    {
        $today = now()->format('Y-m-d').' 10:00:00';
        $other = User::factory()->create();
        $other->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();

        $this->entry(['action' => 'view', 'module' => 'patients', 'page_key' => 'B1.3', 'created_at' => $today]);
        $this->entry(['action' => 'view', 'module' => 'patients', 'page_key' => 'B1.3', 'created_at' => $today]);
        $this->entry(['action' => 'create', 'module' => 'patients', 'page_key' => 'B1.3',
            'record_type' => 'App\Models\Patient', 'record_id' => 9, 'created_at' => $today]);
        $this->entry(['action' => 'update', 'module' => 'patients', 'page_key' => 'B1.3',
            'record_type' => 'App\Models\Patient', 'record_id' => 9, 'created_at' => $today]);
        $this->entry(['action' => 'denied', 'module' => 'security', 'page_key' => 'A1.3',
            'reason' => 'Tried to grant un-held capability', 'user_id' => $other->id, 'created_at' => $today]);
        $this->entry(['action' => 'export', 'module' => 'reporting', 'page_key' => 'B14.2',
            'user_id' => $other->id, 'created_at' => $today]);

        // Outside the window — excluded.
        $this->entry(['action' => 'denied', 'page_key' => 'OLD', 'created_at' => now()->subMonths(3)->toDateTimeString()]);
    }

    // --------------------------------------------------------------

    public function test_view_and_export_caps_gate_routes(): void
    {
        $bare = $this->makeUser();
        $viewer = $this->makeUser(['B14.12' => ['view']]);
        $exporter = $this->makeUser(['B14.12' => ['export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($bare)->get('/reports/audit')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/audit')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/AuditReports'));

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/audit-export')->assertForbidden();

        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($exporter)->get('/reports/audit-export');
        $r->assertOk();
        $this->assertStringContainsString('text/csv', $r->headers->get('content-type'));
    }

    public function test_aggregation_pivots_and_summary(): void
    {
        $this->seedActivity();

        $r = app(AuditReportService::class)->report(today()->toDateString(), today()->toDateString());
        $s = $r['summary'];

        $this->assertSame(6, $s['entries']);              // the old entry excluded
        $this->assertSame(2, $s['users']);
        $this->assertSame(1, $s['denied']);
        $this->assertSame(1, $s['exports']);
        $this->assertSame(2, $s['mutations']);            // create + update
        $this->assertSame(3, $s['page_keys']);            // B1.3, A1.3, B14.2

        $byAction = collect($r['byAction'])->keyBy('action');
        $this->assertSame(2, $byAction['view']['count']);
        $this->assertSame(1, $byAction['denied']['count']);

        $patients = collect($r['matrix'])->firstWhere('module', 'patients');
        $this->assertSame(4, $patients['total']);
        $this->assertSame(2, $patients['counts']['view']);
        $this->assertSame(1, $patients['counts']['create']);
        $this->assertSame(1, $patients['counts']['update']);
        $this->assertSame(0, $patients['counts']['denied'] ?? 0);
    }

    public function test_denied_and_export_registers(): void
    {
        $this->seedActivity();

        $r = app(AuditReportService::class)->report(today()->toDateString(), today()->toDateString());

        $this->assertCount(1, $r['denied']);
        $d = $r['denied'][0];
        $this->assertSame('A1.3', $d['page_key']);
        $this->assertSame('Tried to grant un-held capability', $d['reason']);
        $this->assertSame('127.0.0.1', $d['ip']);
        $this->assertNotSame('system', $d['user']);

        $this->assertCount(1, $r['exports']);
        $this->assertSame('B14.2', $r['exports'][0]['page_key']);
    }

    public function test_by_user_and_hotspots(): void
    {
        $this->seedActivity();

        $r = app(AuditReportService::class)->report(today()->toDateString(), today()->toDateString());

        $this->assertSame(2, count($r['byUser']));
        $top = $r['byUser'][0];                              // actor has 4 entries, all in patients
        $this->assertSame(4, $top['entries']);
        $this->assertSame(1, $top['modules']);
        $this->assertStringContainsString('view', $top['actions']);

        $hot = collect($r['hotspots'])->firstWhere('record', 'Patient');
        $this->assertSame(2, $hot['entries']);               // create + update on record 9
        $this->assertSame(1, $hot['records']);
    }

    public function test_foreign_branch_entries_invisible(): void
    {
        $this->seedActivity();

        $otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        $otherCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $this->entry(['action' => 'denied', 'branch_id' => $otherBranch->id, 'page_key' => 'X1']);
        $this->entry(['action' => 'denied', 'company_id' => $otherCompany->id,
            'branch_id' => $foreignBranch->id, 'page_key' => 'X2']);

        $r = app(AuditReportService::class)->report(today()->toDateString(), today()->toDateString());

        $this->assertSame(6, $r['summary']['entries']);
        $this->assertSame(1, $r['summary']['denied']);
    }

    public function test_view_and_export_are_audited(): void
    {
        $viewer = $this->makeUser(['B14.12' => ['view', 'export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/audit')->assertOk();

        TenantContext::set($this->company->id, $this->branch->id);
        $this->actingAs($viewer)->get('/reports/audit-export')->assertOk();

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'B14.12']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'B14.12']);
    }

    public function test_export_csv_shape(): void
    {
        $this->seedActivity();
        $exporter = $this->makeUser(['B14.12' => ['export']]);

        TenantContext::set($this->company->id, $this->branch->id);
        $r = $this->actingAs($exporter)->get('/reports/audit-export');
        $body = $r->streamedContent();

        $this->assertStringContainsString('--- SUMMARY ---', $body);
        $this->assertStringContainsString('--- DENIED ATTEMPTS ---', $body);
        $this->assertStringContainsString('Tried to grant un-held capability', $body);
        $this->assertStringContainsString('--- MODULE x ACTION ---', $body);
    }
}
