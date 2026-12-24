<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Admins correct a registrant's details (and fee choices) after registration. */
class RegistrantUpdateTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private int $titleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = $this->makeEvent();
        $this->titleId = Dropdown::create(['lookup_code_id' => 22, 'full_name' => 'Mr.', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
    }

    private function makeEvent(): Event
    {
        return Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function userWith(array $roles, ?Event $event = null): User
    {
        $user = User::factory()->create(['event_id' => ($event ?? $this->event)->id]);
        foreach ($roles as $name => $access) {
            $role = Role::firstOrCreate(['name' => $name]);
            $user->assignRole($role);
            AssignPermissionToRole::create([
                'user_id' => $user->id, 'role_id' => $role->id,
                'permission_id' => Permission::firstOrCreate(['name' => $access])->id,
                'created_by' => 1, 'updated_by' => 1,
            ]);
        }

        return $user;
    }

    private function fee(string $type, float $amount): EventFees
    {
        return EventFees::create(['event_id' => $this->event->id, 'fee_type' => $type, 'description' => "{$type} {$amount}", 'fee_amount' => $amount, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
    }

    private function stage(array $attrs = []): RegistrantStage
    {
        return RegistrantStage::create($attrs + [
            'title' => (string) $this->titleId, 'first_name' => 'Ama', 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '+233541234567', 'email' => 'ama@example.com',
            'address' => 'N/A', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English',
            'need_accommodation' => 0, 'emergency_contacts_name' => 'Kofi', 'emergency_contacts_phone_number' => '+233541234568',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'special_needs' => 'None',
            'token' => 'TOK1', 'batch_no' => 0,
        ]);
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'title' => [$this->titleId], 'first_name' => 'Abena', 'surname' => 'Mensah-Boateng', 'gender' => 1,
            'date_of_birth' => '1991-02-03', 'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '0249998888',
            'email' => 'abena@example.com', 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English, Twi',
            'need_accommodation' => 0, 'emergency_contacts_name' => 'Kofi', 'emergency_contacts_phone_number' => '0541234568',
            'disability' => 0, 'special_needs' => 'None', 'is_student' => 0,
        ], $overrides);
    }

    public function test_a_registrar_updates_the_details_and_sees_a_confirmation(): void
    {
        $stage = $this->stage();
        $registrar = $this->userWith([RolesEnum::REGISTRAR->value => 'Write']);

        $this->actingAs($registrar)->get("/execute_form/edit/registrant/{$stage->id}")->assertOk()->assertSee('Save changes');

        $this->actingAs($registrar)->from(route('all_registrant'))->put(route('registrants.update', $stage), $this->form())
            ->assertRedirect(route('all_registrant'))
            ->assertSessionHas('success', 'Registrant details updated successfully.');

        $stage->refresh();
        $this->assertSame('Abena', $stage->first_name);
        $this->assertSame('Mensah-Boateng', $stage->surname);
        $this->assertSame('+233249998888', $stage->phone_number);
        $this->assertSame('+233249998888', $stage->whatsapp_number);
        $this->assertSame('TOK1', $stage->token);
        $this->assertSame('N/A', $stage->address); // left blank: kept

        $log = Activity::where('description', 'Registrant details updated by admin')->sole();
        $this->assertSame(['Ama', 'Abena'], $log->properties['changes']['first_name']);
    }

    public function test_a_fee_change_recalculates_the_total(): void
    {
        $acc = $this->fee('accommodation', 300);
        $reg = $this->fee('registration_fee', 200);
        $cheaperAcc = $this->fee('accommodation', 100);
        $stage = $this->stage();
        Registrant::create(['registration_no' => 'EV-1', 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 500, 'accommodation_type' => $acc->id, 'registration_type' => $reg->id]);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'amount_paid' => 250, 'amount_to_pay' => 500, 'approved' => 1, 'payment_token' => 'P1']);
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->put(route('registrants.update', $stage), $this->form(['accommodation_fee' => $cheaperAcc->id, 'registration_fee' => $reg->id]))
            ->assertSessionHas('success');

        $record = Registrant::where('stage_id', $stage->id)->sole();
        $this->assertEquals(300, $record->total_fee);
        $this->assertEquals($cheaperAcc->id, $record->accommodation_type);
        $this->assertEquals(300, OnlinePayment::where('reg_id', $stage->id)->value('amount_to_pay'));
    }

    public function test_fees_below_what_is_already_paid_are_refused_and_nothing_is_saved(): void
    {
        $acc = $this->fee('accommodation', 300);
        $reg = $this->fee('registration_fee', 200);
        $cheaperAcc = $this->fee('accommodation', 100);
        $stage = $this->stage();
        Registrant::create(['registration_no' => 'EV-1', 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 500, 'accommodation_type' => $acc->id, 'registration_type' => $reg->id]);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'amount_paid' => 450, 'amount_to_pay' => 500, 'approved' => 1, 'payment_token' => 'P1']);
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->put(route('registrants.update', $stage), $this->form(['accommodation_fee' => $cheaperAcc->id, 'registration_fee' => $reg->id]))
            ->assertSessionHasErrors('accommodation_fee');

        $this->assertEquals(500, Registrant::where('stage_id', $stage->id)->value('total_fee'));
        $this->assertSame('Ama', $stage->fresh()->first_name);
    }

    public function test_bad_input_is_refused(): void
    {
        $stage = $this->stage();
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->put(route('registrants.update', $stage), $this->form(['phone_number' => '12345', 'first_name' => '']))
            ->assertSessionHasErrors(['phone_number', 'first_name']);
        // Not confirmed: no fees to change.
        $this->actingAs($admin)->put(route('registrants.update', $stage), $this->form(['accommodation_fee' => 1]))
            ->assertSessionHasErrors('accommodation_fee');
    }

    public function test_only_admins_and_registrars_with_write_access_can_edit(): void
    {
        $stage = $this->stage();

        foreach ([[RolesEnum::FINANCE->value => 'Write'], [RolesEnum::ROOMALLOCATOR->value => 'Write']] as $roles) {
            $user = $this->userWith($roles);
            $this->actingAs($user)->put(route('registrants.update', $stage), $this->form())->assertForbidden();
            $this->actingAs($user)->get("/execute_form/edit/registrant/{$stage->id}")->assertForbidden();
        }

        $readOnly = $this->userWith([RolesEnum::REGISTRAR->value => 'Read']);
        $this->actingAs($readOnly)->put(route('registrants.update', $stage), $this->form())->assertSessionHas('error');
        $this->actingAs($readOnly)->get("/execute_form/edit/registrant/{$stage->id}")->assertForbidden();

        $this->assertSame('Ama', $stage->fresh()->first_name);
    }

    public function test_a_registrant_of_another_event_cannot_be_edited(): void
    {
        $stage = $this->stage(['event_id' => $this->makeEvent()->id]);
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->put(route('registrants.update', $stage), $this->form())->assertNotFound();
        $this->actingAs($admin)->get("/execute_form/edit/registrant/{$stage->id}")->assertNotFound();
    }
}
