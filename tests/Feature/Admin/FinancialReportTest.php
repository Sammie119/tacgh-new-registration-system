<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\FinancialEpisode;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FinancialReportTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->finance = User::factory()->create(['event_id' => $this->event->id]);
        $this->finance->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));
    }

    private function entry(string $type, string $kind, float $amount, string $description): void
    {
        $lookup = Dropdown::firstOrCreate(['full_name' => $type], ['lookup_code_id' => 30, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        FinancialEpisode::create([
            'transaction_id' => random_int(1000, 999999), 'event_id' => $this->event->id, 'entry_type' => $kind, 'transaction_type' => $lookup->id,
            'description' => $description, 'transaction_date' => now()->toDateString(), 'amount' => $amount,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function payment(string $name, float $amount): void
    {
        static $i = 0;
        $i++;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 1,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => sprintf('+2335400%05d', $i), 'email' => "fr{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'token' => "FRTOK{$i}",
        ]);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'payment_mode' => 'mobile_money', 'amount_to_pay' => 100, 'amount_paid' => $amount, 'date_paid' => now()->toDateString()]);
    }

    public function test_report_shows_each_entrys_description_and_names_the_event(): void
    {
        $this->entry('Offering', 'Income', 300, 'Opening Talk Day One');
        $this->entry('Offering', 'Income', 200, 'Closing Service');

        $response = $this->actingAs($this->finance)->get(route('financial_report', ['report' => 'generate_report']));

        $response->assertOk();
        $response->assertSee('Financial Report for Campmeeting 2026');
        $response->assertSee('Opening Talk Day One');
        $response->assertSee('Closing Service');
        // Summary groups by type.
        $response->assertSeeInOrder(['Offering', '500.00']);
    }

    public function test_a_deficit_is_shown_in_brackets_and_a_surplus_plainly(): void
    {
        $this->payment('Kwame', 100);
        $this->entry('Logistics', 'Expense', 350, 'Buses');

        $this->actingAs($this->finance)->get(route('financial_report', ['report' => 'generate_report']))
            ->assertSeeInOrder(['SURPLUS OR DEFICIT', '(250.00)']);

        $this->entry('Donation', 'Income', 1000, 'Area donation');

        $this->actingAs($this->finance)->get(route('financial_report', ['report' => 'generate_report']))
            ->assertSeeInOrder(['SURPLUS OR DEFICIT', '750.00'])
            ->assertDontSee('(750.00)');
    }

    public function test_breaking_even_is_not_shown_as_a_deficit(): void
    {
        $this->payment('Kwame', 100);
        $this->entry('Logistics', 'Expense', 100, 'Buses');

        $this->actingAs($this->finance)->get(route('financial_report', ['report' => 'generate_report']))
            ->assertDontSee('(0.00)');
    }

    public function test_print_version_matches_the_screen_and_skips_zero_amount_rows(): void
    {
        $this->payment('Kwame', 100);
        $this->payment('Zeroperson', 0);

        $response = $this->actingAs($this->finance)->get(route('print_financial_report', 'generate_report'));

        $response->assertOk();
        $response->assertSee('Registration - KWAME');
        $response->assertDontSee('ZEROPERSON');
        $response->assertDontSee('Online Payment -');
    }
}
