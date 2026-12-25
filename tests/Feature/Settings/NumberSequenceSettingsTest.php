<?php

namespace Tests\Feature\Settings;

use App\Models\AuditEntry;
use App\Models\NumberSequence;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A1.9 — number sequence settings: gating, forward-only counter,
 *  tenant scoping, audit. */
class NumberSequenceSettingsTest extends TestCase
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
        // A prior request may have cached primaryRole => null on this
        // instance — forceFill does not invalidate loaded relations.
        $user->refresh();

        return $role;
    }

    protected function seq(?int $companyId = null, array $attrs = []): NumberSequence
    {
        return NumberSequence::create(array_merge([
            'company_id' => $companyId ?? \App\Models\Company::firstOrFail()->id,
            'document_type' => 'TST',
            'prefix' => 'TST-',
            'next_number' => 5,
            'pad_length' => 6,
        ], $attrs));
    }

    public function test_view_requires_capability_and_is_audited(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/number-sequences')->assertForbidden();

        $this->grant($user, 'A1.9', ['view']);
        $this->actingAs($user)->get('/settings/number-sequences')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/NumberSequences'));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'view', 'page_key' => 'A1.9',
        ]);
    }

    public function test_edit_requires_edit_capability(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.9', ['view']);
        $seq = $this->seq($user->company_id);

        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'NEW-', 'next_number' => 5, 'pad_length' => 6,
            ])
            ->assertForbidden();
    }

    public function test_update_reconfigures_and_audits(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.9', ['view', 'edit']);
        $seq = $this->seq($user->company_id);

        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'X_', 'next_number' => 100, 'pad_length' => 8,
            ])
            ->assertRedirect();

        $seq->refresh();
        $this->assertSame('X_', $seq->prefix);
        $this->assertSame(100, $seq->next_number);
        $this->assertSame(8, $seq->pad_length);
        // Next issued number respects the new config.
        $this->assertSame('X_00000100',
            $seq->prefix.str_pad((string) $seq->next_number, $seq->pad_length, '0', STR_PAD_LEFT));

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'update', 'page_key' => 'A1.9',
        ]);
    }

    public function test_next_number_cannot_move_backwards(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.9', ['edit']);
        $seq = $this->seq($user->company_id, attrs: ['next_number' => 50]);

        // Backward jump refused — F-9.
        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'TST-', 'next_number' => 49, 'pad_length' => 6,
            ])
            ->assertSessionHasErrors('next_number');

        // Same value allowed.
        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'TST-', 'next_number' => 50, 'pad_length' => 6,
            ])
            ->assertSessionDoesntHaveErrors();

        $seq->refresh();
        $this->assertSame(50, $seq->next_number);
    }

    public function test_prefix_and_pad_validation(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.9', ['edit']);
        $seq = $this->seq($user->company_id);

        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'bad prefix!', 'next_number' => 5, 'pad_length' => 6,
            ])
            ->assertSessionHasErrors('prefix');

        $this->actingAs($user)
            ->put("/settings/number-sequences/{$seq->id}", [
                'prefix' => 'TST-', 'next_number' => 5, 'pad_length' => 99,
            ])
            ->assertSessionHasErrors('pad_length');
    }

    public function test_foreign_company_sequence_is_404(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.9', ['view', 'edit']);

        $other = \App\Models\Company::create(['code' => 'OTH', 'name' => 'Other', 'is_active' => true]);
        $foreign = $this->seq($other->id);

        $this->actingAs($user)
            ->put("/settings/number-sequences/{$foreign->id}", [
                'prefix' => 'HACK-', 'next_number' => 1, 'pad_length' => 6,
            ])
            ->assertNotFound();

        // And it never shows in this company's register.
        $this->actingAs($user)->get('/settings/number-sequences')
            ->assertInertia(fn ($p) => $p->where('rows', [])->etc());
    }

    public function test_export_requires_capability_and_streams_csv(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/number-sequences-export')->assertForbidden();

        $this->grant($user, 'A1.9', ['view', 'export']);
        $seq = $this->seq($user->company_id);
        $response = $this->actingAs($user)->get('/settings/number-sequences-export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('TST-', $response->streamedContent());

        $this->assertDatabaseHas('audit_entries', [
            'action' => 'export', 'page_key' => 'A1.9',
        ]);
    }
}
