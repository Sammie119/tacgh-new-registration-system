<?php

namespace Tests\Feature\Finance;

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
use Illuminate\Support\Facades\Bus;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** 0.00-fee registrants (e.g. Ascension Ministers): Finance clears them, rooms are assigned manually. */
class NoFeeClearanceTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $finance;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $venue = EventVenue::create(['name' => 'KNUST', 'region_id' => 1, 'location' => 'Kumasi', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->event = $this->makeEvent($venue->id);
        $this->finance = User::factory()->create(['event_id' => $this->event->id]);
        $this->finance->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));
    }

    private function makeEvent(?int $venueId = null): Event
    {
        return Event::create([
            'name' => 'Campmeeting '.(++$this->seq), 'description' => 'desc', 'code_prefix' => 'EV', 'venue_id' => $venueId,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function person(string $name, float $fee, ?Event $event = null): Registrant
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 3, 'date_of_birth' => '1970-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "n{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 64,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0, 'confirmed' => 'Yes', 'token' => "NF{$i}",
        ]);

        $fees = fn ($type) => EventFees::firstOrCreate(['event_id' => $event->id, 'fee_type' => $type], ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;

        return Registrant::create(['registration_no' => "AP26-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee,
            'accommodation_type' => $fees('accommodation'), 'registration_type' => $fees('registration_fee')]);
    }

    public function test_no_fee_registrants_get_their_own_tab_and_stay_out_of_the_money_tabs(): void
    {
        $this->person('Minister', 0);
        $this->person('Payer', 500);

        $page = $this->actingAs($this->finance)->get(route('payments'));
        $page->assertOk()->assertSee('MINISTER')->assertSee('PAYER')->assertSee('No fee');
        $this->assertSame(2, $page->viewData('status_counts')['all']);
        $this->assertSame(1, $page->viewData('status_counts')['unpaid']);
        $this->assertSame(1, $page->viewData('status_counts')['nofee']);

        $this->actingAs($this->finance)->get(route('payments', ['status' => 'nofee']))
            ->assertSee('MINISTER')->assertDontSee('PAYER')->assertSee('Clear all (1)');
        foreach (['unpaid', 'paid', 'partial', 'approved'] as $tab) {
            $this->actingAs($this->finance)->get(route('payments', ['status' => $tab]))->assertDontSee('MINISTER');
        }
        $this->actingAs($this->finance)->get(route('outstanding_balances'))->assertDontSee('MINISTER')->assertSee('PAYER');
    }

    public function test_approving_one_clears_them_for_a_manual_room_without_placing_them(): void
    {
        $minister = $this->person('Minister', 0);
        $room = $this->room();
        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $assign = fn () => $this->actingAs($allocator)->from('/admin')->post(route('add_roommate'), ['room_id' => $room->id, 'event_id' => $this->event->id, 'registration_no' => $minister->registration_no]);

        $assign()->assertSessionHas('error', fn ($m) => str_contains($m, 'See Finance Committee'));

        $this->actingAs($this->finance)->from(route('payments'))
            ->post(route('financial_clearance'), ['reg_id' => $minister->stage_id, 'approved' => 2, 'comment' => 'Ascension Minister'])
            ->assertSessionHas('success', 'Cleared. Assign their room from Room Allocation.');

        $row = OnlinePayment::sole();
        $this->assertSame(OnlinePayment::CLEARANCE_MODE, $row->payment_mode);
        $this->assertSame(2, (int) $row->approved);
        $this->assertFalse(AssignedRoomEpisode::exists(), 'Approval must not place them in a room');

        $assign();
        $this->assertTrue(AssignedRoomEpisode::where(['room_id' => $room->id, 'active_flag' => 1])->exists());
    }

    public function test_clear_all_approves_only_uncleared_no_fee_people_of_this_event(): void
    {
        $a = $this->person('Minister A', 0);
        $b = $this->person('Minister B', 0);
        $already = $this->person('Minister C', 0);
        $payer = $this->person('Payer', 500);
        $elsewhere = $this->person('Elsewhere', 0, $this->makeEvent());
        $this->actingAs($this->finance)->post(route('financial_clearance'), ['reg_id' => $already->stage_id, 'approved' => 2]);

        $this->actingAs($this->finance)->from(route('payments', ['status' => 'nofee']))
            ->post(route('financial_clearance.no_fee'), ['comment' => 'Ascension Ministers'])
            ->assertSessionHas('success', 'Cleared 2 no-fee registrants. Assign their rooms from Room Allocation / Batch Room Allocation.');

        foreach ([$a, $b, $already] as $r) {
            $this->assertSame(2, (int) OnlinePayment::where('reg_id', $r->stage_id)->max('approved'));
        }
        $this->assertSame(0, OnlinePayment::whereIn('reg_id', [$payer->stage_id, $elsewhere->stage_id])->count());
        $this->assertSame(2, Activity::where('description', 'Payment cleared')->where('properties->comment', 'Ascension Ministers')->count());
        $this->assertFalse(AssignedRoomEpisode::exists());

        // Again: nothing left, no duplicate rows.
        $this->actingAs($this->finance)->post(route('financial_clearance.no_fee'))
            ->assertSessionHas('success', 'Every no-fee registrant is already cleared.');
        $this->assertSame(3, OnlinePayment::count());
        $this->actingAs($this->finance)->get(route('payments', ['status' => 'nofee']))->assertSee('All cleared')->assertDontSee('Clear all (');

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($allocator)->post(route('financial_clearance.no_fee'))->assertForbidden();
    }

    private function room(): AccommodationRoom
    {
        $residence = Accommodation::create(['name' => 'Hall 1', 'venue_id' => $this->event->venue_id, 'gender' => 'A', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $block = AccommodationBlock::create(['name' => 'Block A', 'residence_id' => $residence->id, 'total_rooms' => 1, 'total_floors' => 1, 'gender' => 'A', 'status' => 'Active', 'created_by' => 1, 'updated_by' => 1]);

        return AccommodationRoom::create(['room_no' => 1, 'floor_no' => 1, 'floor_name' => 'G', 'block_id' => $block->id, 'residence_id' => $residence->id,
            'total_occupants' => 4, 'prefix' => '', 'suffix' => '', 'gender' => 'A', 'type' => 'Regular', 'assign' => 1, 'created_by' => 1, 'updated_by' => 1]);
    }
}
