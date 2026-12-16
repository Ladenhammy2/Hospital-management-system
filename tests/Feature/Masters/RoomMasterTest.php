<?php

namespace Tests\Feature\Masters;

use App\Models\AuditEntry;
use App\Models\Clinic;
use App\Models\Company;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A2.4 — Room master: gating, CRUD + audit, clinic FK, room type enum. */
class RoomMasterTest extends TestCase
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
        $company = Company::firstOrCreate(['code' => 'TEST'], ['name' => 'Test Co', 'is_active' => true]);

        $role = new Role;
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

    protected function payload(User $user, array $overrides = []): array
    {
        $clinic = Clinic::factory()->create(
            array_filter(['company_id' => $user->company_id])
        );

        return array_merge([
            'code' => 'R-201',
            'name' => 'Consult Room 201',
            'description' => null,
            'display_order' => 1,
            'active' => true,
            'clinic_id' => $clinic->id,
            'room_type' => 'consultation',
            'location' => '2nd floor',
            'facility_ids' => [],
        ], $overrides);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/masters/rooms')->assertRedirect('/login');
    }

    public function test_every_capability_is_denied_without_permission(): void
    {
        $user = $this->makeUser();
        $room = Room::factory()->create();

        $this->actingAs($user)->get('/masters/rooms')->assertForbidden();
        $this->actingAs($user)->post('/masters/rooms', $this->payload($user))->assertForbidden();
        $this->actingAs($user)->put("/masters/rooms/{$room->id}", [])->assertForbidden();
        $this->actingAs($user)->delete("/masters/rooms/{$room->id}")->assertForbidden();

        $this->assertDatabaseHas('audit_entries', ['action' => 'denied', 'page_key' => 'A2.4']);
    }

    public function test_create_validates_clinic_tenant_and_type(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.4', ['view', 'create']);

        $foreign = Clinic::factory()->create();
        $this->actingAs($user)
            ->post('/masters/rooms', $this->payload($user, ['clinic_id' => $foreign->id]))
            ->assertSessionHasErrors('clinic_id');

        $this->actingAs($user)
            ->post('/masters/rooms', $this->payload($user, ['room_type' => 'operating']))
            ->assertSessionHasErrors('room_type');

        $this->actingAs($user)
            ->post('/masters/rooms', $this->payload($user))
            ->assertSessionHasNoErrors();

        $room = Room::where('code', 'R-201')->firstOrFail();
        $this->assertSame('consultation', $room->room_type);
        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A2.4']);
    }

    public function test_update_and_soft_delete(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A2.4', ['view', 'edit', 'void']);
        $clinic = Clinic::factory()->create(['company_id' => $user->company_id]);
        $room = Room::factory()->create([
            'company_id' => $user->company_id, 'clinic_id' => $clinic->id, 'room_type' => 'procedure',
        ]);

        $this->actingAs($user)
            ->put("/masters/rooms/{$room->id}", $this->payload($user, [
                'code' => $room->code, 'name' => 'Renamed Room', 'clinic_id' => $clinic->id,
            ]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed Room', $room->fresh()->name);

        $this->actingAs($user)->delete("/masters/rooms/{$room->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('rooms', ['id' => $room->id]);
    }
}
