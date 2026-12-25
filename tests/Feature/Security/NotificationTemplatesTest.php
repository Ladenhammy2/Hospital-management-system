<?php

namespace Tests\Feature\Security;

use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Company;
use App\Models\NotificationTemplate;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\AppointmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A1.8 — notification templates: fixed catalogue, upsert-only, reset,
 *  merge-field rendering, and the two wiring consumers (reminder
 *  queue + PO mail) with built-in fallbacks. */
class NotificationTemplatesTest extends TestCase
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
        $user->refresh();

        return $role;
    }

    // ------------------------------------------------- admin surface

    public function test_view_requires_capability_and_lists_catalogue(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->get('/settings/notification-templates')->assertForbidden();

        $this->grant($user, 'A1.8', ['view']);
        $this->actingAs($user)->get('/settings/notification-templates')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/NotificationTemplates')
                ->has('rows', count(NotificationTemplate::KEYS)));

        $this->assertDatabaseHas('audit_entries', ['action' => 'view', 'page_key' => 'A1.8']);
    }

    public function test_update_upserts_and_forces_catalogue_channel(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/notification-templates/appointment.reminder', [
            'body' => 'Habari {{patient_name}}, kumbuka {{appointment_number}} tarehe {{date}}.',
            'is_active' => true,
            'channel' => 'pigeon', // ignored — channel comes from the catalogue
        ])->assertRedirect();

        $tpl = NotificationTemplate::where('template_key', 'appointment.reminder')->firstOrFail();
        $this->assertSame('sms', $tpl->channel);
        $this->assertNull($tpl->subject); // sms keys carry no subject
        $this->assertSame($user->company_id, $tpl->company_id);

        $this->assertDatabaseHas('audit_entries', ['action' => 'create', 'page_key' => 'A1.8']);
    }

    public function test_unknown_key_is_404_and_inactive_is_unresolved(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view', 'edit', 'void']);

        $this->actingAs($user)->put('/settings/notification-templates/not.real', [
            'body' => 'x', 'is_active' => true,
        ])->assertNotFound();

        $this->actingAs($user)->put('/settings/notification-templates/appointment.reminder', [
            'body' => 'text', 'is_active' => false,
        ]);
        $this->assertNull(NotificationTemplate::resolve('appointment.reminder'));

        $this->actingAs($user)->delete('/settings/notification-templates/appointment.reminder')
            ->assertRedirect();
        $this->assertSoftDeleted('notification_templates', ['template_key' => 'appointment.reminder']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'void', 'page_key' => 'A1.8']);
    }

    public function test_render_substitutes_and_strips_unknown_fields(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/notification-templates/appointment.reminder', [
            'body' => 'Hi {{patient_name}} — {{appointment_number}} — {{nonsense}} — {{date}}',
            'is_active' => true,
        ]);

        $tpl = NotificationTemplate::resolve('appointment.reminder');
        $out = $tpl->render(['patient_name' => 'Asha', 'appointment_number' => 'APT-1', 'date' => '01/02/2026']);

        $this->assertSame('Hi Asha — APT-1 —  — 01/02/2026', $out);
    }

    // ------------------------------------------------- wiring

    public function test_queued_reminder_carries_rendered_template_body(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view', 'edit']);

        $this->actingAs($user)->put('/settings/notification-templates/appointment.reminder', [
            'body' => 'Reminder {{patient_name}}: {{date}} {{start_time}} with {{doctor_name}}',
            'is_active' => true,
        ]);

        Appointment::factory()->create([
            'company_id' => $user->company_id,
            'appointment_date' => Carbon::tomorrow()->toDateString(),
            'status' => 'scheduled',
        ]);

        $queued = app(AppointmentService::class)->queueRemindersFor(Carbon::tomorrow(), null);

        $this->assertSame(1, $queued);
        $body = AppointmentReminder::firstOrFail()->body;
        $this->assertStringStartsWith('Reminder ', $body);
        $this->assertStringContainsString('08:00', $body);
        $this->assertStringNotContainsString('{{', $body);
    }

    public function test_queued_reminder_falls_back_without_template(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view']); // no template configured

        Appointment::factory()->create([
            'company_id' => $user->company_id,
            'appointment_date' => Carbon::tomorrow()->toDateString(),
            'status' => 'scheduled',
        ]);

        app(AppointmentService::class)->queueRemindersFor(Carbon::tomorrow(), null);

        $body = AppointmentReminder::firstOrFail()->body;
        $this->assertStringContainsString('reminder: appointment', $body);
    }

    public function test_po_mail_subject_uses_template_then_falls_back(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view', 'edit']);
        $this->actingAs($user);

        $order = new PurchaseOrder(['po_number' => 'PO-TEST-1']);
        $order->setRelation('company', $user->company);

        // No template → built-in subject.
        $mail = new \App\Mail\PurchaseOrderMail($order);
        $this->assertSame("Orden de compra PO-TEST-1 — {$user->company->name}", $mail->envelope()->subject);

        // Configured → template subject + intro body.
        (new NotificationTemplate())->forceFill([
            'company_id' => $user->company_id,
            'template_key' => 'po.email',
            'channel' => 'email',
            'subject' => 'PO {{po_number}} from {{company_name}}',
            'body' => "Dear {{supplier_name}},\nPlease find order {{po_number}} attached.",
            'is_active' => true,
        ])->save();

        $mail = new \App\Mail\PurchaseOrderMail($order);
        $this->assertSame("PO PO-TEST-1 from {$user->company->name}", $mail->envelope()->subject);
        $this->assertSame('emails.purchase-order', $mail->content()->view);
        $this->assertStringContainsString('Please find order PO-TEST-1', $mail->content()->with['intro']);
    }

    public function test_view_only_cannot_update(): void
    {
        $user = $this->makeUser();
        $this->grant($user, 'A1.8', ['view']);

        $this->actingAs($user)->put('/settings/notification-templates/appointment.reminder', [
            'body' => 'x', 'is_active' => true,
        ])->assertForbidden();
    }
}
