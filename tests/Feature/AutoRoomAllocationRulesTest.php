<?php

namespace Tests\Feature;

use App\Enums\RolesEnum;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Pipelines\Registration\RoomAllocationPipe;
use App\Services\Payments\PaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AutoRoomAllocationRulesTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Accommodation $residence;

    private AccommodationBlock $block;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();

        $venue = EventVenue::create(['name' => 'KNUST', 'region_id' => 1, 'location' => 'Kumasi', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV', 'venue_id' => $venue->id,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->residence = Accommodation::create(['name' => 'Hall 2', 'venue_id' => $venue->id, 'gender' => 'A', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->block = AccommodationBlock::create(['name' => 'Block 1', 'residence_id' => $this->residence->id, 'total_rooms' => 1, 'total_floors' => 1, 'gender' => 'A', 'status' => 'Active', 'created_by' => 1, 'updated_by' => 1]);
    }

    private function room(int $beds = 4, string $type = 'Regular', ?int $specialAcc = null): AccommodationRoom
    {
        return AccommodationRoom::create([
            'room_no' => 100 + ++$this->seq, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $this->block->id, 'residence_id' => $this->residence->id,
            'total_occupants' => $beds, 'prefix' => '', 'suffix' => '', 'gender' => 'A', 'type' => $type, 'special_acc' => $specialAcc ?? 0, 'assign' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function option(string $description): EventFees
    {
        return EventFees::firstOrCreate(
            ['event_id' => $this->event->id, 'fee_type' => 'accommodation', 'description' => $description],
            ['fee_amount' => 1000, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]
        );
    }

    private function person(string $name, ?EventFees $option = null, int $needRoom = 1, ?int $batchNo = null): Registrant
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 4, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'whatsapp_number' => sprintf('+2335400%05d', $i),
            'email' => "a{$i}@example.com", 'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => $needRoom, 'emergency_contacts_name' => 'Contact', 'attendance_type' => 'In-Person',
            'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => 'Yes', 'token' => "AT{$i}", 'batch_no' => $batchNo ?? 0,
        ]);
        $registration = EventFees::firstOrCreate(['event_id' => $this->event->id, 'fee_type' => 'registration_fee'], ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'amount_paid' => 1000, 'amount_to_pay' => 1000]);

        return Registrant::create([
            'registration_no' => "EV-{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 1000,
            'accommodation_type' => ($option ?? $this->option('Accommodation'))->id, 'registration_type' => $registration->id,
        ]);
    }

    private function allocate(Registrant $record): string
    {
        return (new RoomAllocationPipe)->autoRoomAllocation(['registrant' => $record->stage, 'confirmed_registrant' => $record]);
    }

    public function test_payment_places_an_individual_but_never_a_batch_member(): void
    {
        $room = $this->room();
        $individual = $this->person('Individual');
        $batchMember = $this->person('Member', batchNo: 7);

        (new PaymentRecorder)->allocateRoomsFor(collect([$individual->stage, $batchMember->stage]));

        $this->assertSame($room->id, (int) $individual->fresh()->room_no);
        // Batches are placed by an admin from Batch Room Allocation instead.
        $this->assertNull($batchMember->fresh()->room_no);
    }

    public function test_people_who_did_not_ask_for_accommodation_are_not_placed(): void
    {
        $this->room();
        $dayVisitor = $this->person('Dayvisitor', needRoom: 0);

        $this->assertSame(RoomAllocationPipe::NOT_NEEDED, $this->allocate($dayVisitor));
        $this->assertSame(0, AssignedRoomEpisode::count());
    }

    public function test_a_paid_room_type_with_rooms_set_up_only_uses_those_and_waits_when_full(): void
    {
        $single = $this->option('1 in a room without AC');
        $lookup = Dropdown::create(['lookup_code_id' => 9, 'full_name' => '1 in a room without AC', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $singleRoom = $this->room(beds: 1, type: 'Special', specialAcc: $lookup->id);
        $this->room(beds: 4); // ordinary room with space

        $first = $this->person('First', $single);
        $second = $this->person('Second', $single);

        $this->assertSame(RoomAllocationPipe::PLACED, $this->allocate($first));
        $this->assertSame($singleRoom->id, (int) $first->fresh()->room_no);

        // Regression: the second single-room buyer used to be put in the
        // 4-bed ordinary room. Now they wait for staff.
        $this->assertSame(RoomAllocationPipe::ROOM_TYPE_FULL, $this->allocate($second));
        $this->assertNull($second->fresh()->room_no);
        $this->assertSame(1, AssignedRoomEpisode::count());
    }

    public function test_a_room_type_with_no_rooms_set_up_uses_ordinary_rooms(): void
    {
        $ordinary = $this->room();
        $double = $this->person('Double', $this->option('2 in a room with AC'));

        $this->assertSame(RoomAllocationPipe::PLACED, $this->allocate($double));
        $this->assertSame($ordinary->id, (int) $double->fresh()->room_no);
    }

    public function test_a_person_with_duplicate_records_never_gets_a_second_bed(): void
    {
        $room = $this->room();
        $first = $this->person('Twice');
        $second = Registrant::create(['registration_no' => 'EV-DUP', 'stage_id' => $first->stage_id, 'event_id' => $this->event->id, 'total_fee' => 1000, 'accommodation_type' => $first->accommodation_type, 'registration_type' => $first->registration_type]);

        $this->assertSame(RoomAllocationPipe::PLACED, $this->allocate($second));
        $this->assertSame(RoomAllocationPipe::ALREADY_PLACED, $this->allocate($first));
        $this->assertSame(1, AssignedRoomEpisode::where('room_id', $room->id)->count());
    }

    public function test_manual_add_refuses_someone_already_placed_through_another_record(): void
    {
        $room = $this->room();
        $other = $this->room();
        $first = $this->person('Twice');
        $second = Registrant::create(['registration_no' => 'EV-DUP', 'stage_id' => $first->stage_id, 'event_id' => $this->event->id, 'total_fee' => 1000, 'accommodation_type' => $first->accommodation_type, 'registration_type' => $first->registration_type]);
        AssignedRoomEpisode::create(['room_id' => $room->id, 'event_id' => $this->event->id, 'registrant_id' => $second->id, 'checkin_date' => now()->toDateString(), 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));

        $this->actingAs($allocator)->post(route('add_roommate'), ['room_id' => $other->id, 'event_id' => $this->event->id, 'registration_no' => $first->registration_no])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'already assigned'));
        $this->assertSame(1, AssignedRoomEpisode::count());
    }

    public function test_callers_passing_form_data_still_work(): void
    {
        // The free-registration confirm path passes the submitted form as
        // 'registrant' (no event_id, no whatsapp_number); details are now
        // read from the database.
        $room = $this->room();
        $record = $this->person('Formpath');

        $outcome = (new RoomAllocationPipe)->autoRoomAllocation([
            'registrant' => ['id' => $record->stage_id, 'gender' => 4],
            'confirmed_registrant' => $record,
        ]);

        $this->assertSame(RoomAllocationPipe::PLACED, $outcome);
        $this->assertSame($room->id, (int) $record->fresh()->room_no);
    }

    public function test_assign_rooms_says_who_is_waiting_for_their_room_type(): void
    {
        $single = $this->option('1 in a room without AC');
        $lookup = Dropdown::create(['lookup_code_id' => 9, 'full_name' => '1 in a room without AC', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->room(beds: 1, type: 'Special', specialAcc: $lookup->id);
        BatchLog::create(['batch_no' => 9, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B9', 'total_registration_fees' => 0]);
        $this->person('First', $single, batchNo: 9);
        $this->person('Second', $single, batchNo: 9);

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));

        $this->actingAs($allocator)->from(route('batch_room_allocation'))->post(route('batch_room_allocation.assign'), ['batch_no' => 9])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Placed 1 person.')
                && str_contains($m, '1 waiting for a "1 in a room without AC" room: those rooms are full.'));
    }

    public function test_rooms_check_warns_about_paid_room_types_with_no_rooms(): void
    {
        $this->option('2 in a room with AC');
        $this->option('1 in a room without AC');

        $this->artisan('rooms:check', ['--event' => $this->event->id])
            ->expectsOutputToContain('"1 in a room without AC" has no Special rooms set up')
            ->assertSuccessful();
    }
}
