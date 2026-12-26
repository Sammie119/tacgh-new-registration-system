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
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BatchRoomAllocationStatusTest extends TestCase
{
    use RefreshDatabase;

    private const MALE = 3;

    private const FEMALE = 4;

    private Event $event;

    private User $allocator;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); // no SMS/WhatsApp jobs

        $venue = EventVenue::create(['name' => 'KNUST', 'region_id' => 1, 'location' => 'Kumasi', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV', 'venue_id' => $venue->id,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->allocator = User::factory()->create(['event_id' => $this->event->id]);
        $this->allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        BatchLog::create(['batch_no' => 7, 'event_id' => $this->event->id, 'email' => 'leader@example.com', 'confirmed' => 'No', 'token' => 'BTOK7', 'total_registration_fees' => 0]);
    }

    /** A residence with one Active block and one room. */
    private function room(string $residenceGender = 'A', string $roomGender = 'A', int $beds = 4, string $blockStatus = 'Active'): AccommodationRoom
    {
        $residence = Accommodation::create(['name' => 'Hall '.++$this->seq, 'venue_id' => $this->event->venue_id, 'gender' => $residenceGender, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $block = AccommodationBlock::create(['name' => 'Block '.$this->seq, 'residence_id' => $residence->id, 'total_rooms' => 1, 'total_floors' => 1, 'gender' => $roomGender, 'status' => $blockStatus, 'created_by' => 1, 'updated_by' => 1]);

        return AccommodationRoom::create([
            'room_no' => 100 + $this->seq, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $block->id, 'residence_id' => $residence->id,
            'total_occupants' => $beds, 'prefix' => '', 'suffix' => '', 'gender' => $roomGender, 'type' => 'Regular', 'assign' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    /**
     * A batch-7 member. $paid: 'full', 'none'. $confirmed=false means no
     * registration record yet.
     */
    private function member(string $name, int $gender = self::MALE, string $dob = '1990-01-01', string $paid = 'full', bool $confirmed = true, int $needRoom = 1, int $batchNo = 7): RegistrantStage
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => $gender, 'date_of_birth' => $dob,
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'whatsapp_number' => sprintf('+2335400%05d', $i),
            'email' => "b{$i}@example.com", 'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => $needRoom, 'emergency_contacts_name' => 'Contact', 'attendance_type' => 'In-Person',
            'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => $confirmed ? 'Yes' : 'No', 'token' => "BT{$i}", 'batch_no' => $batchNo,
        ]);
        if (! $confirmed) {
            return $stage;
        }

        $fee = fn ($type) => EventFees::firstOrCreate(['event_id' => $this->event->id, 'fee_type' => $type], ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
        Registrant::create([
            'registration_no' => "EV-{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 100,
            'accommodation_type' => $fee('accommodation'), 'registration_type' => $fee('registration_fee'),
        ]);
        if ($paid === 'full') {
            OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'amount_paid' => 100, 'amount_to_pay' => 100]);
        }

        return $stage;
    }

    private function place(RegistrantStage $stage, AccommodationRoom $room): void
    {
        $record = Registrant::where('stage_id', $stage->id)->first();
        AssignedRoomEpisode::create(['room_id' => $room->id, 'event_id' => $this->event->id, 'registrant_id' => $record->id, 'checkin_date' => now()->toDateString(), 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $record->update(['room_no' => $room->id]);
    }

    public function test_batch_table_shows_each_status_and_ignores_leftover_room_numbers(): void
    {
        $room = $this->room();
        $this->place($this->member('Placed'), $room);
        $this->member('Ready');
        $stale = $this->member('Stale');
        Registrant::where('stage_id', $stale->id)->update(['room_no' => $room->id]); // left behind, no assignment
        $this->member('Owing', paid: 'none');
        $this->member('Pending', confirmed: false);
        $this->member('Toddler', dob: now()->subYears(3)->toDateString());

        $response = $this->actingAs($this->allocator)->get(route('batch_room_allocation'));

        $response->assertOk();
        // Placed 1 · Eligible 2 (Ready + Stale: a leftover room number isn't a room) · Awaiting 1 · Not confirmed 1 · Under 6 1
        $response->assertViewHas('status_counts', fn ($counts) => $counts[7]->sum() === 6
            && $counts[7]['placed'] === 1 && $counts[7]['eligible'] === 2 && $counts[7]['awaiting_payment'] === 1
            && $counts[7]['unconfirmed'] === 1 && $counts[7]['under_6'] === 1);
        $response->assertSee('Assign Rooms');
        $response->assertSeeInOrder(['Need a room', 'Placed', 'Eligible now', 'Awaiting payment', 'Not confirmed', 'Under 6']);
    }

    public function test_assign_places_eligible_people_and_explains_the_rest(): void
    {
        $this->room(beds: 10);
        $ready = $this->member('Ready');
        $this->member('Toddler', dob: now()->subYears(3)->toDateString());
        $this->member('Owing', paid: 'none');

        $response = $this->actingAs($this->allocator)->from(route('batch_room_allocation'))
            ->post(route('batch_room_allocation.assign'), ['batch_no' => 7]);

        $response->assertSessionHas('success', fn ($m) => str_contains($m, 'Placed 1 person.')
            && str_contains($m, '1 under 6, staying with a parent')
            && str_contains($m, '1 awaiting payment'));
        $this->assertTrue(AssignedRoomEpisode::where('registrant_id', Registrant::where('stage_id', $ready->id)->value('id'))->exists());
    }

    public function test_women_blocked_by_a_male_residence_are_reported_not_hidden(): void
    {
        // Hall tagged Male with a Female room inside: automatic allocation
        // filters residences first, so the woman can't be placed.
        $room = $this->room(residenceGender: 'M', roomGender: 'F');
        $blockName = AccommodationBlock::find($room->block_id)->name;
        $this->member('Ama', self::FEMALE);

        $response = $this->actingAs($this->allocator)->from(route('batch_room_allocation'))
            ->post(route('batch_room_allocation.assign'), ['batch_no' => 7]);

        $response->assertSessionHas('error', fn ($m) => str_contains($m, '1 woman not placed: no free bed that automatic allocation can use for women'));

        $this->artisan('rooms:check', ['--event' => $this->event->id])
            ->expectsOutputToContain("is tagged Male but has blocks {$blockName} for others")
            ->assertSuccessful();
    }

    public function test_a_leftover_room_number_does_not_stop_automatic_placement(): void
    {
        // Regression: autoRoomAllocation treated room_no == candidate room as
        // "already assigned" even with no real assignment.
        $room = $this->room();
        $stale = $this->member('Stale');
        Registrant::where('stage_id', $stale->id)->update(['room_no' => $room->id]);

        $this->actingAs($this->allocator)->post(route('batch_room_allocation.assign'), ['batch_no' => 7])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Placed 1 person.'));

        $this->assertSame(1, AssignedRoomEpisode::where(['room_id' => $room->id, 'active_flag' => 1])->count());
    }

    public function test_members_popup_shows_statuses_with_a_fixed_number_of_queries(): void
    {
        $room = $this->room();
        $this->place($this->member('Placed'), $room);
        $this->member('Owing', paid: 'none');
        $this->member('Pending', confirmed: false);
        $this->member('Daytripper', needRoom: 0);

        $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7'); // warm-up: caches the user's roles
        DB::enableQueryLog();
        $response = $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7');
        $few = count(DB::getQueryLog());

        foreach (range(1, 10) as $n) {
            $this->member("Extra{$n}");
        }
        DB::flushQueryLog();
        $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7')->assertOk();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $response->assertSeeInOrder(['PLACED', 'Paid in full', 'Placed', 'Hall'], false);
        $response->assertSeeInOrder(['OWING', 'Not paid – GHS 100.00 due', 'Awaiting payment']);
        $response->assertSeeInOrder(['PENDING', 'Not registered yet', 'Not confirmed']);
        $response->assertSeeInOrder(['DAYTRIPPER', 'No room needed']);
        $response->assertDontSee('Disapproved');
        $this->assertSame($few, $many, "Popup ran {$few} queries for 4 members but {$many} for 14.");
    }

    public function test_rooms_check_reports_free_beds_in_blocked_blocks(): void
    {
        $this->room(beds: 5, blockStatus: 'Blocked');

        $this->artisan('rooms:check', ['--event' => $this->event->id])
            ->expectsOutputToContain('Free beds in blocks automatic allocation skips (status not Active): 5')
            ->assertSuccessful();
    }

    public function test_a_young_child_with_no_fee_shows_as_under_6_with_a_clear_payment_label(): void
    {
        // Live case: a 4-year-old registered free (GHS 0) showed "Not paid /
        // not cleared" and "Awaiting payment".
        $child = $this->member('Mayeyi', self::FEMALE, now()->subYears(4)->toDateString(), paid: 'none');
        Registrant::where('stage_id', $child->id)->update(['total_fee' => 0]);
        $unpaidToddler = $this->member('Kojo', dob: now()->subYears(3)->toDateString(), paid: 'none'); // has a fee, unpaid

        $this->actingAs($this->allocator)->get(route('batch_room_allocation'))
            ->assertViewHas('status_counts', fn ($counts) => ($counts[7]['under_6'] ?? 0) === 2 && ! isset($counts[7]['awaiting_payment']));

        $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7')
            ->assertSeeInOrder(['MAYEYI', 'age 4', 'No fee – needs finance clearance', 'Under 6 (with parent)'])
            ->assertSeeInOrder(['KOJO', 'age 3', 'Not paid – GHS 100.00 due', 'Under 6 (with parent)'])
            ->assertDontSee('Awaiting payment');
    }

    public function test_a_part_payment_shows_what_is_still_due(): void
    {
        $part = $this->member('Esi', self::FEMALE, paid: 'none');
        OnlinePayment::create(['reg_id' => $part->id, 'event_id' => $this->event->id, 'amount_paid' => 40, 'amount_to_pay' => 100]);

        $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7')
            ->assertSeeInOrder(['ESI', 'Part-paid – GHS 60.00 due', 'Awaiting payment']);
    }

    public function test_batches_can_be_searched_by_number_coordinator_email_or_phone(): void
    {
        BatchLog::create(['batch_no' => 20260101, 'event_id' => $this->event->id, 'email' => 'choir@example.com', 'phone_number' => '+233241112222', 'confirmed' => 'No', 'token' => 'BTOK8', 'total_registration_fees' => 0]);
        $found = fn (string $search) => $this->actingAs($this->allocator)->get(route('batch_room_allocation', ['search' => $search]))
            ->assertOk()->viewData('batches')->pluck('batch_no')->map(fn ($n) => (int) $n)->all();

        $this->assertSame([20260101], $found('202601'));
        $this->assertSame([7], $found('LEADER@'));
        $this->assertSame([20260101], $found('0241112222'));   // local format matches +233...
        $this->assertSame([20260101], $found('24111'));
        $this->assertSame([20260101, 7], $found(''));

        $this->actingAs($this->allocator)->get(route('batch_room_allocation', ['search' => 'nobody']))
            ->assertSee('No batches match &quot;nobody&quot;.', false)
            ->assertSee('Clear');
    }

    /** Someone who registered on their own (batch_no 0) and is listed in batch 7's upload; $included: the leader included them. */
    private function individualInBatch(string $name, bool $included = true, string $paid = 'full'): RegistrantStage
    {
        $stage = $this->member($name, paid: $paid, batchNo: 0);
        BatchUploadMatch::create([
            'batch_log_id' => BatchLog::where('batch_no', 7)->value('id'), 'event_id' => $this->event->id, 'row_no' => 1,
            'first_name' => $name, 'surname' => 'Test', 'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $stage->id,
            'included_at' => $included ? now() : null,
        ]);

        return $stage;
    }

    public function test_included_individuals_count_in_the_batch_columns(): void
    {
        $room = $this->room();
        $this->member('Own');                              // batch member, eligible
        $placed = $this->individualInBatch('HandPlaced');
        $this->individualInBatch('Waiting');               // included, paid, no room yet
        $this->individualInBatch('NotIncluded', included: false);

        $this->actingAs($this->allocator)->post(route('add_roommate'), ['registration_no' => Registrant::where('stage_id', $placed->id)->value('registration_no'), 'room_id' => $room->id, 'event_id' => $this->event->id])
            ->assertSessionHas('success');

        $this->actingAs($this->allocator)->get(route('batch_room_allocation'))
            ->assertViewHas('status_counts', fn ($counts) => $counts[7]->sum() === 3
                && $counts[7]['placed'] === 1 && $counts[7]['eligible'] === 2);
    }

    public function test_assign_rooms_places_included_individuals_too(): void
    {
        $this->room(beds: 4);
        $own = $this->member('Own');
        $included = $this->individualInBatch('Included');
        $left = $this->individualInBatch('LeftOut', included: false);

        $this->actingAs($this->allocator)->post(route('batch_room_allocation.assign'), ['batch_no' => 7])
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, 'Placed 2 people.'));

        $active = fn ($stage) => AssignedRoomEpisode::where('active_flag', 1)
            ->whereIn('registrant_id', Registrant::where('stage_id', $stage->id)->select('id'))->exists();
        $this->assertTrue($active($own));
        $this->assertTrue($active($included));
        $this->assertFalse($active($left));
    }

    public function test_members_popup_and_batch_page_show_an_included_individuals_room(): void
    {
        $room = $this->room();
        $included = $this->individualInBatch('Kwesi');
        $this->individualInBatch('Yaw', included: false);
        $this->place($included, $room);
        Registrant::where('stage_id', $included->id)->update(['room_no' => null]); // the batch page must not rely on room_no

        $this->actingAs($this->allocator)->get('/execute_form/view/batch_registrants/7')
            ->assertSeeInOrder(['KWESI', 'Included – registered individually', 'Placed', (string) $room->room_no])
            ->assertDontSee('YAW');

        $this->withSession(['registrant' => BatchLog::where('batch_no', 7)->first()])->get(route('registrant_page_batch'))
            ->assertOk()
            ->assertSee($room->room_no.' in Hall');
    }
}
