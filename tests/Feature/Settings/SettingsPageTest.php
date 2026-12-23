<?php

namespace Tests\Feature\Settings;

use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A1.6 — settings page: gating, validation, save, cache effect.
 */
class SettingsPageTest extends TestCase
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

    protected function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'security' => [
                'password_min_length' => 10,
                'password_require_uppercase' => true,
                'password_require_lowercase' => true,
                'password_require_number' => true,
                'password_require_symbol' => false,
                'password_expiry_days' => 90,
                'password_history' => 8,
                'password_check_breached' => false,
                'max_failed_attempts' => 3,
                'lockout_minutes' => 30,
                'session_idle_minutes' => 60,
                'session_absolute_minutes' => 480,
                'single_session' => true,
            ],
            'general' => [
                'currency' => 'TZS',
                'currency_symbol' => 'TSh',
                'currency_decimals' => 0,
                'language' => 'sw',
                'timezone' => 'Africa/Dar_es_Salaam',
                'date_format' => 'Y-m-d',
                'datetime_format' => 'Y-m-d H:i:s',
            ],
            'finance' => ['year_start' => '2026-07-01'],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/settings')->assertRedirect('/login');
    }

    public function test_view_and_edit_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/settings')->assertForbidden();
        $this->actingAs($user)->put('/settings', $this->payload())->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A1.6']);
    }

    public function test_view_only_user_cannot_save(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view']); // no edit

        $this->actingAs($user)->get('/settings')->assertOk();
        $this->actingAs($user)->put('/settings', $this->payload())->assertForbidden();
    }

    public function test_editor_saves_all_sections_and_audit_records_old_new(): void
    {
        Setting::set('security.password_min_length', 8, null, 'integer', 'security');
        Setting::set('general.currency', 'KES', null, 'string', 'general');

        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(10, Setting::get('security.password_min_length'));
        $this->assertTrue(Setting::get('security.password_require_symbol') === false);
        $this->assertSame('TZS', Setting::get('general.currency'));
        $this->assertSame('sw', Setting::get('general.language'));
        $this->assertSame('Africa/Dar_es_Salaam', Setting::get('general.timezone'));
        $this->assertSame('2026-07-01', Setting::get('finance.year_start'));
        $this->assertTrue(Setting::get('security.single_session'));

        $entry = \App\Models\AuditEntry::where('action', 'update')->where('page_key', 'A1.6')->latest('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame('8', $entry->old_values['security.password_min_length']);
        $this->assertSame('10', $entry->new_values['security.password_min_length']);
        $this->assertSame('KES', $entry->old_values['general.currency']);
        $this->assertSame('TZS', $entry->new_values['general.currency']);
    }

    public function test_validation_rejects_bad_values(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload([
                'general' => ['timezone' => 'Mars/Olympus', 'currency' => 'XXX', 'date_format' => 'l, F j'],
                'security' => ['password_min_length' => 2, 'max_failed_attempts' => 0],
            ]))
            ->assertSessionHasErrors([
                'general.timezone', 'general.currency', 'general.date_format',
                'security.password_min_length', 'security.max_failed_attempts',
            ]);
    }

    public function test_idle_cannot_exceed_absolute_session(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload([
                'security' => ['session_idle_minutes' => 900, 'session_absolute_minutes' => 600],
            ]))
            ->assertSessionHasErrors('security.session_idle_minutes');
    }

    public function test_global_update_invalidates_company_scoped_cache(): void
    {
        // Prime a company-1 reader cache with the old value.
        $this->assertSame(8, Setting::get('security.password_min_length', 8, 1));

        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload())
            ->assertSessionHasNoErrors();

        // The company-1 reader must see the new global value, not the stale one.
        $this->assertSame(10, Setting::get('security.password_min_length', 8, 1));
    }

    public function test_default_margin_percent_saves_and_clears(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload([
                'finance' => ['default_margin_percent' => 22.5],
            ]))->assertSessionHasNoErrors();

        $this->assertSame(22.5, Setting::get('finance.default_margin_percent'));

        // Blank clears the company fallback — stored as '', not 0%.
        $this->actingAs($user)
            ->put('/settings', $this->payload([
                'finance' => ['default_margin_percent' => ''],
            ]))->assertSessionHasNoErrors();

        $raw = Setting::query()->where('key', 'finance.default_margin_percent')->value('value');
        $this->assertSame('', $raw);
    }

    public function test_extra_undeclared_fields_are_dropped(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.6', ['view', 'edit']);

        $this->actingAs($user)
            ->put('/settings', $this->payload([
                'evil' => ['inject' => 'yes'],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'evil.inject']);
    }
}
