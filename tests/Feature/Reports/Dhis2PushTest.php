<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Dhis2Push;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use App\Services\Dhis2PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** V-13 DHIS2 outbound — the endpoint/token config (write-only
 *  secret), the live POST of B14.10's dataValueSet, and the
 *  `dhis2_pushes` audit trail echoing the import summary back. */
class Dhis2PushTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        \App\Support\TenantContext::set($this->company->id, $this->branch->id);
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

    protected function enableOutbound(): void
    {
        Setting::set('dhis2.outbound', [
            'enabled' => true,
            'endpoint_url' => 'https://dhis2.moh.example',
            'api_token' => 'd2pat_abc123',
        ], $this->company->id, 'json', 'reporting');
    }

    public function test_config_save_rides_the_export_capability_and_keeps_the_token_secret(): void
    {
        $user = $this->makeUser(['B14.10' => ['view']]);
        // View alone cannot reconfigure the channel.
        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => true, 'endpoint_url' => 'https://dhis2.moh.example',
        ])->assertForbidden();

        $user = $this->makeUser(['B14.10' => ['view', 'export']]);
        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => true, 'endpoint_url' => 'https://dhis2.moh.example',
            'api_token' => 'd2pat_abc123',
        ])->assertSessionDoesntHaveErrors();

        $config = Dhis2PushService::config($this->company->id);
        $this->assertTrue($config['enabled']);
        $this->assertSame('d2pat_abc123', $config['api_token']);

        // Blank keeps the stored token.
        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => true, 'endpoint_url' => 'https://dhis2.moh.example',
            'api_token' => '',
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame('d2pat_abc123', Dhis2PushService::config($this->company->id)['api_token']);
    }

    public function test_enabled_config_requires_endpoint_and_token(): void
    {
        $user = $this->makeUser(['B14.10' => ['view', 'export']]);

        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => true, 'endpoint_url' => '', 'api_token' => 'x',
        ])->assertSessionHasErrors('endpoint_url');

        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => true, 'endpoint_url' => 'https://dhis2.moh.example', 'api_token' => '',
        ])->assertSessionHasErrors('api_token');

        // Disabled config may be saved incomplete.
        $this->actingAs($user)->put('/reports/dhis2-outbound', [
            'enabled' => false,
        ])->assertSessionDoesntHaveErrors();
    }

    public function test_push_posts_the_dataset_and_records_the_import_summary(): void
    {
        $user = $this->makeUser(['B14.10' => ['view', 'export']]);
        $this->enableOutbound();

        Http::fake(fn () => Http::response([
            'status' => 'SUCCESS',
            'importCount' => ['imported' => 2, 'updated' => 0, 'ignored' => 0, 'deleted' => 0],
        ], 200));

        $month = now()->subMonth()->format('Y-m');
        $this->actingAs($user)->post('/reports/dhis2-push', ['month' => $month])
            ->assertSessionDoesntHaveErrors();

        Http::assertSent(fn ($r) =>
            $r->url() === 'https://dhis2.moh.example/api/dataValueSets'
            && $r->hasHeader('ApiToken', 'd2pat_abc123')
            && $r['dataSet'] !== null && $r['period'] !== null && $r['orgUnit'] !== null
        );

        $push = Dhis2Push::first();
        $this->assertNotNull($push);
        $this->assertSame('sent', $push->status);
        $this->assertSame($month, $push->period);
        $this->assertSame('SUCCESS', $push->import_summary['status']);
        $this->assertSame(2, $push->import_summary['importCount']['imported']);
        $this->assertSame($user->id, $push->pushed_by);
    }

    public function test_a_rejected_dataset_records_a_failed_push(): void
    {
        $user = $this->makeUser(['B14.10' => ['view', 'export']]);
        $this->enableOutbound();

        Http::fake(fn () => Http::response(['status' => 'ERROR', 'message' => 'bad orgUnit'], 409));

        $month = now()->subMonth()->format('Y-m');
        $this->actingAs($user)->post('/reports/dhis2-push', ['month' => $month])
            ->assertSessionHas('error');

        $push = Dhis2Push::first();
        $this->assertSame('failed', $push->status);
        $this->assertStringContainsString('409', $push->error);
        $this->assertSame('ERROR', $push->import_summary['status']);
    }

    public function test_an_unconfigured_channel_refuses_before_any_row(): void
    {
        $user = $this->makeUser(['B14.10' => ['view', 'export']]);

        $this->actingAs($user)->post('/reports/dhis2-push', [
            'month' => now()->subMonth()->format('Y-m'),
        ])->assertSessionHasErrors('outbound');

        $this->assertSame(0, Dhis2Push::count());
    }

    public function test_push_needs_the_export_capability(): void
    {
        $user = $this->makeUser(['B14.10' => ['view']]);
        $this->enableOutbound();

        $this->actingAs($user)->post('/reports/dhis2-push', [
            'month' => now()->subMonth()->format('Y-m'),
        ])->assertForbidden();
    }
}
