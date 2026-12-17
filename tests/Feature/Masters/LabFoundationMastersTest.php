<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\CollectionMethod;
use App\Models\Company;
use App\Models\LabReferenceRange;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\RejectionReason;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SpecimenContainer;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * B6 phase 0 — the result-side masters: A6.6 units, A6.8 containers,
 * A6.9 collection methods, A6.16 rejection reasons, A6.4 test
 * parameters (+ test map) and A6.5 reference ranges. The four
 * vocabulary masters run the shared battery generically; parameters
 * and ranges get dedicated coverage for their wiring + tenant edges.
 */
class LabFoundationMastersTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'password' => 'Str0ng!Passw0rd',
            'status' => 'active',
        ], $attrs));
    }

    protected function grant(User $user, string $pageKey, array $caps = ['view']): Role
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $company->id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id, 'company_id' => $company->id])->save();

        return $role;
    }

    /** The zero-extra masters, keyed by route slug. */
    protected function vocabularyMasters(): array
    {
        return [
            'units-of-measure' => [UnitOfMeasure::class, 'A6.6', []],
            'collection-methods' => [CollectionMethod::class, 'A6.9', []],
            'rejection-reasons' => [RejectionReason::class, 'A6.16', []],
            'specimen-containers' => [SpecimenContainer::class, 'A6.8', ['colour' => 'Grey top']],
        ];
    }

    public function test_guests_redirect_to_login(): void
    {
        foreach (array_keys($this->vocabularyMasters()
            + ['test-parameters' => null, 'reference-ranges' => null]) as $slug) {
            $this->get("/masters/{$slug}")->assertRedirect('/login');
        }
    }

    public function test_vocabulary_masters_enforce_their_page_keys(): void
    {
        foreach ($this->vocabularyMasters() as $slug => [$class, $pageKey, $extra]) {
            $user = $this->makeUser();
            $row = $class::factory()->create();
            $this->actingAs($user)->get("/masters/{$slug}")->assertForbidden();
            $this->actingAs($user)->post("/masters/{$slug}", [
                'code' => 'x1', 'name' => 'Nope', 'facility_ids' => [],
            ])->assertForbidden();
            $this->actingAs($user)->put("/masters/{$slug}/{$row->id}", [
                'code' => 'x1', 'name' => 'Nope',
            ])->assertForbidden();
            $this->actingAs($user)->patch("/masters/{$slug}/{$row->id}/status")->assertForbidden();
            $this->actingAs($user)->delete("/masters/{$slug}/{$row->id}")->assertForbidden();
            $this->actingAs($user)->get("/masters/{$slug}-export")->assertForbidden();
            $this->actingAs($user)->post("/masters/{$slug}-import", [])->assertForbidden();

            $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => $pageKey]);
        }
    }

    public function test_vocabulary_masters_crud_audit_and_restore(): void
    {
        foreach ($this->vocabularyMasters() as $slug => [$class, $pageKey, $extra]) {
            $user = $this->makeUser();
            $this->grant($user, $pageKey, ['view', 'create', 'edit', 'void']);

            // Create — common rules + the master's extras.
            $this->actingAs($user)->post("/masters/{$slug}", array_merge([
                'code' => 'x-1', 'name' => 'First', 'description' => 'd',
                'display_order' => 1, 'active' => true, 'facility_ids' => [],
            ], $extra))->assertSessionHasNoErrors();

            $row = $class::where('code', 'x-1')->firstOrFail();
            $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => $pageKey]);
            foreach ($extra as $k => $v) {
                $this->assertSame($v, $row->{$k});
            }

            // Duplicate code/name rejected inside the tenant.
            $this->actingAs($user)->post("/masters/{$slug}", array_merge([
                'code' => 'x-1', 'name' => 'First',
            ], $extra))->assertSessionHasErrors(['code', 'name']);

            // Update audits old → new.
            $this->actingAs($user)->put("/masters/{$slug}/{$row->id}", array_merge([
                'code' => 'x-1', 'name' => 'Renamed', 'active' => true, 'facility_ids' => [],
            ], $extra))->assertSessionHasNoErrors();

            $entry = AuditEntry::where('action', 'update')->where('page_key', $pageKey)->latest('id')->first();
            $this->assertSame('First', $entry->old_values['name']);
            $this->assertSame('Renamed', $entry->new_values['name']);

            // Status + soft delete + restore.
            $this->actingAs($user)->patch("/masters/{$slug}/{$row->id}/status");
            $this->assertFalse($row->fresh()->active);

            $this->actingAs($user)->delete("/masters/{$slug}/{$row->id}");
            $this->assertSoftDeleted($row);

            $this->actingAs($user)->patch("/masters/{$slug}/{$row->id}/restore");
            $this->assertNull($row->fresh()->deleted_at);
        }
    }

    public function test_vocabulary_masters_export_and_import(): void
    {
        foreach ($this->vocabularyMasters() as $slug => [$class, $pageKey, $extra]) {
            $user = $this->makeUser();
            $this->grant($user, $pageKey, ['view', 'create', 'export']);

            $class::factory()->create(['code' => 'ex-1', 'name' => 'Exported', 'company_id' => $user->company_id]);

            $response = $this->actingAs($user)->get("/masters/{$slug}-export");
            $response->assertOk();
            $this->assertStringContainsString('Exported', $response->streamedContent());
            $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => $pageKey]);

            // Import — dry run flags the bad row; commit refuses the file.
            $csv = "code,name\nim-ok,Imported\n,No code\n";
            $this->actingAs($user)->post("/masters/{$slug}-import", [
                'file' => UploadedFile::fake()->createWithContent('m.csv', $csv),
                'dry_run' => '1',
            ])->assertOk();

            $this->actingAs($user)->post("/masters/{$slug}-import", [
                'file' => UploadedFile::fake()->createWithContent('m.csv', $csv),
            ])->assertStatus(422);
            $this->assertDatabaseMissing($class::query()->getModel()->getTable(), ['code' => 'im-ok']);

            $this->actingAs($user)->post("/masters/{$slug}-import", [
                'file' => UploadedFile::fake()->createWithContent('m.csv', "code,name\nim-ok,Imported\n"),
            ])->assertOk()->assertJson(['imported' => 1]);

            $this->assertDatabaseHas('audit_entries', ['action' => 'import', 'page_key' => $pageKey]);
        }
    }

    // ---------------- A6.4 — test parameters ----------------

    protected function paramPayload(User $user, array $overrides = []): array
    {
        return array_merge([
            'code' => 'xglu', 'name' => 'Test Glucose',
            'value_type' => 'numeric',
            'unit_of_measure_id' => null,
            'options' => null,
            'lab_test_ids' => [],
            'facility_ids' => [],
            'active' => true,
        ], $overrides);
    }

    public function test_parameter_validates_value_type_and_select_options(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.4', ['view', 'create']);

        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['value_type' => 'boolean']))
            ->assertSessionHasErrors('value_type');

        // A select parameter must carry its choices.
        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['value_type' => 'select', 'options' => null]))
            ->assertSessionHasErrors('options');

        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['value_type' => 'select', 'options' => 'Negative;Positive']))
            ->assertSessionHasNoErrors();
        $this->assertSame(['Negative', 'Positive'],
            LabTestParameter::where('code', 'xglu')->firstOrFail()->optionList());
    }

    public function test_parameter_unit_must_stay_in_tenant(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.4', ['view', 'create']);

        $own = UnitOfMeasure::factory()->create(['company_id' => $user->company_id]);
        $foreign = UnitOfMeasure::factory()->create(); // other company

        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['unit_of_measure_id' => $foreign->id]))
            ->assertSessionHasErrors('unit_of_measure_id');

        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['unit_of_measure_id' => $own->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_parameter_maps_tests_in_picked_order_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.4', ['view', 'create', 'edit']);

        $t1 = LabTest::factory()->create(['company_id' => $user->company_id]);
        $t2 = LabTest::factory()->create(['company_id' => $user->company_id]);
        $foreign = LabTest::factory()->create();

        // Cross-tenant test is refused.
        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['lab_test_ids' => [$foreign->id]]))
            ->assertSessionHasErrors('lab_test_ids.0');

        // Picked order lands on the pivot as display_order.
        $this->actingAs($user)->post('/masters/test-parameters',
            $this->paramPayload($user, ['lab_test_ids' => [$t2->id, $t1->id]]))
            ->assertSessionHasNoErrors();

        $param = LabTestParameter::where('code', 'xglu')->firstOrFail();
        $this->assertSame([$t2->id, $t1->id], $param->labTests->pluck('id')->all());
        $this->assertSame(1, $param->labTests[0]->pivot->display_order);
        $this->assertSame(2, $param->labTests[1]->pivot->display_order);

        $entry = AuditEntry::where('action', 'create')->where('page_key', 'A6.4')->latest('id')->first();
        $this->assertContains($t1->name, $entry->new_values['lab_tests']);
        $this->assertContains($t2->name, $entry->new_values['lab_tests']);

        // Update re-syncs.
        $this->actingAs($user)->put("/masters/test-parameters/{$param->id}",
            $this->paramPayload($user, ['lab_test_ids' => [$t1->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$t1->id], $param->fresh()->labTests->pluck('id')->all());
    }

    public function test_parameter_in_use_cannot_be_deleted(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.4', ['view', 'void']);

        $param = LabTestParameter::factory()->create(['company_id' => $user->company_id]);
        $param->labTests()->sync([LabTest::factory()->create(['company_id' => $user->company_id])->id]);

        $this->actingAs($user)->delete("/masters/test-parameters/{$param->id}")
            ->assertSessionHasErrors('delete');
        $this->assertNull($param->fresh()->deleted_at);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'A6.4',
            'reason' => 'Delete refused: record is in use',
        ]);
    }

    // ---------------- A6.5 — reference ranges ----------------

    protected function rangePayload(User $user, array $overrides = []): array
    {
        return array_merge([
            'code' => 'xr-1', 'name' => 'X range',
            'lab_test_parameter_id' => null,
            'lab_test_id' => null, 'gender_id' => null,
            'age_min_days' => null, 'age_max_days' => null,
            'low' => 4.0, 'high' => 11.0,
            'critical_low' => 2.0, 'critical_high' => 30.0,
            'text_range' => null,
            'facility_ids' => [], 'active' => true,
        ], $overrides);
    }

    public function test_range_requires_an_in_tenant_parameter_and_test(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.5', ['view', 'create']);

        $param = LabTestParameter::factory()->create(['company_id' => $user->company_id]);
        $test = LabTest::factory()->create(['company_id' => $user->company_id]);
        $foreignParam = LabTestParameter::factory()->create();
        $foreignTest = LabTest::factory()->create();

        $this->actingAs($user)->post('/masters/reference-ranges',
            $this->rangePayload($user))
            ->assertSessionHasErrors('lab_test_parameter_id');

        $this->actingAs($user)->post('/masters/reference-ranges',
            $this->rangePayload($user, ['lab_test_parameter_id' => $foreignParam->id]))
            ->assertSessionHasErrors('lab_test_parameter_id');

        $this->actingAs($user)->post('/masters/reference-ranges',
            $this->rangePayload($user, [
                'lab_test_parameter_id' => $param->id, 'lab_test_id' => $foreignTest->id,
            ]))->assertSessionHasErrors('lab_test_id');

        $this->actingAs($user)->post('/masters/reference-ranges',
            $this->rangePayload($user, [
                'lab_test_parameter_id' => $param->id, 'lab_test_id' => $test->id,
            ]))->assertSessionHasNoErrors();
    }

    public function test_range_allows_one_sided_bands_and_labels_them(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.5', ['view', 'create']);

        $unit = UnitOfMeasure::factory()->create(['name' => 'mmol/L', 'company_id' => $user->company_id]);
        $param = LabTestParameter::factory()->create([
            'company_id' => $user->company_id, 'unit_of_measure_id' => $unit->id,
        ]);

        // low-only band (HDL ≥ 1.0 shape) must save.
        $this->actingAs($user)->post('/masters/reference-ranges',
            $this->rangePayload($user, [
                'lab_test_parameter_id' => $param->id, 'low' => 1.0, 'high' => null,
            ]))->assertSessionHasNoErrors();

        $range = LabReferenceRange::where('code', 'xr-1')->firstOrFail();
        $this->assertSame('≥ 1.0000 mmol/L', $range->label());

        // Row labels resolve for the grid.
        $response = $this->actingAs($user)->get('/masters/reference-ranges');
        $row = collect($response->viewData('page')['props']['rows'])->firstWhere('code', 'xr-1');
        $this->assertSame($param->name, $row['parameter']);
        $this->assertSame('— all tests', $row['lab_test']);
        $this->assertSame('Any age', $row['age_band']);
        $this->assertSame('≥ 1.0000 mmol/L', $row['range_label']);
    }

    // ---------------- A6.1 — lab test extras ----------------

    public function test_lab_test_carries_restricted_and_default_container(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A6.1', ['view', 'create']);

        $container = SpecimenContainer::factory()->create(['company_id' => $user->company_id]);
        $foreign = SpecimenContainer::factory()->create();

        $payload = [
            'code' => 'hiv', 'name' => 'HIV Serology',
            'restricted' => true, 'default_container_id' => $container->id,
            'facility_ids' => [], 'active' => true,
        ];

        $this->actingAs($user)->post('/masters/lab-tests',
            array_merge($payload, ['default_container_id' => $foreign->id]))
            ->assertSessionHasErrors('default_container_id');

        $this->actingAs($user)->post('/masters/lab-tests', $payload)->assertSessionHasNoErrors();

        $test = LabTest::where('code', 'hiv')->firstOrFail();
        $this->assertTrue($test->restricted);
        $this->assertSame($container->id, $test->default_container_id);
    }
}
