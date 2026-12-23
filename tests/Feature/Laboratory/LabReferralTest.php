<?php

namespace Tests\Feature\Laboratory;

use App\Models\Branch;
use App\Models\Company;
use App\Models\LabOrderItem;
use App\Models\LabReferral;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** B6.11 — referral lab tracking: the sendable bench and live lanes
 *  are current state; the history lane takes an optional send-out
 *  window (no dates = latest 50). */
class LabReferralTest extends TestCase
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

    protected function grant(User $user, array $caps = ['view'], string $pageKey = 'B6.11'): Role
    {
        $role = new Role;
        $role->forceFill([
            'name' => 'Test Role '.fake()->unique()->numberBetween(1, 9999),
            'data_scope' => 'facility',
            'company_id' => $user->company_id,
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

    /** A closed referral in the user's tenant — the item is scoped
     *  in-tenant too so the row maps fully through the global scopes. */
    protected function closedReferral(User $user, string $sentAt, string $status = 'received'): LabReferral
    {
        TenantContext::set($user->company_id, $user->branch_id);

        $item = LabOrderItem::factory()->create([
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);

        return LabReferral::factory()->create([
            'lab_order_item_id' => $item->id,
            'status' => $status,
            'sent_at' => $sentAt,
            'sent_by' => $user->id,
            'received_at' => $status === 'received' ? now() : null,
            'received_by' => $status === 'received' ? $user->id : null,
            'company_id' => $user->company_id,
            'branch_id' => $user->branch_id,
        ]);
    }

    public function test_page_is_denied_without_permission(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->get('/laboratory/referrals')->assertForbidden();
    }

    public function test_history_lane_takes_an_optional_date_range(): void
    {
        $user = $this->makeUser();
        $this->grant($user);

        $this->closedReferral($user, now()->subDays(10)->toDateString());
        $recent = $this->closedReferral($user, now()->toDateString());

        // No range — the history lane shows both.
        $this->actingAs($user)->get('/laboratory/referrals')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Laboratory/Referrals')
                ->has('history', 2));

        // A picked window bounds history by send-out date — and an
        // inverted range still resolves.
        $this->actingAs($user)->get('/laboratory/referrals'
            .'?from='.now()->subDays(3)->toDateString()
            .'&to='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('history', 1)
                ->where('history.0.id', $recent->id)
                ->where('filters.from', now()->subDays(3)->toDateString())
                ->where('filters.to', now()->toDateString()));

        $this->actingAs($user)->get('/laboratory/referrals'
            .'?from='.now()->toDateString()
            .'&to='.now()->subDays(3)->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('history', 1)
                ->where('history.0.id', $recent->id));
    }
}
