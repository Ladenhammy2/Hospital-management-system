<?php

namespace Tests\Feature\Operations;

use App\Models\Branch;
use App\Models\Company;
use App\Models\IntegrationKey;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B16.3 — the integration-key registry: gating per capability,
 *  mint/rotate revealing the plaintext exactly once (never a hash
 *  or a flash), revoke killing auth on the next call, and the §3.2
 *  data_scope ceiling bounding the register to the actor's branch. */
class IntegrationKeysTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Branch $branch;
    protected Branch $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        $this->otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
        TenantContext::set($this->company->id, $this->branch->id);
    }

    protected function makeUser(array $caps = [], string $dataScope = 'facility', ?Branch $branch = null): User
    {
        $user = User::factory()->create(['password' => 'Str0ng!Passw0rd', 'status' => 'active']);
        $user->forceFill([
            'company_id' => $this->company->id,
            'branch_id' => ($branch ?? $this->branch)->id,
        ])->save();

        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => $dataScope, 'active' => true, 'company_id' => $this->company->id,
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

        return $user->refresh();
    }

    protected function key(string $scope = 'lab_analyzer', ?Branch $branch = null): array
    {
        TenantContext::set($this->company->id, ($branch ?? $this->branch)->id);
        [$key, $token] = IntegrationKey::mint('cobas-6000', $scope);
        TenantContext::set($this->company->id, $this->branch->id);

        return [$key, $token];
    }

    public function test_the_page_is_capability_gated(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/integration-keys')->assertForbidden();

        $user = $this->makeUser(['B16.3' => ['view']]);
        $this->actingAs($user)->get('/settings/integration-keys')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/IntegrationKeys'));
    }

    public function test_mint_creates_a_hashed_key_and_reveals_the_token_once(): void
    {
        $user = $this->makeUser(['B16.3' => ['view', 'create']]);

        // View alone cannot mint.
        $viewer = $this->makeUser(['B16.3' => ['view']]);
        $this->actingAs($viewer)->post('/settings/integration-keys', [
            'name' => 'x', 'scope' => 'pacs', 'branch_id' => $this->branch->id,
        ])->assertForbidden();

        $response = $this->actingAs($user)->post('/settings/integration-keys', [
            'name' => 'mpesa-callback', 'scope' => 'payment',
            'branch_id' => $this->branch->id,
        ]);
        $response->assertOk()
            ->assertInertia(fn ($p) => $p
                ->component('Settings/IntegrationKeys')
                ->has('minted.token')
                ->where('minted.scope', 'payment'));

        $key = IntegrationKey::withoutGlobalScopes()->where('scope', 'payment')->first();
        $this->assertNotNull($key);
        $this->assertSame('mpesa-callback', $key->name);
        // Only the hash persisted — the plaintext lives only in the prop.
        $token = $response->original->getData()['page']['props']['minted']['token'] ?? null;
        $this->assertStringStartsWith('ik_', $token);
        $this->assertSame(hash('sha256', $token), $key->token_hash);
        $this->assertSame($this->branch->id, $key->branch_id);

        // A plain index render carries no secret.
        $this->actingAs($user)->get('/settings/integration-keys')
            ->assertInertia(fn ($p) => $p->where('minted', null));
    }

    public function test_mint_validates_scope_and_company_branch(): void
    {
        $user = $this->makeUser(['B16.3' => ['view', 'create']]);

        $this->actingAs($user)->post('/settings/integration-keys', [
            'name' => 'x', 'scope' => 'nonsense', 'branch_id' => $this->branch->id,
        ])->assertSessionHasErrors('scope');

        // A foreign-company branch is refused.
        $foreign = Branch::factory()->create();
        $this->actingAs($user)->post('/settings/integration-keys', [
            'name' => 'x', 'scope' => 'pacs', 'branch_id' => $foreign->id,
        ])->assertSessionHasErrors('branch_id');
    }

    public function test_rotate_revokes_the_old_and_mints_the_successor(): void
    {
        $user = $this->makeUser(['B16.3' => ['view', 'edit']]);
        [$old] = $this->key('pacs');

        $response = $this->actingAs($user)
            ->post("/settings/integration-keys/{$old->id}/rotate");

        $response->assertOk()->assertInertia(fn ($p) => $p->has('minted.token'));

        $old->refresh();
        $this->assertNotNull($old->revoked_at);

        $successor = IntegrationKey::withoutGlobalScopes()
            ->where('id', '>', $old->id)->first();
        $this->assertNotNull($successor);
        $this->assertSame('cobas-6000', $successor->name);
        $this->assertSame('pacs', $successor->scope);
        $this->assertSame($old->branch_id, $successor->branch_id);
    }

    public function test_revoke_kills_the_credential_immediately(): void
    {
        $user = $this->makeUser(['B16.3' => ['view', 'void']]);
        [$key, $token] = $this->key('payment');

        // The live key authenticates its endpoint.
        $this->postJson('/api/payments/callback', [
            'reference' => 'PRQ-1', 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])->assertStatus(422); // ref unknown → past auth

        $this->actingAs($user)
            ->post("/settings/integration-keys/{$key->id}/revoke")
            ->assertSessionDoesntHaveErrors();

        // The same credential now gets the generic 401 + alert.
        $this->postJson('/api/payments/callback', [
            'reference' => 'PRQ-1', 'status' => 'paid',
        ], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    public function test_the_branch_ceiling_hides_and_protects_other_facilities_keys(): void
    {
        [$foreignKey] = $this->key('lab_analyzer', $this->otherBranch);
        $scoped = $this->makeUser(['B16.3' => ['view', 'create', 'edit', 'void']], 'own');

        // Index hides the other facility's key.
        $this->actingAs($scoped)->get('/settings/integration-keys')
            ->assertInertia(fn ($p) => $p->where('scopeCeiling', 'branch')
                ->where('rows', fn ($rows) => collect($rows)->count() === 0));

        // Mint for another branch is refused + denied-audited.
        $this->actingAs($scoped)->post('/settings/integration-keys', [
            'name' => 'x', 'scope' => 'pacs', 'branch_id' => $this->otherBranch->id,
        ])->assertSessionHasErrors('branch_id');

        // Revoking another branch's key refuses too — with a denied audit.
        $this->actingAs($scoped)
            ->post("/settings/integration-keys/{$foreignKey->id}/revoke")
            ->assertSessionHasErrors('key');
        $this->assertNull($foreignKey->fresh()->revoked_at);
        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'B16.3']);
    }

    public function test_a_facility_scoped_admin_sees_the_whole_company_register(): void
    {
        $this->key('lab_analyzer', $this->otherBranch);
        $this->key('pacs', $this->branch);
        $admin = $this->makeUser(['B16.3' => ['view', 'create']], 'facility');

        $this->actingAs($admin)->get('/settings/integration-keys')
            ->assertInertia(fn ($p) => $p->where('scopeCeiling', 'company')
                ->where('rows', fn ($rows) => collect($rows)->count() === 2));

        // And may mint pinned to any company branch.
        $this->actingAs($admin)->post('/settings/integration-keys', [
            'name' => 'pacs-remote', 'scope' => 'pacs',
            'branch_id' => $this->otherBranch->id,
        ])->assertOk();

        $key = IntegrationKey::withoutGlobalScopes()->where('name', 'pacs-remote')->first();
        $this->assertSame($this->otherBranch->id, $key->branch_id);
    }
}
