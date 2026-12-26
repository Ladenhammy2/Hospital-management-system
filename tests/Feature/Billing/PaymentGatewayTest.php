<?php

namespace Tests\Feature\Billing;

use App\Models\Branch;
use App\Models\Company;
use App\Models\IntegrationKey;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PaymentRequest;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentGateway;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** V-13 payment gateway — the outbound initiation (cashier raises a
 *  request, provider gets it) and the inbound callback (payment-scope
 *  key authenticates; the payload only names OUR provider_ref, and
 *  settlement runs through the cashier path's invariants). */
class PaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function makeUser(array $caps = []): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill(['company_id' => $this->company->id, 'branch_id' => $this->branch->id])->save();

        if ($caps) {
            $role = new Role;
            $role->forceFill([
                'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
                'data_scope' => 'facility', 'active' => true, 'company_id' => $this->company->id,
            ]);
            $role->save();
            foreach ($caps as $key => $list) {
                RolePermission::create(array_merge(
                    ['role_id' => $role->id, 'page_key' => $key],
                    collect(['view', 'create', 'edit', 'void', 'approve', 'export'])
                        ->mapWithKeys(fn ($c) => ['can_'.$c => in_array($c, $list)])->all()
                ));
            }
            $user->forceFill(['primary_role_id' => $role->id])->save();
            $user->refresh();
        }

        return $user;
    }

    protected function openInvoice(float $total = 200): Invoice
    {
        $invoice = Invoice::create([
            'patient_id' => Patient::factory()->create([
                'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            ])->id,
            'invoice_number' => 'INV-G'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'status' => 'unpaid',
            'total' => $total,
            'paid_total' => 0,
            'source_type' => 'manual',
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Consultation', 'quantity' => 1,
            'unit_price' => $total, 'total' => $total,
        ]);

        return $invoice;
    }

    protected function enableGateway(string $provider = 'log'): void
    {
        Setting::set('payment.gateway', [
            'enabled' => true, 'provider' => $provider, 'method' => 'mobile',
            'api_key' => $provider === 'generic_http' ? 'pg-key' : '',
            'endpoint_url' => $provider === 'generic_http' ? 'https://pay.example/request' : '',
        ], $this->company->id, 'json', 'billing');
    }

    /** [IntegrationKey, plaintext-token] pinned to this tenant. */
    protected function callbackKey(string $scope = 'payment'): array
    {
        return IntegrationKey::mint('mpesa-callback', $scope);
    }

    // ---------------- A9.22 settings ----------------

    public function test_settings_page_gating_and_write_only_key(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/settings/payment-gateway')->assertForbidden();

        $user = $this->makeUser(['A9.22' => ['view', 'edit']]);
        $this->actingAs($user)->get('/settings/payment-gateway')->assertOk();

        $this->actingAs($user)->put('/settings/payment-gateway', [
            'enabled' => true, 'provider' => 'generic_http', 'method' => 'mobile',
            'api_key' => 'sekret', 'endpoint_url' => 'https://pay.example/request',
        ])->assertSessionDoesntHaveErrors();

        $config = PaymentGateway::config($this->company->id);
        $this->assertTrue($config['enabled']);
        $this->assertSame('sekret', $config['api_key']);

        // Blank keeps the stored key.
        $this->actingAs($user)->put('/settings/payment-gateway', [
            'enabled' => true, 'provider' => 'generic_http', 'method' => 'card',
            'api_key' => '', 'endpoint_url' => 'https://pay.example/request',
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame('sekret', PaymentGateway::config($this->company->id)['api_key']);

        // Cash can never be the settlement channel.
        $this->actingAs($user)->put('/settings/payment-gateway', [
            'enabled' => true, 'provider' => 'log', 'method' => 'cash',
        ])->assertSessionHasErrors('method');
    }

    // ---------------- initiate ----------------

    public function test_initiate_requires_an_enabled_gateway(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $invoice = $this->openInvoice();

        $this->expectException(ValidationException::class);
        app(PaymentGateway::class)->initiate($invoice, '0712000111', $user);
    }

    public function test_initiate_raises_one_open_request_per_invoice(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice(350);

        $gateway = app(PaymentGateway::class);
        $req = $gateway->initiate($invoice, '0712000111', $user);

        $this->assertSame('initiated', $req->status);
        $this->assertSame(350.0, (float) $req->amount);
        $this->assertStringStartsWith('PRQ', $req->provider_ref);
        $this->assertSame('mobile', $req->method);

        // A second click hands back the live request — never a
        // duplicate provider charge.
        $again = $gateway->initiate($invoice, '0799000000', $user);
        $this->assertSame($req->id, $again->id);
        $this->assertSame(1, PaymentRequest::count());
    }

    public function test_sponsor_bills_cannot_raise_gateway_requests(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();

        $invoice = $this->openInvoice();
        $invoice->forceFill(['payer' => 'sponsor', 'collect_at_till' => false])->save();

        $this->expectException(ValidationException::class);
        app(PaymentGateway::class)->initiate($invoice, null, $user);
    }

    public function test_the_cashier_route_raises_the_request(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice();

        $this->actingAs($user)
            ->post("/payments/invoices/{$invoice->id}/payment-request", [
                'payer_phone' => '0712000111',
            ])->assertSessionDoesntHaveErrors();

        $this->assertSame(1, PaymentRequest::where('invoice_id', $invoice->id)->count());
    }

    // ---------------- callback auth ----------------

    public function test_the_callback_rejects_missing_and_wrong_scope_keys(): void
    {
        $this->postJson('/api/payments/callback', [
            'reference' => 'PRQ-1', 'status' => 'paid',
        ])->assertStatus(401);

        // A lab-analyzer key is a valid credential — but a callback is
        // outside its defined scope, so it gets the same generic 401.
        [, $labToken] = $this->callbackKey('lab_analyzer');
        $this->postJson('/api/payments/callback', [
            'reference' => 'PRQ-1', 'status' => 'paid',
        ], ['Authorization' => "Bearer {$labToken}"])->assertStatus(401);

        $this->assertDatabaseHas('security_alerts', ['type' => 'integration_auth_failed']);
    }

    public function test_an_unknown_reference_is_refused_and_audited(): void
    {
        [, $token] = $this->callbackKey();

        $this->postJson('/api/payments/callback', [
            'reference' => 'PRQ-UNKNOWN', 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(422)->assertJsonValidationErrors(['reference']);
    }

    // ---------------- settlement ----------------

    public function test_a_paid_callback_settles_through_the_cashier_path(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice(500);
        $req = app(PaymentGateway::class)->initiate($invoice, '0712', $user);

        [, $token] = $this->callbackKey();
        $response = $this->postJson('/api/payments/callback', [
            'reference' => $req->provider_ref,
            'status' => 'paid',
            'txn_ref' => 'MPESA-ABC123',
        ], ['Authorization' => "Bearer {$token}"]);

        $response->assertOk()->assertJsonPath('payment_request.status', 'paid');

        $fresh = $invoice->fresh();
        $this->assertSame('paid', $fresh->status);
        $this->assertSame(500.0, (float) $fresh->paid_total);

        $payment = $fresh->payments()->first();
        $this->assertNotNull($payment);
        $this->assertSame('mobile', $payment->method);
        $this->assertSame('MPESA-ABC123', $payment->reference);
        // V-8 — the request's provider_ref is the payment's client_ref.
        $this->assertSame($req->provider_ref, $payment->client_ref);
        // A channel, not a till — no cashier shift binds (F-6 is human).
        $this->assertNull($payment->cashier_shift_id);
        // The recorded actor is the locked machine account.
        $this->assertSame('locked', $payment->receivedBy?->status);

        $this->assertSame('paid', $req->fresh()->status);
        $this->assertNotNull($req->fresh()->paid_at);
    }

    public function test_a_replayed_paid_callback_returns_the_same_payment(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice(200);
        $req = app(PaymentGateway::class)->initiate($invoice, null, $user);
        [, $token] = $this->callbackKey();

        $this->postJson('/api/payments/callback', [
            'reference' => $req->provider_ref, 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->postJson('/api/payments/callback', [
            'reference' => $req->provider_ref, 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertSame(1, $invoice->fresh()->payments()->count());
        $this->assertSame(200.0, (float) $invoice->fresh()->paid_total);
    }

    public function test_a_failed_callback_closes_the_request_without_money(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice();
        $req = app(PaymentGateway::class)->initiate($invoice, null, $user);
        [, $token] = $this->callbackKey();

        $this->postJson('/api/payments/callback', [
            'reference' => $req->provider_ref, 'status' => 'failed',
            'error' => 'User cancelled the prompt',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();

        $fresh = $req->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertSame('User cancelled the prompt', $fresh->last_error);
        $this->assertSame(0, $invoice->fresh()->payments()->count());
        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_a_late_paid_callback_after_till_settlement_fails_cleanly(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway();
        $invoice = $this->openInvoice(300);
        $req = app(PaymentGateway::class)->initiate($invoice, null, $user);

        // The cashier settles the bill meanwhile.
        $invoice->forceFill(['paid_total' => 300, 'status' => 'paid'])->save();

        [, $token] = $this->callbackKey();
        $this->postJson('/api/payments/callback', [
            'reference' => $req->provider_ref, 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])->assertOk();

        $fresh = $req->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertStringContainsString('outstanding', $fresh->last_error);
        // The till's settlement stands — no double count.
        $this->assertSame(300.0, (float) $invoice->fresh()->paid_total);
    }

    public function test_generic_http_initiation_posts_to_the_endpoint(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway('generic_http');
        $invoice = $this->openInvoice(150);

        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response(['ok' => true], 200));

        $req = app(PaymentGateway::class)->initiate($invoice, '0712', $user);

        $this->assertSame('initiated', $req->status);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) =>
            $r->url() === 'https://pay.example/request'
            && $r->hasHeader('Authorization', 'Bearer pg-key')
            && $r['reference'] === $req->provider_ref
            && $r['amount'] === 150.0
        );
    }

    public function test_generic_http_failure_marks_the_request_failed(): void
    {
        $user = $this->makeUser(['B9.3' => ['view', 'create']]);
        $this->enableGateway('generic_http');
        $invoice = $this->openInvoice();

        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response('down', 503));

        $req = app(PaymentGateway::class)->initiate($invoice, null, $user);

        $this->assertSame('failed', $req->status);
        $this->assertStringContainsString('503', $req->last_error);
    }
}
