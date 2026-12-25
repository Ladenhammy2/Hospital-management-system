<?php

namespace Tests\Feature\Operations;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\QueueToken;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServicePoint;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorCategory;
use App\Models\Visit;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A10 items 1–3 — vendor categories (A10.7), queue/token lane
 *  config over the fixed SERVICE_POINTS vocabulary (A10.2), and the
 *  physical service-point desks calls stamp (A10.3). */
class VendorAndQueueConfigTest extends TestCase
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
        $user->refresh();

        return $role;
    }

    protected function queueVisit(User $user): Visit
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', 'test complaint', $user);
    }

    // ---------------- A10.7 — vendor categories ----------------

    public function test_vendor_category_crud_and_supplier_link(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post('/masters/vendor-categories', [
            'name' => 'Pharmaceuticals',
        ])->assertForbidden();

        $this->grant($user, [
            'A10.7' => ['view', 'create', 'edit', 'void'],
            'A8.14' => ['view', 'create', 'edit', 'void'],
        ]);

        $this->actingAs($user)->post('/masters/vendor-categories', [
            'name' => 'Pharmaceuticals', 'description' => 'Drug wholesalers',
        ])->assertRedirect();

        $cat = VendorCategory::sole();
        $this->assertStringStartsWith('VC', $cat->code); // D-10 auto-code
        $this->assertSame($user->company_id, $cat->company_id);

        // The supplier form takes the category.
        $this->actingAs($user)->post('/masters/suppliers', [
            'name' => 'Medipharm Ltd', 'vendor_category_id' => $cat->id,
        ])->assertRedirect();
        $this->assertSame($cat->id, Supplier::sole()->vendor_category_id);

        // Another company's category can't be cited.
        $foreign = VendorCategory::create(['code' => 'X1', 'name' => 'Foreign']);
        $foreign->forceFill([
            'company_id' => Company::firstOrCreate(['code' => 'OTH'],
                ['name' => 'Other Co', 'is_active' => true])->id,
        ])->save();
        $this->actingAs($user)->post('/masters/suppliers', [
            'name' => 'Bad Co', 'vendor_category_id' => $foreign->id,
        ])->assertSessionHasErrors('vendor_category_id');

        // A category suppliers cite refuses delete (D-7).
        $this->actingAs($user)->delete("/masters/vendor-categories/{$cat->id}")
            ->assertSessionHasErrors();
        $this->assertNull($cat->fresh()->deleted_at);

        // Free category deletes; the listing renders.
        $empty = VendorCategory::create([
            'company_id' => $user->company_id, 'code' => 'EQP', 'name' => 'Equipment',
        ]);
        $this->actingAs($user)->delete("/masters/vendor-categories/{$empty->id}")
            ->assertSessionDoesntHaveErrors();
        $this->actingAs($user)->get('/masters/vendor-categories')->assertOk();
    }

    // ---------------- A10.2 — queue lane config ----------------

    public function test_queue_point_config_updates_label_and_prefix(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get('/settings/queue-points')->assertForbidden();

        $this->grant($user, ['A10.2' => ['view', 'edit']]);
        $this->actingAs($user)->get('/settings/queue-points')->assertOk();

        $this->actingAs($user)->put('/settings/queue-points/triage', [
            'label' => 'Vitals station', 'enabled' => true, 'prefix' => 'V',
        ])->assertSessionDoesntHaveErrors();

        $config = QueueToken::pointConfig($user->company_id);
        $this->assertSame('Vitals station', $config['triage']['label']);
        $this->assertSame('V', $config['triage']['prefix']);

        // The token label itself follows the configured prefix.
        $visit = $this->queueVisit($user);
        $triage = $this->callAtReception($visit, $user);
        $this->assertStringStartsWith('V-', $triage->label());

        // Unknown point 404s; another company's config is unaffected.
        $this->actingAs($user)->put('/settings/queue-points/morgue', [
            'label' => 'Nope', 'prefix' => 'M',
        ])->assertNotFound();
        $other = Company::firstOrCreate(['code' => 'OTH2'], ['name' => 'Other', 'is_active' => true]);
        $this->assertSame('Triage', QueueToken::pointLabel('triage', $other->id));
    }

    public function test_reception_lane_is_structural(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.2' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->put('/settings/queue-points/reception', [
            'label' => 'Front desk', 'enabled' => false, 'prefix' => 'Q',
        ])->assertSessionHasErrors('enabled');
        $this->assertTrue(QueueToken::pointEnabled('reception', $user->company_id));
    }

    public function test_disabled_lane_refuses_tokens_and_hides_from_desk(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.2' => ['view', 'edit'], 'B3.2' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->put('/settings/queue-points/consultation', [
            'label' => 'Consultation', 'enabled' => false, 'prefix' => 'C',
        ])->assertSessionDoesntHaveErrors();
        $this->assertFalse(QueueToken::pointEnabled('consultation', $user->company_id));

        // issueToken refuses the closed lane.
        $visit = $this->queueVisit($user);
        try {
            app(VisitService::class)->issueToken($visit, 'consultation');
            $this->fail('disabled lane minted a token');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('service_point', $e->errors());
        }

        // The desk no longer offers it and refuses a direct call there.
        $props = $this->actingAs($user)->get('/visits/queue')->assertOk()
            ->viewData('page')['props'];
        $this->assertNotContains('consultation', collect($props['servicePoints'])->pluck('key'));

        $this->actingAs($user)->post('/visits/queue/call-next', [
            'service_point' => 'consultation',
        ])->assertSessionHasErrors('service_point');
    }

    public function test_lane_with_live_tokens_refuses_disable(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.2' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        $visit = $this->queueVisit($user);
        $this->callAtReception($visit, $user); // mints a waiting triage token

        $this->actingAs($user)->put('/settings/queue-points/triage', [
            'label' => 'Triage', 'enabled' => false, 'prefix' => 'T',
        ])->assertSessionHasErrors('enabled');

        // Clear the lane — disabling then lands.
        QueueToken::where('service_point', 'triage')->update(['status' => 'done', 'done_at' => now()]);
        $this->actingAs($user)->put('/settings/queue-points/triage', [
            'label' => 'Triage', 'enabled' => false, 'prefix' => 'T',
        ])->assertSessionDoesntHaveErrors();
    }

    // ---------------- A10.3 — service-point desks ----------------

    public function test_service_point_crud_and_call_stamp(): void
    {
        $user = $this->makeUser();
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->post('/masters/service-points', [
            'branch_id' => $user->branch_id, 'point' => 'reception',
            'code' => 'RC-1', 'name' => 'Reception desk 1',
        ])->assertForbidden();

        $this->grant($user, ['A10.3' => ['view', 'create', 'edit', 'void'], 'B3.2' => ['view', 'edit']]);

        $this->actingAs($user)->post('/masters/service-points', [
            'branch_id' => $user->branch_id, 'point' => 'reception',
            'code' => 'RC-1', 'name' => 'Reception desk 1',
        ])->assertRedirect();

        $desk = ServicePoint::sole();
        $this->assertSame('reception', $desk->point);
        $this->assertSame($user->branch_id, $desk->branch_id);

        // Code unique per branch, not per company.
        $this->actingAs($user)->post('/masters/service-points', [
            'branch_id' => $user->branch_id, 'point' => 'triage',
            'code' => 'RC-1', 'name' => 'Triage desk',
        ])->assertSessionHasErrors('code');

        // The desk stamps onto the token it calls.
        $visit = $this->queueVisit($user);
        $this->actingAs($user)->post('/visits/queue/call-next', [
            'service_point' => 'reception', 'counter_id' => $desk->id,
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame($desk->id, $visit->fresh()->currentToken('reception')->counter_id);

        // A desk that has called refuses delete.
        $this->actingAs($user)->delete("/masters/service-points/{$desk->id}")
            ->assertSessionHasErrors();
        $this->assertNull($desk->fresh()->deleted_at);
    }

    public function test_counter_must_serve_the_lane_and_facility(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.3' => ['view', 'create', 'edit', 'void'], 'B3.2' => ['view', 'edit']]);
        TenantContext::set($user->company_id, $user->branch_id);

        // A triage desk can't announce a reception call.
        $triageDesk = ServicePoint::create([
            'branch_id' => $user->branch_id, 'point' => 'triage',
            'code' => 'TR-1', 'name' => 'Triage room 1',
        ]);
        $visit = $this->queueVisit($user);
        $this->actingAs($user)->post("/visits/queue/tokens/"
            .$visit->fresh()->currentToken('reception')->id.'/call', [
            'counter_id' => $triageDesk->id,
        ])->assertSessionHasErrors('counter_id');

        // Nor can a desk at another facility.
        $otherBranch = Branch::factory()->create(['company_id' => $user->company_id]);
        $foreign = ServicePoint::create([
            'point' => 'reception', 'code' => 'RC-9', 'name' => 'Remote desk',
        ]);
        $foreign->forceFill(['branch_id' => $otherBranch->id])->save();
        $this->actingAs($user)->post("/visits/queue/tokens/"
            .$visit->fresh()->currentToken('reception')->id.'/call', [
            'counter_id' => $foreign->id,
        ])->assertSessionHasErrors('counter_id');

        // Calling without a desk still works — counters are optional.
        $this->actingAs($user)->post("/visits/queue/tokens/"
            .$visit->fresh()->currentToken('reception')->id.'/call')
            ->assertSessionDoesntHaveErrors();
        $this->assertNull($visit->fresh()->currentToken('reception')->counter_id);
    }
}
