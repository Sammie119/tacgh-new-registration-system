<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Event;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FriendlierAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $name, ?int $venueId = null): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'venue_id' => $venueId, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function venue(string $name = 'Main Campus'): EventVenue
    {
        return EventVenue::create(['name' => $name, 'region_id' => 1, 'location' => 'Accra', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
    }

    private function userWithRole(RolesEnum $role, Event $event): User
    {
        $user = User::factory()->create(['event_id' => $event->id]);
        $user->assignRole(Role::firstOrCreate(['name' => $role->value]));

        return $user;
    }

    // ---- #7 Active event in the header ----

    public function test_header_shows_the_active_event_and_venue(): void
    {
        $event = $this->event('Campmeeting 2026', $this->venue('KNUST')->id);
        $user = $this->userWithRole(RolesEnum::FINANCE, $event);

        $response = $this->actingAs($user)->get(route('payments'));

        $response->assertOk();
        $response->assertSee('id="activeEventNav"', false);
        $response->assertSeeInOrder(['Campmeeting 2026', 'KNUST']);
    }

    public function test_admins_can_switch_event_from_the_header(): void
    {
        $current = $this->event('Campmeeting 2026');
        $other = $this->event('Youth Camp 2026');
        $admin = $this->userWithRole(RolesEnum::SYSTEMADMIN, $current);

        $response = $this->actingAs($admin)->get(route('payments'));

        $response->assertOk();
        $response->assertSee('Switch active event');
        $response->assertSee('name="event_id" value="'.$other->id.'"', false);
    }

    public function test_roles_that_cannot_switch_events_see_the_name_only(): void
    {
        $current = $this->event('Campmeeting 2026');
        $this->event('Youth Camp 2026');
        $finance = $this->userWithRole(RolesEnum::FINANCE, $current);

        $response = $this->actingAs($finance)->get(route('payments'));

        $response->assertOk();
        $response->assertSee('Campmeeting 2026');
        $response->assertDontSee('Switch active event');
        $response->assertDontSee('Youth Camp 2026');
    }

    public function test_header_search_goes_to_all_registrants_for_roles_that_can_open_it(): void
    {
        $event = $this->event('Campmeeting 2026');
        $allocator = $this->userWithRole(RolesEnum::ROOMALLOCATOR, $event);
        $finance = $this->userWithRole(RolesEnum::FINANCE, $event);

        $this->actingAs($allocator)->get(route('all_registrant'))
            ->assertOk()
            ->assertSee('action="'.route('all_registrant').'"', false);
        $this->actingAs($finance)->get(route('payments'))
            ->assertDontSee('action="'.route('all_registrant').'"', false);
    }

    // ---- #8 Finances status tabs ----

    private function registrant(Event $event, string $name, float $fee, float $paid, int $approved = 1): RegistrantStage
    {
        static $i = 0;
        $i++;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 1,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0, 'token' => "TOK{$i}",
        ]);
        Registrant::create(['registration_no' => "REG-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee]);

        if ($paid > 0 || $approved === 2) {
            OnlinePayment::create([
                'reg_id' => $stage->id, 'event_id' => $event->id, 'payment_mode' => $paid > 0 ? 'Paystack' : OnlinePayment::CLEARANCE_MODE,
                'amount_to_pay' => $paid > 0 ? $fee : 0, 'amount_paid' => $paid, 'approved' => $approved,
            ]);
        }

        return $stage;
    }

    private function financeFixture(): User
    {
        $event = $this->event('Campmeeting 2026');
        $this->registrant($event, 'Unpaidperson', 100, 0);
        $this->registrant($event, 'Clearedunpaid', 100, 0, 2);
        $this->registrant($event, 'Partpayer', 100, 40);
        $this->registrant($event, 'Clearedpart', 100, 40, 2);
        $this->registrant($event, 'Fullpayer', 100, 100);

        return $this->userWithRole(RolesEnum::FINANCE, $event);
    }

    public function test_finances_tabs_show_counts_for_each_status(): void
    {
        $user = $this->financeFixture();

        $response = $this->actingAs($user)->get(route('payments'));

        $response->assertOk();
        // All 5 · Not Paid 2 · Part-paid 2 · Fully Paid 1 · Approved 2
        $response->assertSeeInOrder(['All', '5', 'Not Paid', '2', 'Part-paid', '2', 'Fully Paid', '1', 'Approved', '2']);
    }

    /** @dataProvider statusRows */
    public function test_finances_status_tab_lists_only_matching_registrants(string $status, array $expected): void
    {
        $user = $this->financeFixture();
        $all = ['UNPAIDPERSON', 'CLEAREDUNPAID', 'PARTPAYER', 'CLEAREDPART', 'FULLPAYER'];

        $response = $this->actingAs($user)->get(route('payments', ['status' => $status]));

        $response->assertOk();
        foreach ($all as $name) {
            in_array($name, $expected, true) ? $response->assertSee($name) : $response->assertDontSee($name);
        }
    }

    public static function statusRows(): array
    {
        return [
            'unpaid' => ['unpaid', ['UNPAIDPERSON', 'CLEAREDUNPAID']],
            'partial' => ['partial', ['PARTPAYER', 'CLEAREDPART']],
            'paid' => ['paid', ['FULLPAYER']],
            'approved' => ['approved', ['CLEAREDUNPAID', 'CLEAREDPART']],
            'unknown falls back to all' => ['nonsense', ['UNPAIDPERSON', 'CLEAREDUNPAID', 'PARTPAYER', 'CLEAREDPART', 'FULLPAYER']],
        ];
    }

    public function test_finances_tabs_and_search_work_together(): void
    {
        $user = $this->financeFixture();

        $response = $this->actingAs($user)->get(route('payments', ['status' => 'partial', 'search' => 'Cleared']));

        $response->assertOk();
        $response->assertSee('CLEAREDPART');
        $response->assertDontSee('PARTPAYER');
        $response->assertDontSee('CLEAREDUNPAID');
        // Tab links keep the search.
        $response->assertSee('status=unpaid&amp;search=Cleared', false);
    }

    // ---- #10 Occupancy report ----

    public function test_occupancy_report_shows_event_totals_and_fill_bars(): void
    {
        $venue = $this->venue('KNUST');
        $event = $this->event('Campmeeting 2026', $venue->id);
        $user = $this->userWithRole(RolesEnum::ROOMALLOCATOR, $event);

        $residence = Accommodation::create(['name' => 'Hall 1', 'venue_id' => $venue->id, 'created_by' => 1, 'updated_by' => 1]);
        foreach (['Block A' => [10, 10], 'Block B' => [10, 5]] as $blockName => [$beds, $taken]) {
            $block = AccommodationBlock::create([
                'name' => $blockName, 'residence_id' => $residence->id, 'total_rooms' => 1,
                'total_floors' => 1, 'gender' => 'M', 'created_by' => 1, 'updated_by' => 1,
            ]);
            $room = AccommodationRoom::create([
                'room_no' => 1, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $block->id,
                'residence_id' => $residence->id, 'total_occupants' => $beds, 'prefix' => '', 'suffix' => '',
                'created_by' => 1, 'updated_by' => 1,
            ]);
            foreach (range(1, $taken) as $n) {
                AssignedRoomEpisode::create([
                    'room_id' => $room->id, 'event_id' => $event->id, 'registrant_id' => crc32($blockName) % 1000 + $n,
                    'checkin_date' => now()->toDateString(), 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
                ]);
            }
        }

        $response = $this->actingAs($user)->get(route('occupancy_report'));

        $response->assertOk();
        // Heading names the event and venue; overall 15 of 20 beds = 75%.
        $response->assertSeeInOrder(['Campmeeting 2026', 'KNUST', '75% full', 'Beds', '20', 'Occupied', '15', 'Vacant', '5']);
        // Block A is full (red), Block B half (green); residence total row.
        $response->assertSeeInOrder(['Block A', 'bg-danger', '100%', 'Block B', 'bg-success', '50%', 'Total', '20', '15', '5'], false);
    }

    // ---- #12 Result counts ----

    public function test_lists_show_how_many_results_there_are(): void
    {
        $user = $this->financeFixture();

        $this->actingAs($user)->get(route('payments'))
            ->assertSee('Showing 1–5 of <strong>5</strong> registrants', false);

        $this->actingAs($user)->get(route('payments', ['search' => 'nobody-matches']))
            ->assertSee('No registrants found');
    }
}
