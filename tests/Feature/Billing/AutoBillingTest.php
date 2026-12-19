<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ServiceItem;
use App\Models\ServiceItemPrice;
use App\Models\User;
use App\Models\Visit;
use App\Services\ConsultationService;
use App\Services\VisitService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B9.2 — registration & consultation auto-billing. ONE service item
 *  per company carries each `billing_trigger` (A9.1); the armed item
 *  posts a `billing_tag`-stamped line onto the visit's invoice inside
 *  the check-in/consult transaction. The tag dedupes (a visit is
 *  billed once per event); unarmed = silent no-op. */
class AutoBillingTest extends TestCase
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

    protected function tenant(User $user): void
    {
        TenantContext::set($user->company_id, $user->branch_id);
    }

    protected function armed(User $user, string $trigger, float $price = 100): ServiceItem
    {
        $this->tenant($user);
        \Illuminate\Support\Facades\Auth::login($user);
        $item = ServiceItem::create([
            'code' => 'F'.fake()->unique()->numberBetween(100, 9999),
            'name' => ucfirst($trigger).' fee', 'active' => true,
            'display_order' => 0, 'billing_trigger' => $trigger,
        ]);
        if ($price > 0) {
            ServiceItemPrice::create([
                'service_item_id' => $item->id, 'price' => $price,
                'effective_from' => today()->subDay(), 'status' => 'approved',
                'approved_by' => $user->id, 'approved_at' => now(),
            ]);
        }

        return $item;
    }

    protected function checkIn(User $user): Visit
    {
        $this->tenant($user);

        return app(VisitService::class)->checkInWalkIn(
            Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ]), null, 'walk_in', null, $user);
    }

    /** Registration trigger fires inside check-in: the visit invoice
     *  appears with the tagged line at the tariff price. */
    public function test_registration_trigger_bills_at_check_in(): void
    {
        $user = $this->makeUser();
        $item = $this->armed($user, 'registration', 100);

        $visit = $this->checkIn($user);

        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        $line = $invoice->items()->sole();
        $this->assertEquals($item->id, $line->service_item_id);
        $this->assertEquals('registration', $line->billing_tag);
        $this->assertEquals(100.0, (float) $line->total);
        $this->assertEquals('unpaid', $invoice->status);
        $this->assertEquals('visit', $invoice->source_type);
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'create', 'module' => 'billing', 'page_key' => 'B9.2',
        ]);
    }

    /** Consult trigger fires at consultation start — and lands on the
     *  SAME visit invoice as the registration fee. */
    public function test_consult_trigger_bills_on_the_visit_invoice(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $consultItem = $this->armed($user, 'consult', 250);

        $visit = $this->checkIn($user);
        $service = app(VisitService::class);

        // triage → consultation chain (same shape as the consult tests)
        $t = $visit->currentToken('triage');
        $service->call($t, $user);
        $service->start($t->fresh(), $user);
        $service->complete($t->fresh(), $user);

        app(ConsultationService::class)
            ->startConsultation($visit->fresh()->currentToken('consultation'), $user);

        $invoice = Invoice::where('visit_id', $visit->id)->sole();
        $this->assertEquals(2, $invoice->items()->count());
        $consult = $invoice->items()->where('billing_tag', 'consult')->sole();
        $this->assertEquals($consultItem->id, $consult->service_item_id);
        $this->assertEquals(250.0, (float) $consult->total);
        $this->assertEquals(350.0, (float) $invoice->fresh()->total);
    }

    /** A re-fired event is a no-op — the tag dedupes (F-5 shape). */
    public function test_repeated_trigger_posts_once(): void
    {
        $user = $this->makeUser();
        $this->armed($user, 'registration', 100);
        $visit = $this->checkIn($user);

        $charges = app(\App\Services\ChargeService::class);
        $this->assertNull($charges->postAutoCharge($visit->fresh(), 'registration', $user));

        $this->assertEquals(1, Invoice::where('visit_id', $visit->id)->first()->items()->count());
    }

    /** Nothing armed → the hook is a silent no-op; no invoice appears. */
    public function test_unarmed_trigger_is_silent(): void
    {
        $user = $this->makeUser();
        $visit = $this->checkIn($user);

        $this->assertEquals(0, Invoice::where('visit_id', $visit->id)->count());
    }

    /** Category tariff wins over the generic fallback (F-2). */
    public function test_patient_category_tariff_prices_the_line(): void
    {
        $user = $this->makeUser();
        $this->tenant($user);
        \Illuminate\Support\Facades\Auth::login($user);
        $item = ServiceItem::create([
            'code' => 'REG', 'name' => 'Registration fee', 'active' => true,
            'display_order' => 0, 'billing_trigger' => 'registration',
        ]);
        ServiceItemPrice::create([
            'service_item_id' => $item->id, 'price' => 100,
            'effective_from' => today()->subDay(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);
        $category = \App\Models\PatientCategory::factory()->create(['company_id' => $user->company_id]);
        ServiceItemPrice::create([
            'service_item_id' => $item->id, 'patient_category_id' => $category->id,
            'price' => 60, 'effective_from' => today()->subDay(), 'status' => 'approved',
            'approved_by' => $user->id, 'approved_at' => now(),
        ]);

        $patient = Patient::factory()->create([
            'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            'patient_category_id' => $category->id,
        ]);
        $visit = app(VisitService::class)->checkInWalkIn($patient, null, 'walk_in', null, $user);

        $line = Invoice::where('visit_id', $visit->id)->sole()->items()->sole();
        $this->assertEquals(60.0, (float) $line->unit_price);
    }
}
