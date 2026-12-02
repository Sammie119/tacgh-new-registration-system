<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Pipelines\Registration\RegistrantPipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Pipeline;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AttendanceAndDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function event(string $name = 'Campmeeting 2026'): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function user(RolesEnum $role, Event $event): User
    {
        $user = User::factory()->create(['event_id' => $event->id, 'name' => 'Desk Officer']);
        $user->assignRole(Role::firstOrCreate(['name' => $role->value]));

        return $user;
    }

    private function person(Event $event, string $name, array $record = []): RegistrantStage
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 1,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0,
            'confirmed' => 'Yes', 'token' => "TOK{$i}",
        ]);
        Registrant::create(array_merge(['registration_no' => "REG-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => 100], $record));

        return $stage;
    }

    private function attend(User $user, RegistrantStage $stage, string $action)
    {
        return $this->actingAs($user)->from(route('all_registrant'))
            ->post(route('registrant.attendance', $stage->id), ['action' => $action]);
    }

    // ---- Check-in / check-out ----

    public function test_check_in_records_time_and_who_and_is_logged(): void
    {
        $event = $this->event();
        $desk = $this->user(RolesEnum::ROOMALLOCATOR, $event);
        $kwame = $this->person($event, 'Kwame');

        $this->attend($desk, $kwame, 'check_in')
            ->assertRedirect(route('all_registrant'))
            ->assertSessionHas('success', 'KWAME TEST checked in.');

        $record = Registrant::where('stage_id', $kwame->id)->first();
        $this->assertNotNull($record->check_in);
        $this->assertSame($desk->id, (int) $record->check_in_by);
        $this->assertSame('Check in', Activity::where('log_name', 'attendance')->latest('id')->value('description'));
    }

    public function test_checking_in_twice_does_not_undo_it(): void
    {
        // Regression: the old link toggled, so a second click cleared the check-in.
        $event = $this->event();
        $desk = $this->user(RolesEnum::ROOMALLOCATOR, $event);
        $kwame = $this->person($event, 'Kwame', ['check_in' => '2026-12-01 09:00:00', 'check_in_by' => 99]);

        $this->attend($desk, $kwame, 'check_in')->assertSessionHas('error');

        $record = Registrant::where('stage_id', $kwame->id)->first();
        $this->assertSame('2026-12-01 09:00:00', (string) $record->check_in);
        $this->assertSame(99, (int) $record->check_in_by);
    }

    public function test_check_out_requires_a_check_in_and_undo_order_is_enforced(): void
    {
        $event = $this->event();
        $desk = $this->user(RolesEnum::ROOMALLOCATOR, $event);
        $kwame = $this->person($event, 'Kwame');

        $this->attend($desk, $kwame, 'check_out')->assertSessionHas('error', 'KWAME TEST has not checked in yet.');

        $this->attend($desk, $kwame, 'check_in');
        $this->attend($desk, $kwame, 'check_out')->assertSessionHas('success');
        $this->attend($desk, $kwame, 'undo_check_in')->assertSessionHas('error', "Undo KWAME TEST's check-out first.");

        $this->attend($desk, $kwame, 'undo_check_out')->assertSessionHas('success');
        $this->attend($desk, $kwame, 'undo_check_in')->assertSessionHas('success');

        $record = Registrant::where('stage_id', $kwame->id)->first();
        $this->assertNull($record->check_in);
        $this->assertNull($record->check_out);
        $this->assertNull($record->check_in_by);
    }

    public function test_attendance_is_limited_to_the_active_event_and_missing_people(): void
    {
        $event = $this->event();
        $other = $this->event('Other Event');
        $desk = $this->user(RolesEnum::ROOMALLOCATOR, $event);
        $elsewhere = $this->person($other, 'Elsewhere');

        $this->attend($desk, $elsewhere, 'check_in')->assertSessionHas('error');
        $this->assertNull(Registrant::where('stage_id', $elsewhere->id)->value('check_in'));

        $this->actingAs($desk)->from(route('all_registrant'))
            ->post(route('registrant.attendance', 999999), ['action' => 'check_in'])
            ->assertSessionHas('error');
    }

    public function test_attendance_cannot_be_changed_by_a_plain_link_or_by_finance(): void
    {
        $event = $this->event();
        $kwame = $this->person($event, 'Kwame');

        $this->actingAs($this->user(RolesEnum::ROOMALLOCATOR, $event))
            ->get('/admin/registrants/'.$kwame->id.'/attendance')
            ->assertStatus(405);
        $this->actingAs($this->user(RolesEnum::FINANCE, $event))
            ->post(route('registrant.attendance', $kwame->id), ['action' => 'check_in'])
            ->assertForbidden();

        $this->assertNull(Registrant::where('stage_id', $kwame->id)->value('check_in'));
    }

    public function test_all_registrants_shows_status_and_only_the_buttons_that_apply(): void
    {
        $event = $this->event();
        $desk = $this->user(RolesEnum::ROOMALLOCATOR, $event);
        $this->person($event, 'Notyet');
        $this->person($event, 'Arrived', ['check_in' => '2026-12-02 10:14:00', 'check_in_by' => $desk->id]);
        $this->person($event, 'Gone', ['check_in' => '2026-12-02 10:14:00', 'check_out' => '2026-12-05 08:00:00']);

        $response = $this->actingAs($desk)->get(route('all_registrant'));

        $response->assertOk();
        $response->assertSeeInOrder(['Gender', 'Phone', 'Room', 'Attendance']);
        $response->assertSeeInOrder(['GONE', 'Checked out', 'Out 5 Dec, 8:00 am', 'Undo check-out']);
        $response->assertSeeInOrder(['ARRIVED', 'Checked in', '2 Dec, 10:14 am · by Desk Officer', 'Check out', 'Undo']);
        $response->assertSeeInOrder(['NOTYET', 'Not checked in', 'value="check_in"'], false);
        $response->assertDontSee('ChckIn By');
    }

    // ---- Duplicate registration records ----

    public function test_people_with_duplicate_records_are_counted_once(): void
    {
        $event = $this->event();
        $kwame = $this->person($event, 'Kwame', ['registration_no' => 'REG-A', 'total_fee' => 300]);
        Registrant::create(['registration_no' => 'REG-B', 'stage_id' => $kwame->id, 'event_id' => $event->id, 'total_fee' => 300]);
        OnlinePayment::create(['reg_id' => $kwame->id, 'event_id' => $event->id, 'payment_mode' => 'Paystack', 'amount_to_pay' => 300, 'amount_paid' => 100]);
        $this->person($event, 'Abena', ['total_fee' => 200]);

        $finance = $this->user(RolesEnum::FINANCE, $event);
        $finances = $this->actingAs($finance)->get(route('payments'));
        $this->assertSame(1, substr_count($finances->getContent(), 'KWAME'));
        $finances->assertSee('REG-A');
        $finances->assertDontSee('REG-B');
        $finances->assertSeeInOrder(['All', '2'], false);

        $this->actingAs($finance)->get(route('outstanding_balances'))
            ->assertSee('Total outstanding: <span class="text-danger">GHS 400.00</span>', false);

        $admin = $this->user(RolesEnum::SYSTEMADMIN, $event);
        $this->actingAs($admin)->get(route('dashboard'))->assertViewHas('fees_expected', 500.0);
    }

    public function test_a_persons_record_is_always_their_earliest_one(): void
    {
        $event = $this->event();
        $kwame = $this->person($event, 'Kwame', ['registration_no' => 'REG-A']);
        Registrant::create(['registration_no' => 'REG-B', 'stage_id' => $kwame->id, 'event_id' => $event->id]);

        $this->assertSame('REG-A', $kwame->fresh()->stage->registration_no);
        $this->assertSame('REG-A', RegistrantStage::with('stage')->find($kwame->id)->stage->registration_no);
        $this->assertSame('REG-A', Registrant::primaryFor($kwame->id, $event->id)->registration_no);
    }

    public function test_a_removed_record_does_not_free_its_registration_number(): void
    {
        $event = $this->event();
        $first = $this->person($event, 'First', ['registration_no' => 'EV-26-0001']);
        $this->person($event, 'Second', ['registration_no' => 'EV-26-0002']);
        Registrant::where('stage_id', $first->id)->delete(); // e.g. removed from a batch

        $newcomer = RegistrantStage::create(array_merge(RegistrantStage::find($first->id)->only([
            'title', 'gender', 'date_of_birth', 'marital_status', 'nationality_id', 'address', 'position_held',
            'profession', 'residence_country_id', 'languages_spoken', 'need_accommodation', 'emergency_contacts_name',
            'attendance_type', 'event_id', 'disability',
        ]), ['first_name' => 'Newcomer', 'surname' => 'Test', 'phone_number' => '+233549999999', 'email' => 'new@example.com', 'token' => 'NEWTOK']));

        $result = Pipeline::send([
            'id' => $newcomer->id, 'event_id' => $event->id, 'amount_to_pay' => 0,
            'accommodation_fee' => 0, 'registration_fee' => 0,
        ])->through([RegistrantPipe::class])->thenReturn();

        // Two numbers were handed out before (one since removed), so the next is 0003, not 0002 again.
        $this->assertStringEndsWith('-0003', $result['registration_no']);
    }

    public function test_duplicates_report_lists_problems_without_changing_anything(): void
    {
        $event = $this->event();
        $kwame = $this->person($event, 'Kwame', ['registration_no' => 'REG-A']);
        Registrant::create(['registration_no' => 'REG-B', 'stage_id' => $kwame->id, 'event_id' => $event->id]);
        $abena = $this->person($event, 'Abena', ['registration_no' => 'REG-SAME']);
        $kofi = $this->person($event, 'Kofi', ['registration_no' => 'REG-SAME']);
        $before = Registrant::withTrashed()->count();

        $this->artisan('registrants:duplicates', ['--event' => $event->id])
            ->expectsOutputToContain('1 people with more than one registration record')
            ->expectsOutputToContain('1 registration numbers used by more than one record')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();

        $this->assertSame($before, Registrant::withTrashed()->count());
    }
}
