<?php

namespace Tests\Feature\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** B14 cross-report edges — the checks that span the whole suite rather
 *  than one service: every catalog route is a real registered URI, every
 *  report that follows the export convention actually streams CSV, every
 *  report renders cleanly on an empty window, and shared ReportRange
 *  validation rejects bad windows at the HTTP boundary. */
class ReportEdgesTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdmin(): User
    {
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);

        $admin = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $admin->forceFill(['company_id' => $company->id, 'branch_id' => $branch->id])->save();

        $role = new Role;
        $role->forceFill([
            'name' => 'Administrator',
            'is_system' => true,
            'data_scope' => 'all',
            'active' => true,
            'company_id' => $company->id,
        ]);
        $role->save();
        $admin->forceFill(['primary_role_id' => $role->id])->save();

        TenantContext::set($company->id, $branch->id);

        return $admin->fresh();
    }

    /** All registered GET URIs — resolved once per assertion. */
    private function getUris(): array
    {
        return collect(Route::getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods()))
            ->map(fn ($route) => $route->uri())
            ->all();
    }

    private function availableEntries(): array
    {
        return collect(config('reports.entries'))
            ->where('available', true)
            ->values()
            ->all();
    }

    public function test_every_available_catalog_route_is_a_registered_uri(): void
    {
        $uris = $this->getUris();

        foreach ($this->availableEntries() as $entry) {
            $this->assertContains($entry['route'], $uris,
                "catalog route '{$entry['route']}' ({$entry['key']}) is not registered");
        }
    }

    public function test_export_route_convention_matches_the_registry(): void
    {
        // Reports that stream CSV expose a `{route}-export` sibling route;
        // browse/dashboard surfaces deliberately do not.
        $withExport = ['B14.1', 'B14.2', 'B14.3', 'B14.4', 'B14.5', 'B14.6',
            'B14.7', 'B14.8', 'B14.9', 'B14.10', 'B14.12',
            'B9.9', 'B9.10', 'B12.2', 'B12.3', 'B12.5'];
        $noExport = ['B14.11', 'B6.7', 'A1.5', 'A1.7'];

        $uris = $this->getUris();
        $entries = collect(config('reports.entries'))->keyBy('key');

        foreach ($withExport as $key) {
            $route = $entries[$key]['route'];
            $this->assertContains("{$route}-export", $uris,
                "{$key} is expected to export but '{$route}-export' is not registered");
        }
        foreach ($noExport as $key) {
            $route = $entries[$key]['route'];
            $this->assertNotContains("{$route}-export", $uris,
                "{$key} should have no export route but '{$route}-export' is registered");
        }
    }

    public function test_every_registered_catalog_export_streams_csv(): void
    {
        $admin = $this->makeAdmin();
        $uris = $this->getUris();

        foreach ($this->availableEntries() as $entry) {
            $exportUri = "{$entry['route']}-export";
            if (! in_array($exportUri, $uris)) {
                continue;
            }
            TenantContext::set($admin->company_id, $admin->branch_id);
            $response = $this->actingAs($admin)->get("/{$exportUri}");
            $response->assertOk("export route '{$exportUri}' ({$entry['key']}) must respond");
            $this->assertStringContainsString('text/csv',
                (string) $response->headers->get('content-type'),
                "export route '{$exportUri}' ({$entry['key']}) must stream CSV");
        }
    }

    public function test_every_available_catalog_route_renders_on_an_empty_window(): void
    {
        $admin = $this->makeAdmin();

        foreach ($this->availableEntries() as $entry) {
            TenantContext::set($admin->company_id, $admin->branch_id);
            $this->actingAs($admin)
                ->get("/{$entry['route']}?from=1990-01-01&to=1990-01-02")
                ->assertOk("empty-window render failed for '{$entry['route']}' ({$entry['key']})");
        }
    }

    public function test_inverted_window_is_rejected_with_a_validation_error(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get('/reports/daily-opd?from=2025-06-30&to=2025-06-01')
            ->assertSessionHasErrors('from');
    }

    public function test_window_over_max_days_is_rejected_with_a_validation_error(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get('/reports/revenue?from=2020-01-01&to=2025-12-31')
            ->assertSessionHasErrors('to');
    }
}
