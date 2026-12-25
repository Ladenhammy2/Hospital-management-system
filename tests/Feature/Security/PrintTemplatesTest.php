<?php

namespace Tests\Feature\Security;

use App\Models\Company;
use App\Models\PrintTemplate;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A1.10 — print templates: fixed catalogue, upsert-only, reset to
 *  default, tenant scoping, audit. */
class PrintTemplatesTest extends TestCase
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

        $role = new Role();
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
        $user->refresh();

        return $role;
    }

    public function test_view_requires_capability_and_lists_full_catalogue(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/print-templates')->assertForbidden();

        $this->grant($user, 'A1.10', ['view']);
        $this->actingAs($user)->get('/settings/print-templates')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/PrintTemplates')
                ->has('rows', count(PrintTemplate::DOC_TYPES)));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'A1.10']);
    }

    public function test_update_upserts_template_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.10', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/print-templates/payment_receipt', [
            'show_logo' => true,
            'header_line' => 'Quality care',
            'footer_line' => 'Call 0800-123',
            'terms_text' => 'Goods once sold are not returnable.',
        ])->assertRedirect();

        $tpl = PrintTemplate::where('document_type', 'payment_receipt')->firstOrFail();
        $this->assertSame($user->company_id, $tpl->company_id);
        $this->assertSame('Quality care', $tpl->header_line);

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A1.10']);

        // Second save edits the same row — never duplicates.
        $this->actingAs($user)->put('/settings/print-templates/payment_receipt', [
            'show_logo' => false,
            'header_line' => 'New header',
        ])->assertRedirect();

        $this->assertSame(1, PrintTemplate::where('document_type', 'payment_receipt')->count());
        $this->assertFalse($tpl->fresh()->show_logo);
        $this->assertNull($tpl->fresh()->terms_text);
        $this->assertDatabaseHas('audit_entries', ['action' => 'update', 'page_key' => 'A1.10']);
    }

    public function test_unknown_document_type_is_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.10', ['view', 'edit', 'void']);

        $this->actingAs($user)->put('/settings/print-templates/arbitrary_doc', [
            'show_logo' => true,
        ])->assertNotFound();

        $this->actingAs($user)->delete('/settings/print-templates/arbitrary_doc')
            ->assertNotFound();
    }

    public function test_destroy_resets_to_default(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.10', ['view', 'edit', 'void']);

        $this->actingAs($user)->put('/settings/print-templates/payslip', [
            'show_logo' => true, 'header_line' => 'HR',
        ]);
        $this->assertDatabaseHas('print_templates', ['document_type' => 'payslip']);

        $this->actingAs($user)->delete('/settings/print-templates/payslip')
            ->assertRedirect();

        $this->assertSoftDeleted('print_templates', ['document_type' => 'payslip']);
        $this->assertNull(PrintTemplate::forDoc('payslip')); // resolver falls back to built-in
        $this->assertDatabaseHas('audit_entries', ['action' => 'void', 'page_key' => 'A1.10']);
    }

    public function test_template_is_company_scoped_and_resolver_reads_own_row(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.10', ['view']);

        $other = Company::factory()->create();
        (new PrintTemplate())->forceFill([
            'company_id' => $other->id,
            'document_type' => 'claim',
            'header_line' => 'FOREIGN',
        ])->save();

        // The foreign row is invisible — 'claim' (catalogue index 3) shows unconfigured.
        $this->actingAs($user)->get('/settings/print-templates')
            ->assertInertia(fn ($p) => $p->where('rows.3.configured', false)->etc());
        $this->assertNull(PrintTemplate::forDoc('claim'));
    }

    public function test_export_requires_capability_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.10', ['view']);

        $this->actingAs($user)->get('/settings/print-templates-export')->assertForbidden();

        $this->grant($user, 'A1.10', ['view', 'export']);
        $response = $this->actingAs($user)->get('/settings/print-templates-export');
        $response->assertOk();
        $this->assertStringContainsString('payment_receipt', $response->streamedContent());
        $this->assertDatabaseHas('audit_entries', ['action' => 'export', 'page_key' => 'A1.10']);
    }
}
