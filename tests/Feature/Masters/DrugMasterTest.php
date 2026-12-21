<?php

namespace Tests\Feature\Masters;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\PatientCategory;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A8.3 — drug master with the merged A8.24 price fields on the
 *  same form: optional price posts an effective-dated DrugPrice row
 *  (category-scoped, dated), pending unless the actor holds A8.24S. */
class DrugMasterTest extends TestCase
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

    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'TST-500',
            'name' => 'Test Drug 500mg',
            'description' => '',
            'display_order' => 0,
            'active' => true,
        ], $overrides);
    }

    public function test_create_drug_without_price_posts_no_price_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload())
            ->assertRedirect();

        $this->assertDatabaseHas('drugs', ['code' => 'TST-500']);
        $this->assertSame(0, DrugPrice::count());
    }

    // D-10 — blank code mints from the master's MC-* number sequence
    // (prefix + zero-padded counter, per company).
    public function test_blank_code_auto_generates_sequenced_codes(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        foreach (['First Drug', 'Second Drug'] as $name) {
            $this->actingAs($user)
                ->post(route('masters.drugs.store'), $this->payload([
                    'code' => '', 'name' => $name,
                ]))
                ->assertRedirect();
        }

        $codes = Drug::orderBy('id')->pluck('code')->all();
        $this->assertSame(['DRU0001', 'DRU0002'], $codes);
    }

    public function test_typed_code_still_used_when_given(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload(['code' => 'MY-OWN']))
            ->assertRedirect();

        $this->assertDatabaseHas('drugs', ['code' => 'MY-OWN']);
    }

    public function test_blank_code_on_edit_keeps_existing_code(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit']]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => '', 'name' => $drug->name,
            ]))->assertRedirect();

        $this->assertSame($drug->code, $drug->fresh()->code);
    }

    public function test_create_drug_with_price_posts_pending_price_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'price' => '125.50',
            ]))
            ->assertRedirect();

        $price = DrugPrice::sole();
        $this->assertSame('pending', $price->status);
        $this->assertSame(125.50, (float) $price->price);
        $this->assertNull($price->patient_category_id);
        $this->assertSame(now()->toDateString(), $price->effective_from->toDateString());
    }

    public function test_a824s_holder_price_is_approved_immediately(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create'], 'A8.24S' => ['approve']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload(['price' => '200']))
            ->assertRedirect();

        $this->assertSame('approved', DrugPrice::sole()->status);
    }

    /** The edit form pre-fills Selling price with the resolved price —
     *  saving it back unchanged must NOT queue a duplicate row; only
     *  an actual change posts (still pending under Z-4). */
    public function test_edit_with_the_resolved_price_posts_no_duplicate_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true, 'cost_price' => 45]);
        DrugPrice::forceCreate([
            'company_id' => $user->company_id, 'drug_id' => $drug->id,
            'patient_category_id' => null, 'price' => '67.50',
            'effective_from' => '2026-01-01', 'status' => 'approved',
            'created_by' => $user->id,
        ]);

        // Save with the same resolved price — no new row.
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name, 'price' => '67.50',
            ]))->assertRedirect();
        $this->assertSame(1, DrugPrice::count());

        // Change the price — a fresh pending row posts (Z-4 unchanged).
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name, 'price' => '80',
            ]))->assertRedirect();

        $this->assertSame(2, DrugPrice::count());
        $new = DrugPrice::latest('id')->first();
        $this->assertSame('pending', $new->status);
        $this->assertSame(80.0, (float) $new->price);
        // The approved baseline stays live until the pending row approves.
        $this->assertSame('approved', DrugPrice::where('price', '67.50')->sole()->status);
    }

    public function test_category_scoped_price_with_explicit_date(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create']]);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'price' => '75',
                'price_patient_category_id' => $category->id,
                'price_effective_from' => '2025-06-01',
            ]))
            ->assertRedirect();

        $price = DrugPrice::sole();
        $this->assertSame($category->id, $price->patient_category_id);
        $this->assertSame('2025-06-01', $price->effective_from->toDateString());
    }

    public function test_generic_price_does_not_supersede_category_scoped_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'A8.24S' => ['approve']]);
        $category = PatientCategory::factory()->create(['company_id' => $user->company_id]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        // Category-scoped price via an edit save.
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name,
                'price' => '500', 'price_patient_category_id' => $category->id,
            ]))->assertRedirect();

        // Generic price via a second edit save.
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name,
                'price' => '300',
            ]))->assertRedirect();

        $scoped = DrugPrice::where('patient_category_id', $category->id)->sole();
        $generic = DrugPrice::whereNull('patient_category_id')->sole();

        $this->assertSame('approved', $scoped->status);   // untouched
        $this->assertSame('approved', $generic->status);
    }

    public function test_new_generic_price_supersedes_older_generic(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'A8.24S' => ['approve']]);
        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);

        foreach (['100', '200'] as $price) {
            $this->actingAs($user)
                ->put(route('masters.drugs.update', $drug), $this->payload([
                    'code' => $drug->code, 'name' => $drug->name, 'price' => $price,
                ]))->assertRedirect();
        }

        $rows = DrugPrice::orderBy('price')->get();
        $this->assertSame('superseded', $rows[0]->status);
        $this->assertSame('approved', $rows[1]->status);
    }

    // ---------- A8.3 cost_price — the I-8 gated reference cost ----------

    /** The catalogue cost is settable at create/edit — but only by a
     *  B8.6 editor (I-8 cost visibility). */
    public function test_cost_price_persists_for_a_cost_capable_editor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'name' => 'Cost Drug A', 'cost_price' => '42.50',
            ]))->assertRedirect();

        $drug = Drug::where('name', 'Cost Drug A')->sole();
        $this->assertSame(42.50, (float) $drug->cost_price);

        // Editable too — and clearable (blank → null).
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name, 'cost_price' => '55',
            ]))->assertRedirect();
        $this->assertSame(55.0, (float) $drug->fresh()->cost_price);
    }

    /** A user without B8.6.edit can still manage the drug, but a
     *  posted cost_price is dropped before the fill — never written. */
    public function test_cost_price_is_dropped_without_the_cost_permission(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'name' => 'Cost Drug B', 'cost_price' => '99',
            ]))->assertRedirect();

        $drug = Drug::where('name', 'Cost Drug B')->sole();
        $this->assertNull($drug->cost_price);

        // A tampered edit can't clobber an existing cost either.
        $drug->forceFill(['cost_price' => 50])->save();
        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name, 'cost_price' => '999',
            ]))->assertRedirect();
        $this->assertSame(50.0, (float) $drug->fresh()->cost_price);
    }

    /** The cost rides the row payload only for cost-capable viewers —
     *  a plain A8.3 user's listing never carries it (I-8). */
    public function test_index_exposes_cost_price_only_to_cost_users(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);
        $plain = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $plain->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($plain, ['A8.3' => ['view']]);

        Drug::factory()->create(['company_id' => $user->company_id, 'active' => true, 'cost_price' => 33]);

        $costUserRow = collect(
            $this->actingAs($user)->get(route('masters.drugs'))->viewData('page')['props']['rows']
        )->first();
        $this->assertSame(33.0, (float) $costUserRow['cost_price']);

        $plainRow = collect(
            $this->actingAs($plain)->get(route('masters.drugs'))->viewData('page')['props']['rows']
        )->first();
        $this->assertNull($plainRow['cost_price']);
    }

    // ---------- A8.3 margin_percent — the I-8 gated markup policy ----------

    public function test_margin_percent_persists_for_a_cost_capable_editor(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'name' => 'Margin Drug', 'cost_price' => '20', 'margin_percent' => '25',
            ]))->assertRedirect();

        $drug = Drug::where('name', 'Margin Drug')->sole();
        $this->assertSame(25.0, (float) $drug->margin_percent);

        $this->actingAs($user)
            ->put(route('masters.drugs.update', $drug), $this->payload([
                'code' => $drug->code, 'name' => $drug->name, 'margin_percent' => '40',
            ]))->assertRedirect();
        $this->assertSame(40.0, (float) $drug->fresh()->margin_percent);
    }

    /** Same I-8 gate as cost_price — a margin reveals the cost when
     *  read beside the selling price, so it drops for non-cost users. */
    public function test_margin_percent_is_dropped_without_the_cost_permission(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit']]);

        $this->actingAs($user)
            ->post(route('masters.drugs.store'), $this->payload([
                'name' => 'Margin Drug B', 'margin_percent' => '40',
            ]))->assertRedirect();

        $this->assertNull(Drug::where('name', 'Margin Drug B')->sole()->margin_percent);
    }

    /** The catalogue column shows the EFFECTIVE margin — a product with
     *  no own margin displays the company default, marked, while the raw
     *  field stays blank so it keeps inheriting future default changes. */
    public function test_index_margin_column_marks_the_inherited_default(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);

        Drug::factory()->create(['company_id' => $user->company_id, 'active' => true,
            'code' => 'OWN-MGN', 'name' => 'Own Margin', 'margin_percent' => 25]);
        Drug::factory()->create(['company_id' => $user->company_id, 'active' => true,
            'code' => 'INH-MGN', 'name' => 'Inherited Margin', 'margin_percent' => null]);

        $rows = collect(
            $this->actingAs($user)->get(route('masters.drugs'))->viewData('page')['props']['rows']
        );

        $this->assertSame('25%', $rows->firstWhere('code', 'OWN-MGN')['margin_display']);
        $this->assertSame('50% (default)', $rows->firstWhere('code', 'INH-MGN')['margin_display']);
        $this->assertNull($rows->firstWhere('code', 'INH-MGN')['margin_percent']);
    }

    /** The margin field carries the company default as its form
     *  pre-fill — the create dialog shows it outright, the edit dialog
     *  shows it for products whose margin is unset. */
    public function test_margin_field_ships_the_company_default_as_prefill(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view', 'create', 'edit'], 'B8.6' => ['edit']]);

        $meta = $this->actingAs($user)->get(route('masters.drugs'))
            ->viewData('page')['props']['meta'];

        $field = collect($meta['fields'])->firstWhere('name', 'margin_percent');
        $this->assertSame(50.0, (float) $field['default']);
    }

    /** The A8.24 dialog's suggestion inputs — cost, margins and the
     *  company default — ship only under the B8.6 cost gate (I-8). */
    public function test_prices_page_ships_margin_inputs_only_to_cost_users(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.24' => ['view'], 'B8.6' => ['edit']]);
        $plain = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $plain->forceFill(['company_id' => $user->company_id, 'branch_id' => $user->branch_id])->save();
        $this->grant($plain, ['A8.24' => ['view']]);

        $category = PatientCategory::factory()->create([
            'company_id' => $user->company_id, 'margin_percent' => 15]);
        Drug::factory()->create(['company_id' => $user->company_id, 'active' => true,
            'cost_price' => 20, 'margin_percent' => 25]);
        \App\Models\Setting::set('finance.default_margin_percent', 30, null, 'decimal', 'finance');

        $props = $this->actingAs($user)->get(route('pharmacy.prices'))->viewData('page')['props'];
        $this->assertSame(20.0, (float) $props['drugOptions'][0]['cost_price']);
        $this->assertSame(25.0, (float) $props['drugOptions'][0]['margin_percent']);
        $this->assertSame(15.0, (float) collect($props['categoryOptions'])
            ->firstWhere('value', $category->id)['margin_percent']);
        $this->assertSame(30.0, $props['defaultMargin']);

        $plainProps = $this->actingAs($plain)->get(route('pharmacy.prices'))->viewData('page')['props'];
        $this->assertArrayNotHasKey('cost_price', $plainProps['drugOptions'][0]);
        $this->assertArrayNotHasKey('margin_percent', $plainProps['drugOptions'][0]);
        $this->assertArrayNotHasKey('margin_percent', collect($plainProps['categoryOptions'])->first());
        $this->assertNull($plainProps['defaultMargin']);
    }

    // ---------- A8.3 selling_price column — the chargeable A8.24 row ----------

    /** The grid shows the same price DrugPrice::resolve charges —
     *  latest approved generic row effective today; superseded,
     *  pending, future and category-scoped rows never leak in. */
    public function test_index_shows_the_resolved_generic_selling_price(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A8.3' => ['view']]);

        $drug = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $cat = PatientCategory::factory()->create(['company_id' => $user->company_id]);
        $mk = fn (array $a) => DrugPrice::forceCreate($a + ['drug_id' => $drug->id, 'company_id' => $user->company_id]);

        $mk(['price' => 100, 'effective_from' => now()->subMonth(), 'status' => 'superseded']);
        $mk(['price' => 140, 'effective_from' => now()->subDay(), 'status' => 'approved']);
        $mk(['price' => 160, 'effective_from' => now()->addMonth(), 'status' => 'approved']); // not chargeable yet
        $mk(['price' => 999, 'effective_from' => now()->subDay(), 'status' => 'pending']);
        $mk(['price' => 200, 'effective_from' => now()->subDay(), 'status' => 'approved',
            'patient_category_id' => $cat->id]); // tier-scoped — not the generic price

        $row = collect(
            $this->actingAs($user)->get(route('masters.drugs'))->viewData('page')['props']['rows']
        )->firstWhere('id', $drug->id);

        $this->assertSame(140.0, (float) $row['selling_price']);

        // No approved generic row → null, not a stale/pending value.
        $bare = Drug::factory()->create(['company_id' => $user->company_id, 'active' => true]);
        $bareRow = collect(
            $this->actingAs($user)->get(route('masters.drugs'))->viewData('page')['props']['rows']
        )->firstWhere('id', $bare->id);
        $this->assertNull($bareRow['selling_price']);
    }
}
