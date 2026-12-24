<?php

namespace Tests\Feature\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\GlService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B12.1 — Journal Entries HTTP endpoints, permissions, draft/post
 *  lifecycle, and Z-4 reversal separation. */
class JournalEntriesTest extends TestCase
{
    use RefreshDatabase;

    protected function makeUser(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        TenantContext::set($company->id, $branch->id);

        return $user;
    }

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B12.1'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
        ]);
        $role->save();

        RolePermission::create(array_merge(
            ['role_id' => $role->id, 'page_key' => $pageKey],
            collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $caps)])->all()
        ));

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    public function test_guest_is_redirected(): void
    {
        $this->get('/finance/journals')->assertRedirect('/login');
    }

    public function test_endpoints_denied_without_caps(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/finance/journals')->assertForbidden();
        $this->actingAs($user)->get('/finance/journals/new')->assertForbidden();
        $this->actingAs($user)->post('/finance/journals', [])->assertForbidden();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.1',
        ]);
    }

    public function test_index_renders_and_create_posts_journal(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $this->actingAs($user)->get('/finance/journals')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Finance/Journals/Index'));

        $this->actingAs($user)->get('/finance/journals/new')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Finance/Journals/Form'));

        $response = $this->actingAs($user)->post('/finance/journals', [
            'entry_date' => now()->toDateString(),
            'memo' => 'Manual adjustment entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 2500, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 2500],
            ],
        ]);

        $entry = JournalEntry::sole();
        $this->assertSame('posted', $entry->status);
        $this->assertSame('Manual adjustment entry', $entry->memo);
        $this->assertSame(2500.0, $entry->totalDebit());

        $response->assertRedirect(route('finance.journals.show', $entry));
    }

    public function test_draft_lifecycle(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create', 'edit']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $this->actingAs($user)->post('/finance/journals', [
            'entry_date' => now()->toDateString(),
            'memo' => 'Pending review voucher',
            'is_draft' => true,
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 500, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 500],
            ],
        ]);

        $entry = JournalEntry::sole();
        $this->assertSame('draft', $entry->status);
        $this->assertNull($entry->posted_at);

        // Now post the draft
        $this->actingAs($user)->post("/finance/journals/{$entry->id}/post")
            ->assertRedirect(route('finance.journals.show', $entry));

        $this->assertSame('posted', $entry->fresh()->status);
        $this->assertNotNull($entry->fresh()->posted_at);
    }

    public function test_reversal_enforces_z4_and_creates_offset(): void
    {
        $creator = $this->makeUser();
        $this->grant($creator, ['view', 'create', 'void']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($creator->company_id, 'cash');
        $rev = $service->resolveAccount($creator->company_id, 'rev_consultation');

        $entry = $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Voucher for reversal test',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 1200, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 1200],
            ],
        ], $creator);

        // Creator attempts to self-reverse without approve cap -> refused by Z-4
        $this->actingAs($creator)->post("/finance/journals/{$entry->id}/reverse", [
            'reason' => 'Self reversal attempt',
        ])->assertSessionHasErrors(['reason']);

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'denied',
            'page_key' => 'B12.1',
        ]);

        // Second user with void cap reverses -> succeeds
        $reviewer = User::factory()->create([
            'company_id' => $creator->company_id,
            'branch_id' => $creator->branch_id,
            'status' => 'active',
        ]);
        $this->grant($reviewer, ['view', 'void']);

        $this->actingAs($reviewer)->post("/finance/journals/{$entry->id}/reverse", [
            'reason' => 'Approved reversal by second officer',
        ])->assertRedirect();

        $entry->refresh();
        $this->assertNotNull($entry->reversed_by_id);

        $reversal = JournalEntry::find($entry->reversed_by_id);
        $this->assertSame($entry->id, $reversal->reverses_id);
        $this->assertEquals(1200.0, $reversal->totalDebit());
    }

    public function test_cross_tenant_voucher_is_not_found(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'create']);

        $otherCompany = Company::factory()->create();
        $otherUser = User::factory()->create(['company_id' => $otherCompany->id]);
        TenantContext::set($otherCompany->id, null);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($otherCompany->id, 'cash');
        $rev = $service->resolveAccount($otherCompany->id, 'rev_consultation');

        $foreignEntry = $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Foreign voucher',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 300, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 300],
            ],
        ], $otherUser);

        // Switch back to $user's company context
        TenantContext::set($user->company_id, $user->branch_id);

        $this->actingAs($user)->get("/finance/journals/{$foreignEntry->id}")->assertNotFound();
    }

    public function test_csv_export_streams(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['view', 'export']);

        $service = app(GlService::class);
        $cash = $service->resolveAccount($user->company_id, 'cash');
        $rev = $service->resolveAccount($user->company_id, 'rev_consultation');

        $service->post([
            'entry_date' => now()->toDateString(),
            'memo' => 'Exportable entry',
            'lines' => [
                ['gl_account_id' => $cash->id, 'debit' => 100, 'credit' => 0],
                ['gl_account_id' => $rev->id, 'debit' => 0, 'credit' => 100],
            ],
        ], $user);

        $this->actingAs($user)->get('/finance/journals-export')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }
}
