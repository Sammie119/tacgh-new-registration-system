<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Exports\RowsExport;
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
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardAndExportsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function event(string $name, ?int $venueId = null): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'venue_id' => $venueId, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function userWithRole(RolesEnum $role, Event $event): User
    {
        $user = User::factory()->create(['event_id' => $event->id]);
        $user->assignRole(Role::firstOrCreate(['name' => $role->value]));

        return $user;
    }

    private function registrant(Event $event, string $name, float $fee, float $paid): RegistrantStage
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
        Registrant::create(['registration_no' => "REG-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee]);
        if ($paid > 0) {
            OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'payment_mode' => 'Paystack', 'amount_to_pay' => $fee, 'amount_paid' => $paid, 'approved' => 1]);
        }

        return $stage;
    }

    private function file(string $prefix): string
    {
        return $prefix.'-'.now()->format('Y-m-d').'.xlsx';
    }

    // ---- #9 Dashboard ----

    public function test_dashboard_shows_the_new_charts_with_this_events_numbers(): void
    {
        $event = $this->event('Campmeeting 2026');
        $other = $this->event('Other Event');
        $this->registrant($event, 'Kwame', 100, 40);
        $this->registrant($event, 'Abena', 100, 0);
        $this->registrant($other, 'Elsewhere', 500, 500);
        $admin = $this->userWithRole(RolesEnum::SYSTEMADMIN, $event);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('id="registrationsPerDayChart"', false);
        $response->assertSee('id="feesChart"', false);
        $response->assertSee('id="bedsChart"', false);
        // Only this event: 40 of 200 collected.
        $response->assertSee('GHS 40.00 of GHS 200.00 collected (20%)');
        $response->assertViewHas('registrations_per_day', fn ($days) => $days->sum() === 2);
    }

    // ---- #11 Exports ----

    public function test_finance_export_downloads_the_current_tab(): void
    {
        Excel::fake();
        $event = $this->event('Campmeeting 2026');
        $this->registrant($event, 'Unpaidperson', 100, 0);
        $this->registrant($event, 'Partpayer', 100, 40);
        $this->registrant($event, 'Fullpayer', 100, 100);
        $finance = $this->userWithRole(RolesEnum::FINANCE, $event);

        $this->actingAs($finance)->get(route('payments.export', ['status' => 'partial']))->assertOk();

        Excel::assertDownloaded($this->file('finances-part-paid'), function (RowsExport $export) {
            $rows = $export->array();

            return $export->headings()[0] === 'Reg. No.'
                && count($rows) === 1
                && str_contains($rows[0][1], 'PARTPAYER')
                && $rows[0][5] === 40.0
                && $rows[0][6] === 60.0
                && $rows[0][7] === 'Part-paid';
        });
    }

    public function test_finance_export_is_only_for_finance_roles(): void
    {
        $event = $this->event('Campmeeting 2026');
        $allocator = $this->userWithRole(RolesEnum::ROOMALLOCATOR, $event);

        $this->actingAs($allocator)->get(route('payments.export'))->assertForbidden();
    }

    public function test_registrants_export_follows_the_search_and_active_event(): void
    {
        Excel::fake();
        $event = $this->event('Campmeeting 2026');
        $other = $this->event('Other Event');
        $this->registrant($event, 'Kwame', 100, 0);
        $this->registrant($event, 'Abena', 100, 0);
        $this->registrant($other, 'Kwamena', 100, 0);
        $allocator = $this->userWithRole(RolesEnum::ROOMALLOCATOR, $event);

        $this->actingAs($allocator)->get(route('all_registrant.export', ['search' => 'Kwam']))->assertOk();

        Excel::assertDownloaded($this->file('registrants'), function (RowsExport $export) {
            $names = array_column($export->array(), 1);

            return count($names) === 1 && str_contains($names[0], 'KWAME');
        });
    }

    public function test_registrants_export_is_not_for_finance(): void
    {
        $event = $this->event('Campmeeting 2026');
        $finance = $this->userWithRole(RolesEnum::FINANCE, $event);

        $this->actingAs($finance)->get(route('all_registrant.export'))->assertForbidden();
    }

    public function test_occupancy_export_has_block_rows_and_totals(): void
    {
        Excel::fake();
        $venue = EventVenue::create(['name' => 'KNUST', 'region_id' => 1, 'location' => 'Kumasi', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $event = $this->event('Campmeeting 2026', $venue->id);
        $residence = Accommodation::create(['name' => 'Hall 1', 'venue_id' => $venue->id, 'created_by' => 1, 'updated_by' => 1]);
        $block = AccommodationBlock::create([
            'name' => 'Block A', 'residence_id' => $residence->id, 'total_rooms' => 1,
            'total_floors' => 1, 'gender' => 'M', 'created_by' => 1, 'updated_by' => 1,
        ]);
        $room = AccommodationRoom::create([
            'room_no' => 1, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $block->id,
            'residence_id' => $residence->id, 'total_occupants' => 4, 'prefix' => '', 'suffix' => '',
            'created_by' => 1, 'updated_by' => 1,
        ]);
        AssignedRoomEpisode::create([
            'room_id' => $room->id, 'event_id' => $event->id, 'registrant_id' => 1,
            'checkin_date' => now()->toDateString(), 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $allocator = $this->userWithRole(RolesEnum::ROOMALLOCATOR, $event);

        $this->actingAs($allocator)->get(route('occupancy_report.export'))->assertOk();

        Excel::assertDownloaded($this->file('occupancy'), function (RowsExport $export) {
            return $export->array() === [
                ['Hall 1', 'Block A', 4, 1, 3, 25.0],
                ['Hall 1', 'TOTAL', 4, 1, 3, 25.0],
                ['ALL RESIDENCES', '', 4, 1, 3, 25.0],
            ];
        });
    }

    public function test_pages_show_export_buttons(): void
    {
        $event = $this->event('Campmeeting 2026');
        $finance = $this->userWithRole(RolesEnum::FINANCE, $event);

        $this->actingAs($finance)->get(route('payments', ['status' => 'unpaid', 'search' => 'Kofi']))
            ->assertSee(e(route('payments.export', ['status' => 'unpaid', 'search' => 'Kofi'])), false)
            ->assertSee('Export to Excel');
    }
}
