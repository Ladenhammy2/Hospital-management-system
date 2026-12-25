<?php

namespace Tests\Feature\Operations;

use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Patient;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\SmsGateway;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A10.4 — SMS gateway settings + the sender driver flipping due
 *  reminders pending → sent/failed/skipped. */
class GatewaySettingsTest extends TestCase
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

    protected function dueReminder(User $user, ?string $phone = '0712000111'): AppointmentReminder
    {
        TenantContext::set($user->company_id, $user->branch_id);
        $appt = Appointment::factory()->create([
            'patient_id' => Patient::factory()->create([
                'company_id' => $user->company_id, 'branch_id' => $user->branch_id,
            ])->id,
        ]);

        return AppointmentReminder::create([
            'appointment_id' => $appt->id, 'channel' => 'sms',
            'phone' => $phone, 'body' => 'Reminder: appointment tomorrow',
            'status' => 'pending', 'scheduled_for' => now()->subHour(),
        ]);
    }

    protected function enableLogGateway(User $user): void
    {
        \App\Models\Setting::set('sms.gateway', [
            'enabled' => true, 'provider' => 'log',
            'sender_id' => 'CLINIC', 'api_key' => '', 'endpoint_url' => '',
        ], $user->company_id, 'json', 'messaging');
    }

    public function test_settings_page_gating_and_save(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/settings/sms-gateway')->assertForbidden();

        $this->grant($user, ['A10.4' => ['view', 'edit']]);
        $this->actingAs($user)->get('/settings/sms-gateway')->assertOk();

        $this->actingAs($user)->put('/settings/sms-gateway', [
            'enabled' => true, 'provider' => 'log', 'sender_id' => 'CLINIC',
        ])->assertSessionDoesntHaveErrors();

        $config = SmsGateway::config($user->company_id);
        $this->assertTrue($config['enabled']);
        $this->assertSame('log', $config['provider']);

        // api_key is write-only — a blank save keeps the stored secret.
        $this->actingAs($user)->put('/settings/sms-gateway', [
            'enabled' => true, 'provider' => 'generic_http',
            'sender_id' => 'CLINIC', 'api_key' => 'sekret',
            'endpoint_url' => 'https://sms.example/send',
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame('sekret', SmsGateway::config($user->company_id)['api_key']);

        $this->actingAs($user)->put('/settings/sms-gateway', [
            'enabled' => true, 'provider' => 'generic_http',
            'sender_id' => 'CLINIC', 'api_key' => '',
            'endpoint_url' => 'https://sms.example/send',
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame('sekret', SmsGateway::config($user->company_id)['api_key']);
    }

    public function test_http_provider_requires_endpoint_and_key(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.4' => ['view', 'edit']]);

        $this->actingAs($user)->put('/settings/sms-gateway', [
            'enabled' => true, 'provider' => 'generic_http', 'sender_id' => 'C',
        ])->assertSessionHasErrors('endpoint_url');

        // Disabled config may be saved incomplete — it can't send anyway.
        $this->actingAs($user)->put('/settings/sms-gateway', [
            'enabled' => false, 'provider' => 'generic_http',
        ])->assertSessionDoesntHaveErrors();
    }

    public function test_dispatch_sends_and_stamps(): void
    {
        $user = $this->makeUser();
        $reminder = $this->dueReminder($user);
        $this->enableLogGateway($user);

        $tally = app(SmsGateway::class)->dispatchDue($user->company_id);

        $this->assertSame(1, $tally['sent']);
        $fresh = $reminder->fresh();
        $this->assertSame('sent', $fresh->status);
        $this->assertNotNull($fresh->sent_at);
        $this->assertSame(1, $fresh->attempts);
    }

    public function test_disabled_gateway_defers_not_fails(): void
    {
        $user = $this->makeUser();
        $reminder = $this->dueReminder($user);
        // No config saved → disabled.

        $tally = app(SmsGateway::class)->dispatchDue($user->company_id);

        $this->assertSame(1, $tally['deferred']);
        $this->assertSame('pending', $reminder->fresh()->status);
    }

    public function test_blank_phone_skips_forever(): void
    {
        $user = $this->makeUser();
        $reminder = $this->dueReminder($user, null);
        $this->enableLogGateway($user);

        app(SmsGateway::class)->dispatchDue($user->company_id);
        $this->assertSame('skipped', $reminder->fresh()->status);
    }

    public function test_http_failure_retries_then_dies(): void
    {
        $user = $this->makeUser();
        $reminder = $this->dueReminder($user);
        \App\Models\Setting::set('sms.gateway', [
            'enabled' => true, 'provider' => 'generic_http',
            'sender_id' => 'CLINIC', 'api_key' => 'k',
            'endpoint_url' => 'https://sms.example/send',
        ], $user->company_id, 'json', 'messaging');

        Http::fake(fn () => Http::response('bad', 500));
        $gateway = app(SmsGateway::class);

        $gateway->dispatchDue($user->company_id);
        $this->assertSame('pending', $reminder->fresh()->status); // retry
        $this->assertSame(1, $reminder->fresh()->attempts);

        $gateway->dispatchDue($user->company_id);
        $gateway->dispatchDue($user->company_id);
        $this->assertSame('failed', $reminder->fresh()->status);
        $this->assertSame(3, $reminder->fresh()->attempts);
        $this->assertNotNull($reminder->fresh()->last_error);
    }

    public function test_flush_endpoint_scopes_to_actor_company(): void
    {
        $user = $this->makeUser();
        $this->grant($user, ['A10.4' => ['view', 'edit']]);
        $reminder = $this->dueReminder($user);
        $this->enableLogGateway($user);

        $this->actingAs($user)->post('/settings/sms-gateway/flush')
            ->assertSessionDoesntHaveErrors();
        $this->assertSame('sent', $reminder->fresh()->status);
    }
}
