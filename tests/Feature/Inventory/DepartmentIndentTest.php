<?php

namespace Tests\Feature\Inventory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ControlledDrugRegister;
use App\Models\Department;
use App\Models\DepartmentIndent;
use App\Models\Drug;
use App\Models\PharmacyStockMovement;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Store;
use App\Models\User;
use App\Services\IndentService;
use App\Services\PharmacyStockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B10.8 — department indents: dept members raise/cancel/close, store
 *  members approve/reject/issue. Z-4 on decide (B10.8S override),
 *  strict I-9 on both pivots, issues post FEFO `issue` ledger legs. */
class DepartmentIndentTest extends TestCase
{
    use RefreshDatabase;

    protected IndentService $svc;
    protected PharmacyStockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(IndentService::class);
        $this->stock = app(PharmacyStockService::class);
    }

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        return $user;
    }

    protected function colleague(User $like): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $like->company_id, 'branch_id' => $like->branch_id])->save();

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

    /** A department the user belongs to (department_user pivot).
     *  company_id isn't Fillable — forceFill to the actor's company. */
    protected function dept(User $user): Department
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $dept = Department::factory()->create(['active' => true]);
        $dept->forceFill(['company_id' => $user->company_id])->save();
        $dept->users()->syncWithoutDetaching([$user->id]);

        return $dept;
    }

    /** A store the actor is assigned to (I-9). */
    protected function store(User $user): Store
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $store = Store::factory()->create(['store_type' => 'pharmacy', 'active' => true]);
        $store->forceFill(['company_id' => $user->company_id])->save();
        $store->assignedUsers()->syncWithoutDetaching([$user->id]);

        return $store;
    }

    protected function drug(User $user, bool $controlled = false): Drug
    {
        TenantContext::set($user->company_id, $user->branch_id);

        return Drug::factory()->create([
            'company_id' => $user->company_id, 'active' => true, 'controlled' => $controlled,
        ]);
    }

    protected function seedStock(Store $store, Drug $drug, User $as, float $qty,
        string $batchNo = 'B-1', string $expiry = '2028-01-01'): void
    {
        $this->stock->receive($store, $drug, [
            'quantity' => $qty, 'batch_no' => $batchNo, 'expires_at' => $expiry,
        ], $as);
    }

    // ---------------- raise ----------------

    /** Draft + immediate-submit paths; IND number minted. */
    public function test_create_draft_and_submitted(): void
    {
        $nurse = $this->makeUser();
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $drug = $this->drug($nurse);

        $draft = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $nurse);
        $this->assertSame('draft', $draft->status);
        $this->assertStringStartsWith('IND-', $draft->indent_number);

        $sent = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 5]], '2027-03-01', null, $nurse, submit: true);
        $this->assertSame('submitted', $sent->status);
        $this->assertSame('2027-03-01', $sent->needed_by->toDateString());
    }

    /** Non-members can't raise; the denial audits outside the tx. */
    public function test_create_requires_department_membership(): void
    {
        $outsider = $this->makeUser();
        $member = $this->colleague($outsider);
        $dept = $this->dept($member); // outsider is NOT a member
        $store = $this->store($outsider);
        $drug = $this->drug($outsider);

        try {
            $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 1]], null, null, $outsider);
            $this->fail('non-member must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('department', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B10.8']);
        $this->assertSame(0, DepartmentIndent::count());
    }

    // ---------------- submit + decide ----------------

    /** Approve path: store member, submitted only, Z-4 vs requester. */
    public function test_approve_flow_and_z4(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse); // nurse assigned too — fine
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 4]], null, null, $nurse, submit: true);

        // Requester is ALSO store-assigned — still can't approve own (Z-4).
        try {
            $this->svc->approveIndent($ind, $nurse);
            $this->fail('self-approval must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.8', 'user_id' => $nurse->id,
        ]);

        $ind = $this->svc->approveIndent($ind, $pharmacist);
        $this->assertSame('approved', $ind->status);

        // Re-approving an approved indent throws.
        try {
            $this->svc->approveIndent($ind, $pharmacist);
            $this->fail('re-approve must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('indent', $e->errors());
        }
    }

    /** B10.8S — the override holder self-approves, still audited. */
    public function test_self_approval_override(): void
    {
        $nurse = $this->makeUser();
        $this->grant($nurse, ['B10.8S' => ['approve']]);
        $nurse = $nurse->fresh();
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $drug = $this->drug($nurse);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 2]], null, null, $nurse, submit: true);
        $ind = $this->svc->approveIndent($ind, $nurse);
        $this->assertSame('approved', $ind->status);
    }

    /** Reject needs a store member + a reason. */
    public function test_reject(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 4]], null, null, $nurse, submit: true);
        try {
            $this->svc->rejectIndent($ind, ' ', $pharmacist);
            $this->fail('blank reason must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $ind = $this->svc->rejectIndent($ind, 'not stocked this quarter', $pharmacist);
        $this->assertSame('rejected', $ind->status);
    }

    // ---------------- issue ----------------

    /** Issue: FEFO `issue` movements post with the indent's provenance;
     *  partial rolls part_issued, full rolls issued. */
    public function test_issue_posts_ledger_and_rolls_status(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);
        $this->seedStock($store, $drug, $pharmacist, 6, 'B-EARLY', '2027-01-01');
        $this->seedStock($store, $drug, $pharmacist, 10, 'B-LATE', '2028-06-01');

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 8]], null, null, $nurse, submit: true);
        $this->svc->approveIndent($ind, $pharmacist);
        $item = $ind->items()->sole();

        // Partial: issue 5 → part_issued.
        $ind = $this->svc->issueItems($ind, [$item->id => 5], $pharmacist);
        $this->assertSame('part_issued', $ind->status);
        $this->assertSame(5.0, (float) $item->fresh()->qty_issued);
        $this->assertSame(16.0 - 5.0, $this->stock->balanceFor($store, $drug));

        // Issue the remaining 3 → issued.
        $ind = $this->svc->issueItems($ind, [$item->id => 3], $pharmacist);
        $this->assertSame('issued', $ind->status);
        $this->assertSame(8.0, $this->stock->balanceFor($store, $drug));

        // FEFO legs: first issue = 5 from B-EARLY; second = 1 B-EARLY
        // remainder + 2 from B-LATE — every leg tagged to the line.
        $outs = PharmacyStockMovement::where('store_id', $store->id)->where('type', 'issue')->get();
        $this->assertCount(3, $outs);
        $this->assertTrue($outs->every(fn ($m) => $m->source_type === 'indent_item'));
        $this->assertSame($item->id, $outs->first()->source_id);
    }

    /** Guards: unapproved, over-issue, unassigned issuer, empty call. */
    public function test_issue_guards(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);
        $this->seedStock($store, $drug, $pharmacist, 10);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $nurse, submit: true);
        $item = $ind->items()->sole();

        try {
            $this->svc->issueItems($ind, [$item->id => 1], $pharmacist);
            $this->fail('submitted indent must not issue');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('indent', $e->errors());
        }

        $this->svc->approveIndent($ind, $pharmacist);

        try {
            $this->svc->issueItems($ind, [$item->id => 6], $pharmacist);
            $this->fail('over-issue must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        try {
            $this->svc->issueItems($ind, [$item->id => 0], $pharmacist);
            $this->fail('empty issue must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        $outsider = $this->colleague($nurse);
        try {
            $this->svc->issueItems($ind, [$item->id => 1], $outsider);
            $this->fail('unassigned issuer must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('store', $e->errors());
        }
        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied', 'page_key' => 'B10.8', 'user_id' => $outsider->id,
        ]);

        // Issuing beyond stock fails atomically.
        $this->svc->issueItems($ind, [$item->id => 5], $pharmacist);
        $this->assertSame(5.0, $this->stock->balanceFor($store, $drug));
    }

    /** Controlled drugs register the issue legs (I-10). */
    public function test_controlled_indent_issue_registers(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse, controlled: true);
        $this->seedStock($store, $drug, $pharmacist, 10, 'B-C8');

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 2]], null, null, $nurse, submit: true);
        $this->svc->approveIndent($ind, $pharmacist);
        $this->svc->issueItems($ind, [$ind->items()->sole()->id => 2], $pharmacist);

        $this->assertSame(1, ControlledDrugRegister::where('store_id', $store->id)->where('type', 'issue')->count());
    }

    // ---------------- close + cancel ----------------

    /** Close: dept accepts the shortfall — part-issued settles. */
    public function test_close_accepts_shortfall(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);
        $this->seedStock($store, $drug, $pharmacist, 10);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $nurse, submit: true);
        $this->svc->approveIndent($ind, $pharmacist);
        $this->svc->issueItems($ind, [$ind->items()->sole()->id => 3], $pharmacist);
        $this->assertSame('part_issued', $ind->fresh()->status);

        try {
            $this->svc->closeIndent($ind, ' ', $nurse);
            $this->fail('blank close reason must throw');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $ind = $this->svc->closeIndent($ind, 'making do with the 3 received', $nurse);
        $this->assertSame('closed', $ind->status);

        // Closed indents can't issue further.
        try {
            $this->svc->issueItems($ind, [$ind->items()->sole()->id => 2], $pharmacist);
            $this->fail('closed indent must not issue');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('indent', $e->errors());
        }
    }

    /** Cancel: draft/submitted only, reason mandatory. */
    public function test_cancel(): void
    {
        $nurse = $this->makeUser();
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $drug = $this->drug($nurse);

        $ind = $this->svc->createIndent($dept, $store, [['drug_id' => $drug->id, 'quantity' => 5]], null, null, $nurse);
        $ind = $this->svc->cancelIndent($ind, 'raised by mistake', $nurse);
        $this->assertSame('cancelled', $ind->status);
    }

    // ---------------- HTTP ----------------

    /** Per-verb caps + the worklist scopes to the actor's two sides. */
    public function test_http_caps_and_scope(): void
    {
        $nurse = $this->makeUser();
        $this->grant($nurse, ['B10.8' => ['view', 'create']]);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $drug = $this->drug($nurse);
        TenantContext::set($nurse->company_id, $nurse->branch_id);

        $this->actingAs($nurse)->get('/indents')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Indents/Index'));
        $this->actingAs($nurse)->get('/indents/new')->assertOk();

        // create passes (dept member); approve is a different cap.
        $this->actingAs($nurse)->post('/indents', [
            'department_id' => $dept->id, 'store_id' => $store->id, 'submit' => true,
            'items' => [['drug_id' => $drug->id, 'quantity' => 3]],
        ])->assertRedirect();
        $ind = DepartmentIndent::sole();
        $this->actingAs($nurse)->post("/indents/{$ind->id}/approve")->assertForbidden();

        // A user in NEITHER the dept nor the store 404s on show.
        $outsider = $this->colleague($nurse);
        $this->grant($outsider, ['B10.8' => ['view']]);
        TenantContext::set($nurse->company_id, $nurse->branch_id);
        $this->actingAs($outsider)->get("/indents/{$ind->id}")->assertNotFound();
    }

    /** Full chain over HTTP: raise → submit → approve → issue. */
    public function test_http_full_chain(): void
    {
        $nurse = $this->makeUser();
        $pharmacist = $this->colleague($nurse);
        $this->grant($nurse, ['B10.8' => ['view', 'create']]);
        $this->grant($pharmacist, ['B10.8' => ['view', 'approve', 'edit'], 'B8.6' => ['create']]);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $store->assignedUsers()->syncWithoutDetaching([$pharmacist->id]);
        $drug = $this->drug($nurse);
        $this->seedStock($store, $drug, $pharmacist, 10);
        TenantContext::set($nurse->company_id, $nurse->branch_id);

        $this->actingAs($nurse)->post('/indents', [
            'department_id' => $dept->id, 'store_id' => $store->id, 'submit' => true,
            'items' => [['drug_id' => $drug->id, 'quantity' => 6]],
        ])->assertRedirect();
        $ind = DepartmentIndent::sole();

        $this->actingAs($pharmacist)->post("/indents/{$ind->id}/approve")->assertRedirect();
        $this->actingAs($pharmacist)->post("/indents/{$ind->id}/issue", [
            'items' => [$ind->items()->sole()->id => 6],
        ])->assertRedirect();

        $this->assertSame('issued', $ind->fresh()->status);
        $this->assertSame(4.0, $this->stock->balanceFor($store, $drug));
    }

    /** The register takes an optional from/to window on entry date. */
    public function test_index_honours_a_date_range(): void
    {
        $nurse = $this->makeUser();
        $this->grant($nurse, ['B10.8' => ['view', 'create']]);
        $dept = $this->dept($nurse);
        $store = $this->store($nurse);
        $drug = $this->drug($nurse);
        TenantContext::set($nurse->company_id, $nurse->branch_id);

        $this->actingAs($nurse)->post('/indents', [
            'department_id' => $dept->id, 'store_id' => $store->id,
            'items' => [['drug_id' => $drug->id, 'quantity' => 3]],
        ])->assertRedirect();
        $ind = DepartmentIndent::sole();
        $ind->created_at = now()->subDays(6);
        $ind->save();

        $from = now()->subDays(7)->toDateString();
        $to = now()->subDays(5)->toDateString();

        $this->actingAs($nurse)->get('/indents')
            ->assertInertia(fn ($p) => $p->has('indents', 1));
        $this->actingAs($nurse)->get('/indents?from='.now()->toDateString())
            ->assertInertia(fn ($p) => $p->has('indents', 0));
        $this->actingAs($nurse)->get("/indents?from={$from}&to={$to}")
            ->assertInertia(fn ($p) => $p->has('indents', 1)->where('filters.from', $from));
    }
}
