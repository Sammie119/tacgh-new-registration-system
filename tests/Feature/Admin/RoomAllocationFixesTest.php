<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoomAllocationFixesTest extends TestCase
{
    use RefreshDatabase;

    private const MALE = 3;

    private const FEMALE = 4;

    private Event $event;

    private EventVenue $venue;

    private User $allocator;

    private Accommodation $residence;

    private AccommodationBlock $block;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->venue = EventVenue::create(['name' => 'KNUST', 'region_id' => 1, 'location' => 'Kumasi', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->event = $this->makeEvent('Campmeeting 2026', $this->venue->id);
        $this->allocator = User::factory()->create(['event_id' => $this->event->id]);
        $this->allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->residence = Accommodation::create(['name' => 'Hall 1', 'venue_id' => $this->venue->id, 'created_by' => 1, 'updated_by' => 1]);
        $this->block = AccommodationBlock::create(['name' => 'Block 1', 'residence_id' => $this->residence->id, 'total_rooms' => 0, 'total_floors' => 1, 'gender' => 'A', 'created_by' => 1, 'updated_by' => 1]);
    }

    private function makeEvent(string $name, ?int $venueId): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV', 'venue_id' => $venueId,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function room(int $beds = 2, string $gender = 'A', ?Accommodation $residence = null, int $assign = 1): AccommodationRoom
    {
        $residence ??= $this->residence;

        return AccommodationRoom::create([
            'room_no' => 100 + ++$this->seq, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $this->block->id,
            'residence_id' => $residence->id, 'total_occupants' => $beds, 'prefix' => '', 'suffix' => '',
            'gender' => $gender, 'assign' => $assign, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    /** A paid-up adult registrant with a registration record. */
    private function person(string $name, int $gender = self::MALE, ?Event $event = null, ?string $regNo = null): Registrant
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => $gender,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => sprintf('+2335400%05d', $i), 'email' => "room{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0, 'confirmed' => 'Yes', 'token' => "RTOK{$i}",
        ]);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'amount_paid' => 0, 'amount_to_pay' => 0, 'approved' => 2]);

        // vw_registration (used for the age check) inner-joins event_fees, so
        // the record needs real fee types.
        $fees = fn (string $type) => EventFees::firstOrCreate(
            ['event_id' => $event->id, 'fee_type' => $type],
            ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]
        )->id;

        return Registrant::create([
            'registration_no' => $regNo ?? "REG-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => 0,
            'accommodation_type' => $fees('accommodation'), 'registration_type' => $fees('registration_fee'),
        ]);
    }

    private function add(Registrant $person, AccommodationRoom $room)
    {
        return $this->actingAs($this->allocator)->from(route('room', $room->id))->post(route('add_roommate'), [
            'room_id' => $room->id, 'event_id' => $this->event->id, 'registration_no' => $person->registration_no,
        ]);
    }

    private function transfer(Registrant $person, AccommodationRoom $room)
    {
        return $this->actingAs($this->allocator)->from(route('room', $room->id))->post(route('transfer_roommate'), [
            'room_id' => $room->id, 'event_id' => $this->event->id, 'registration_no' => $person->registration_no,
        ]);
    }

    // ---- Add / transfer / remove ----

    public function test_adding_keeps_record_and_assignment_in_step_and_is_logged(): void
    {
        $room = $this->room();
        $kwame = $this->person('Kwame');

        $this->add($kwame, $room)->assertSessionHas('success');

        $this->assertSame($room->id, (int) $kwame->fresh()->room_no);
        $this->assertSame(1, AssignedRoomEpisode::where(['room_id' => $room->id, 'registrant_id' => $kwame->id, 'active_flag' => 1])->count());
        $this->assertSame('Roommate added', Activity::where('log_name', 'rooms')->latest('id')->value('description'));
    }

    public function test_removing_a_roommate_clears_the_room_from_their_record(): void
    {
        // Regression: removal deleted the assignment but left room_no set.
        $room = $this->room();
        $kwame = $this->person('Kwame');
        $this->add($kwame, $room);
        $episode = AssignedRoomEpisode::where('registrant_id', $kwame->id)->first();

        $this->actingAs($this->allocator)->getJson("/execute_form/delete/roommate/{$episode->id}")->assertOk();

        $this->assertNull($kwame->fresh()->room_no);
        $this->assertSoftDeleted($episode);
        $this->assertSame('Roommate removed', Activity::where('log_name', 'rooms')->latest('id')->value('description'));
    }

    public function test_a_shared_registration_number_is_refused_not_guessed(): void
    {
        $room = $this->room();
        $kwame = $this->person('Kwame', regNo: 'EV-26-0007');
        $abena = $this->person('Abena', regNo: 'EV-26-0007');

        $this->add($kwame, $room)->assertSessionHas('error', 'Registration No. EV-26-0007 is shared by more than one person. Ask a system administrator to fix it before assigning a room.');

        $this->assertNull($kwame->fresh()->room_no);
        $this->assertNull($abena->fresh()->room_no);
        $this->assertSame(0, AssignedRoomEpisode::count());
    }

    public function test_a_person_from_another_event_is_not_found(): void
    {
        $other = $this->makeEvent('Other Event', $this->venue->id);
        $elsewhere = $this->person('Elsewhere', event: $other);

        $this->add($elsewhere, $this->room())->assertSessionHas('error');
        $this->assertNull($elsewhere->fresh()->room_no);
    }

    public function test_a_room_with_fewer_beds_than_occupants_counts_as_full(): void
    {
        // Regression: "full" was count == beds, so lowering Beds below the
        // occupants let more people in.
        $room = $this->room(beds: 3);
        foreach (['A', 'B', 'C'] as $n) {
            $this->add($this->person("Person{$n}"), $room);
        }
        $room->update(['total_occupants' => 2]);

        $this->add($this->person('Extra'), $room)->assertSessionHas('error');
        $this->assertSame(3, AssignedRoomEpisode::where(['room_id' => $room->id, 'active_flag' => 1])->count());
    }

    public function test_rooms_at_another_venue_are_refused(): void
    {
        $otherVenue = EventVenue::create(['name' => 'UCC', 'region_id' => 1, 'location' => 'Cape Coast', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $farAway = Accommodation::create(['name' => 'GUSS', 'venue_id' => $otherVenue->id, 'created_by' => 1, 'updated_by' => 1]);

        $this->add($this->person('Kwame'), $this->room(residence: $farAway))
            ->assertSessionHas('error');
    }

    public function test_gender_rule_blocks_mismatches_and_mixed_rooms_take_anyone(): void
    {
        $menOnly = $this->room(gender: 'M');
        $womenOnly = $this->room(gender: 'F');
        $mixed = $this->room(gender: 'A');
        $ama = $this->person('Ama', self::FEMALE);
        $kofi = $this->person('Kofi', self::MALE);

        $this->add($ama, $menOnly)->assertSessionHas('error', fn ($m) => str_contains($m, 'is for men only'));
        $this->add($kofi, $womenOnly)->assertSessionHas('error', fn ($m) => str_contains($m, 'is for women only'));
        $this->add($ama, $womenOnly)->assertSessionHas('success');
        $this->add($kofi, $mixed)->assertSessionHas('success');

        // Transfer obeys the same rule.
        $this->transfer($ama, $menOnly)->assertSessionHas('error');
        $this->assertSame($womenOnly->id, (int) $ama->fresh()->room_no);
    }

    public function test_only_a_super_admin_or_system_developer_can_fill_a_blocked_room_by_hand(): void
    {
        $blocked = $this->room(assign: 0);
        $kwame = $this->person('Kwame');

        $this->add($kwame, $blocked)->assertSessionHas('error', AccommodationRoom::BLOCKED_MESSAGE);
        $this->assertNull($kwame->fresh()->room_no);

        $superAdmin = User::factory()->create(['event_id' => $this->event->id]);
        $superAdmin->assignRole(Role::firstOrCreate(['name' => RolesEnum::SUPERADMIN->value]));
        $this->actingAs($superAdmin)->from(route('room', $blocked->id))->post(route('add_roommate'), [
            'room_id' => $blocked->id, 'event_id' => $this->event->id, 'registration_no' => $kwame->registration_no,
        ])->assertSessionHas('success');
        $this->assertSame($blocked->id, (int) $kwame->fresh()->room_no);
    }

    public function test_transfer_moves_the_person_and_their_record(): void
    {
        $from = $this->room();
        $to = $this->room();
        $kwame = $this->person('Kwame');
        $this->add($kwame, $from);

        $this->transfer($kwame, $from)->assertSessionHas('error', fn ($m) => str_contains($m, 'already in this room'));
        $this->transfer($kwame, $to)->assertSessionHas('success');

        $this->assertSame($to->id, (int) $kwame->fresh()->room_no);
        $this->assertSame($to->id, (int) AssignedRoomEpisode::where(['registrant_id' => $kwame->id, 'active_flag' => 1])->value('room_id'));
        // assertEquals: MySQL's JSON column reorders keys.
        $this->assertEquals(['from_room_id' => $from->id, 'room_id' => $to->id], collect(Activity::where('log_name', 'rooms')->latest('id')->first()->properties)->only(['from_room_id', 'room_id'])->all());
    }

    // ---- Room page ----

    public function test_room_page_query_count_does_not_grow_with_the_event(): void
    {
        $room = $this->room(beds: 4);
        $this->add($this->person('Inroom'), $room);
        foreach (range(1, 3) as $n) {
            $this->person("Few{$n}");
        }

        DB::enableQueryLog();
        $this->actingAs($this->allocator)->get(route('room', $room->id))->assertOk();
        $few = count(DB::getQueryLog());

        foreach (range(1, 30) as $n) {
            $this->person("Many{$n}");
        }
        DB::flushQueryLog();
        $response = $this->actingAs($this->allocator)->get(route('room', $room->id));
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertSame($few, $many, "Room page ran {$few} queries with 4 people but {$many} with 34.");
        // Add suggests only people without a room; the roommate is listed.
        $response->assertSee('INROOM');
        $response->assertSee('<option value="'.Registrant::where('stage_id', RegistrantStage::where('first_name', 'Many1')->value('id'))->value('registration_no').'">', false);
    }

    // ---- Room edits and totals ----

    public function test_room_edit_is_validated_and_beds_cannot_drop_below_occupants(): void
    {
        $room = $this->room(beds: 3);
        $this->add($this->person('A'), $room);
        $this->add($this->person('B'), $room);
        $form = ['name' => '', 'prefix' => '', 'suffix' => '', 'gender' => 'A', 'assign' => 1, 'type' => 'Regular'];

        $this->actingAs($this->allocator)->from(route('room', $room->id))
            ->post(route('room', $room->id), $form + ['total_occupants' => 'lots'])
            ->assertSessionHasErrors('total_occupants');

        $this->actingAs($this->allocator)->from(route('room', $room->id))
            ->post(route('room', $room->id), $form + ['total_occupants' => 1])
            ->assertSessionHas('error', 'This room has 2 people in it. Move some out before setting Beds below 2.');
        $this->assertSame(3, (int) $room->fresh()->total_occupants);

        $this->actingAs($this->allocator)->from(route('room', $room->id))
            ->post(route('room', $room->id), $form + ['total_occupants' => 2])
            ->assertSessionHas('success');
    }

    public function test_generating_rooms_counts_totals_instead_of_adding(): void
    {
        $admin = User::factory()->create(['event_id' => $this->event->id]);
        $admin->assignRole(Role::firstOrCreate(['name' => RolesEnum::SYSTEMADMIN->value]));
        $this->room();
        $this->room();
        $this->block->update(['total_rooms' => 2]);
        $this->residence->update(['total_rooms' => 2]);

        $this->actingAs($admin)->post(route('rooms'), [
            'block_id' => $this->block->id, 'residence_id' => $this->residence->id, 'total_rooms' => 2,
            'rooms' => [1 => ['room_no_from' => 201, 'room_no_to' => 203, 'floor_no' => 2, 'beds_per_room' => 2, 'prefix' => '', 'suffix' => '']],
        ])->assertSessionHas('success');

        // 2 existing + 3 new. The old code gave the residence 2 + (2 + 3) = 7.
        $this->assertSame(5, (int) $this->block->fresh()->total_rooms);
        $this->assertSame(5, (int) $this->residence->fresh()->total_rooms);
    }

    public function test_unknown_venue_is_not_found(): void
    {
        $admin = User::factory()->create(['event_id' => $this->event->id]);
        $admin->assignRole(Role::firstOrCreate(['name' => RolesEnum::SYSTEMADMIN->value]));

        $this->actingAs($admin)->get(route('accommodations', 999999))->assertNotFound();
    }

    // ---- rooms:check ----

    public function test_rooms_check_reports_without_changing_anything(): void
    {
        $room = $this->room(gender: 'M');
        $stale = $this->person('Stale');
        $stale->update(['room_no' => $room->id]); // record says a room, no assignment
        $this->residence->update(['total_rooms' => 99]);

        $this->artisan('rooms:check', ['--event' => $this->event->id])
            ->expectsOutputToContain('Room on record but no room assignment: 1')
            ->expectsOutputToContain('Hall 1: shows 99, has 1')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();

        $this->assertSame($room->id, (int) $stale->fresh()->room_no);
        $this->assertSame(99, (int) $this->residence->fresh()->total_rooms);
    }

    public function test_rooms_check_fix_only_clears_stale_numbers_and_recounts_totals(): void
    {
        $menOnly = $this->room(gender: 'M');
        $placed = $this->person('Placed', self::FEMALE);
        AssignedRoomEpisode::create(['room_id' => $menOnly->id, 'event_id' => $this->event->id, 'registrant_id' => $placed->id, 'checkin_date' => now()->toDateString(), 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $placed->update(['room_no' => $menOnly->id]);
        $stale = $this->person('Stale');
        $stale->update(['room_no' => $menOnly->id]);
        $this->residence->update(['total_rooms' => 99]);

        $this->artisan('rooms:check', ['--event' => $this->event->id, '--fix' => true])
            ->expectsOutputToContain('People in a room tagged for the other gender: 1')
            ->expectsOutputToContain('Fixed: cleared 1 stale room numbers.')
            ->assertSuccessful();

        $this->assertNull($stale->fresh()->room_no);
        $this->assertSame(1, (int) $this->residence->fresh()->total_rooms);
        // Never moves anyone or re-tags rooms.
        $this->assertSame($menOnly->id, (int) $placed->fresh()->room_no);
        $this->assertSame('M', $menOnly->fresh()->gender);
        $this->assertSame(1, AssignedRoomEpisode::where('active_flag', 1)->count());
    }
}
