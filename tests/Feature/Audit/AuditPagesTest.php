<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEntry;
use App\Models\LoginAudit;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A1.5 + A1.7 — read-only audit pages: gating, U-6 view auditing,
 * and the hash-chain integrity check.
 */
class AuditPagesTest extends TestCase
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
        $company = \App\Models\Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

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

        return $role;
    }

    public function test_guests_are_redirected(): void
    {
        $this->get('/login-audit')->assertRedirect('/login');
        $this->get('/audit-trail')->assertRedirect('/login');
    }

    public function test_pages_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/login-audit')->assertForbidden();
        $this->actingAs($user)->get('/audit-trail')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.5']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.7']);
    }

    public function test_login_audit_lists_entries(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, 'A1.5', ['view']);

        LoginAudit::create([
            'username_typed' => 'someone@clinic.test',
            'login_at' => now(), 'ip' => '127.0.0.1',
            'user_agent' => 'TestAgent', 'result' => 'success',
        ]);

        $this->actingAs($viewer)->get('/login-audit')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Audit/LoginAudit')
                ->has('entries', 1)
                ->where('entries.0.username', 'someone@clinic.test')
                ->where('entries.0.result', 'success'));
    }

    public function test_viewing_the_trail_is_itself_audited(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, 'A1.7', ['view']);

        $this->actingAs($viewer)->get('/audit-trail')->assertOk();

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'read', 'page_key' => 'A1.7', 'reason' => 'Audit trail viewed',
        ]);
    }

    public function test_integrity_check_passes_on_clean_chain(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, 'A1.7', ['view']);

        // A couple of real entries so the chain has links.
        \App\Services\AuditLogger::record('create', null, module: 'security', pageKey: 'A1.7');
        \App\Services\AuditLogger::record('update', null, module: 'security', pageKey: 'A1.7');

        $this->actingAs($viewer)->post('/audit-trail/verify')
            ->assertSessionHas('success');
    }

    public function test_integrity_check_detects_tampering(): void
    {
        $viewer = $this->makeUser();
        $this->grant($viewer, 'A1.7', ['view']);

        \App\Services\AuditLogger::record('create', null, module: 'security', pageKey: 'A1.7');

        // Tamper directly at the DB layer (bypasses the immutable model).
        DB::table('audit_entries')->where('id', AuditEntry::max('id'))
            ->update(['action' => 'delete']);

        $this->actingAs($viewer)->post('/audit-trail/verify')
            ->assertSessionHas('error');

        $this->assertDatabaseHas('security_alerts', ['type' => 'audit_tamper']);
    }
}
