<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\IntegrationKey;
use App\Models\LabAnalyzerMessage;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B6.10 ingest — the V-13 machine endpoint: every message
 *  authenticated (A-10 key, not a user session), validated,
 *  sanitised and logged; the key's pinned analyzer + branch are the
 *  defined mapping it cannot write outside of. */
class LabAnalyzerIngestTest extends TestCase
{
    use RefreshDatabase;

    protected function key(array $over = []): array
    {
        TenantContext::set(null, null);
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        TenantContext::set($company->id, $branch->id);

        return IntegrationKey::mint('cobas-6000', 'lab_analyzer', $over['expires_at'] ?? null);
    }

    public function test_unauthenticated_calls_get_a_generic_401_and_an_alert(): void
    {
        $this->key();

        $response = $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound', 'summary' => 'result frame',
        ]);
        $response->assertStatus(401)->assertJsonStructure(['message', 'correlation_id']);
        $response->assertJsonMissing(['token', 'key']);
        $this->assertDatabaseHas('security_alerts', ['type' => 'integration_auth_failed']);

        // A garbage bearer token fails the same way.
        $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound', 'summary' => 'x',
        ], ['Authorization' => 'Bearer ik_forged'])
            ->assertStatus(401);
    }

    public function test_revoked_and_expired_keys_are_rejected(): void
    {
        [$key, $token] = $this->key();
        $key->forceFill(['revoked_at' => now()])->saveQuietly();

        $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound', 'summary' => 'x',
        ], ['Authorization' => "Bearer {$token}"])->assertStatus(401);

        [, $expiredToken] = IntegrationKey::mint('old-analyzer', 'lab_analyzer', now()->subDay());
        $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound', 'summary' => 'x',
        ], ['Authorization' => "Bearer {$expiredToken}"])->assertStatus(401);
    }

    public function test_a_valid_key_logs_the_frame_under_its_pinned_mapping(): void
    {
        [$key, $token] = $this->key();

        $response = $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'inbound',
            'message_type' => 'ORU^R01',
            'external_ref' => 'ACC-001',
            'summary' => 'Result frame — 3 analytes',
            'payload' => "MSH|^~\\&|COBAS...\nOBR|1|ACC-001|...",
            'analyzer_name' => 'EVIL-SPOOFED-NAME',
        ], ['Authorization' => "Bearer {$token}"]);

        $response->assertCreated()->assertJsonStructure(['id', 'status', 'correlation_id']);

        $row = LabAnalyzerMessage::withoutGlobalScopes()->find($response->json('id'));
        // V-13 defined mapping — the analyzer identity comes from the
        // key, not the payload; a spoofed name cannot land.
        $this->assertEquals('cobas-6000', $row->analyzer_name);
        $this->assertEquals('inbound', $row->direction);
        $this->assertEquals('received', $row->status);
        $this->assertEquals('ORU^R01', $row->message_type);
        $this->assertEquals($key->company_id, $row->company_id);
        $this->assertEquals($key->branch_id, $row->branch_id);
        $this->assertStringContainsString('MSH|', $row->payload);
    }

    public function test_validation_rejects_malformed_frames(): void
    {
        [, $token] = $this->key();

        // Missing summary + bad direction → 422, nothing logged.
        $this->postJson('/api/lab/analyzer-messages', [
            'direction' => 'sideways',
        ], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(422)->assertJsonValidationErrors(['direction', 'summary']);
        $this->assertEquals(0, LabAnalyzerMessage::count());
    }
}
