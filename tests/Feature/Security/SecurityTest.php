<?php

namespace Tests\Feature\Security;

use App\Models\AuditEntry;
use App\Models\LoginAudit;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class SecurityTest extends TestCase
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

        $user->forceFill(['primary_role_id' => $role->id])->save();

        return $role;
    }

    public function test_login_accepts_username_or_email(): void
    {
        $user = $this->makeUser(['username' => 'jdoe24', 'email' => 'jdoe@clinic.test']);

        $this->post('/login', ['email' => 'jdoe24', 'password' => 'Str0ng!Passw0rd'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_failed_login_increments_attempts_and_locks_at_threshold(): void
    {
        $user = $this->makeUser();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->assertNotNull($user->refresh()->locked_until);
        $this->assertDatabaseHas('security_alerts', ['type' => 'account_locked']);
        $this->assertDatabaseCount('login_audits', 5);
    }

    public function test_locked_account_cannot_login_with_correct_password(): void
    {
        $user = $this->makeUser(['locked_until' => now()->addMinutes(10)]);

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_suspended_account_cannot_login(): void
    {
        $user = $this->makeUser(['status' => 'suspended']);

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_dashboard_denied_without_permission(): void
    {
        $user = $this->makeUser(); // no role

        $this->actingAs($user)->get('/dashboard')->assertForbidden();
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'app.dashboard']);
    }

    public function test_dashboard_allowed_with_permission(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'app.dashboard', ['view']);

        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_security_headers_present(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy-Report-Only');
    }

    public function test_successful_login_writes_audit_and_login_audit(): void
    {
        $user = $this->makeUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd']);

        $this->assertDatabaseHas('audit_entries', ['action' => 'login', 'user_id' => $user->id]);
        $this->assertDatabaseHas('login_audits', ['user_id' => $user->id, 'result' => 'success']);
    }

    public function test_audit_entries_are_hash_chained_and_immutable(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $this->grant($user, 'app.dashboard');

        \App\Services\AuditLogger::record('login', $user, module: 'auth');
        \App\Services\AuditLogger::record('view', $user, module: 'auth');

        $entries = AuditEntry::orderBy('id')->get();
        $this->assertSame(64, strlen($entries[0]->entry_hash));
        $this->assertSame($entries[0]->entry_hash, $entries[1]->prev_hash);

        $this->expectException(LogicException::class);
        $entries[0]->update(['action' => 'void']);
    }

    public function test_audit_chain_verification_passes_and_detects_tampering(): void
    {
        $user = $this->makeUser();
        \App\Services\AuditLogger::record('login', $user, module: 'auth');
        \App\Services\AuditLogger::record('view', $user, module: 'auth');

        $this->assertNull(\App\Services\AuditLogger::verifyChain());

        // Simulate tampering directly in the DB (bypasses the model guard).
        \DB::table('audit_entries')->where('id', 1)->update(['action' => 'void']);

        $this->assertSame(1, \App\Services\AuditLogger::verifyChain());
        $this->assertDatabaseHas('security_alerts', ['type' => 'audit_tamper', 'severity' => 'critical']);
    }

    public function test_totp_generate_and_verify(): void
    {
        $secret = Totp::generateSecret();
        $code = Totp::code($secret);

        $this->assertTrue(Totp::verify($secret, $code));
        $this->assertFalse(Totp::verify($secret, '000000' === $code ? '999999' : '000000'));
    }

    public function test_mfa_user_is_challenged_not_logged_in(): void
    {
        $user = $this->makeUser();
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled_at' => now()])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd'])
            ->assertRedirect(route('mfa.challenge'));

        $this->assertGuest();

        $this->post('/mfa-challenge', ['code' => Totp::code($secret)]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_mfa_challenge_rejects_wrong_code(): void
    {
        $user = $this->makeUser();
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled_at' => now()])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd']);
        $this->post('/mfa-challenge', ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_user_with_must_change_password_is_redirected(): void
    {
        $user = $this->makeUser(['must_change_password' => true]);

        $this->actingAs($user)->get('/profile')->assertRedirect(route('password.change'));
    }

    public function test_forced_password_change_updates_password_and_records_history(): void
    {
        $user = $this->makeUser(['must_change_password' => true]);
        $oldHash = $user->password;

        $this->actingAs($user)
            ->put('/password/change', [
                'current_password' => 'Str0ng!Passw0rd',
                'password' => 'N3w!Password',
                'password_confirmation' => 'N3w!Password',
            ])
            ->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(password_verify('N3w!Password', $user->password));
        $this->assertDatabaseHas('password_histories', ['user_id' => $user->id, 'password' => $oldHash]);
    }

    public function test_password_reuse_from_history_is_rejected(): void
    {
        $user = $this->makeUser();
        \App\Models\PasswordHistory::create(['user_id' => $user->id, 'password' => password_hash('Old!Pass123', PASSWORD_BCRYPT)]);

        $this->actingAs($user)
            ->put('/password', [
                'current_password' => 'Str0ng!Passw0rd',
                'password' => 'Old!Pass123',
                'password_confirmation' => 'Old!Pass123',
            ])
            ->assertSessionHasErrors('password');
    }

    public function test_weak_password_rejected_by_policy(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->put('/password', [
                'current_password' => 'Str0ng!Passw0rd',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertSessionHasErrors('password');
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/forgot-password', ['email' => 'x@clinic.test']);
        }

        $this->post('/forgot-password', ['email' => 'x@clinic.test'])
            ->assertStatus(429);
    }

    public function test_session_idle_timeout_logs_user_out(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'app.dashboard');
        config(['security.session_idle_minutes' => 30]);

        $this->actingAs($user)->get('/dashboard')->assertOk();

        // Age the session beyond the idle limit.
        session()->put('last_activity', time() - 3600);

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_seeded_role_has_dashboard_access(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $admin = User::where('email', 'hamisimzamo309@gmail.com')->first();
        $this->assertNotNull($admin->primary_role_id);
        $this->assertTrue($admin->hasPermission('app.dashboard', 'view'));
        $this->assertTrue($admin->hasPermission('A1.7', 'view'));
        $this->assertTrue($admin->requiresMfa());
    }

    public function test_mfa_setup_enable_and_recovery_codes(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user)->get('/security/mfa');
        $response->assertOk();

        $secret = session('mfa.pending_secret');
        $this->assertNotNull($secret);

        $this->actingAs($user)->post('/security/mfa', ['code' => Totp::code($secret)])
            ->assertRedirect(route('mfa.setup'));

        $this->assertTrue($user->refresh()->mfaEnabled());
    }

    public function test_recovery_codes_regenerate_requires_password_and_replaces_set(): void
    {
        $user = $this->makeUser(['password' => 'Str0ng!Passw0rd']);
        $user->forceFill([
            'mfa_secret' => Totp::generateSecret(),
            'mfa_enabled_at' => now(),
            'mfa_recovery_codes' => [password_hash('OLD01-OLD01', PASSWORD_BCRYPT)],
        ])->save();

        // Wrong password → refused, set untouched.
        $this->actingAs($user)->post('/security/mfa/recovery-codes', [
            'current_password' => 'wrong-password',
        ])->assertSessionHasErrors(['current_password']);

        $this->assertCount(1, $user->refresh()->mfa_recovery_codes);

        // Right password → a fresh full set replaces the old hashes.
        $this->actingAs($user)->post('/security/mfa/recovery-codes', [
            'current_password' => 'Str0ng!Passw0rd',
        ])->assertRedirect(route('mfa.setup'));

        $new = $user->refresh()->mfa_recovery_codes;
        $this->assertCount(8, $new);
        $this->assertFalse(password_verify('OLD01-OLD01', $new[0]));

        // Old code no longer unlocks; a new flashed one does.
        $flashed = session('mfa.recovery_codes');
        $this->assertCount(8, $flashed);
        $this->assertTrue(password_verify($flashed[0], $new[0]));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'mfa.setup',
        ]);
    }

    public function test_regenerate_blocked_when_mfa_disabled(): void
    {
        $user = $this->makeUser(['password' => 'Str0ng!Passw0rd']);

        $this->actingAs($user)->post('/security/mfa/recovery-codes', [
            'current_password' => 'Str0ng!Passw0rd',
        ])->assertForbidden();
    }

    /** MFA_ENABLED=false — the master switch turns the whole layer off:
     *  an MFA-role user is neither forced to set up nor challenged,
     *  and an already-enrolled secret is ignored (testing mode). */
    public function test_mfa_master_switch_disables_requirement_and_challenge(): void
    {
        config(['security.mfa_enabled' => false]);

        $user = $this->makeUser();
        $role = $this->grant($user, 'A1.1', ['view']);
        $role->forceFill(['requires_mfa' => true])->save();

        // Role requires MFA, unenrolled → switch still means "not required".
        $this->assertFalse($user->fresh()->requiresMfa());

        // An enrolled secret is ignored too — login goes straight through.
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret, 'mfa_enabled_at' => now()])->save();
        $this->assertFalse($user->fresh()->mfaEnabled());

        $this->post('/login', ['email' => $user->email, 'password' => 'Str0ng!Passw0rd'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    /** With the switch on (default), the require-MFA middleware still
     *  forces an unenrolled MFA-role user to the setup page. */
    public function test_mfa_master_switch_on_keeps_enforcement(): void
    {
        config(['security.mfa_enabled' => true]);

        $user = $this->makeUser();
        $role = $this->grant($user, 'A1.1', ['view']);
        $role->forceFill(['requires_mfa' => true])->save();

        $this->assertTrue($user->fresh()->requiresMfa());
        $this->actingAs($user)->get('/users')->assertRedirect(route('mfa.setup'));
    }
}
