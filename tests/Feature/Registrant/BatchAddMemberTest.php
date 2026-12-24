<?php

namespace Tests\Feature\Registrant;

use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BatchAddMemberTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private BatchLog $batch;

    private EventFees $accommodation;

    private EventFees $registration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::create([
            'name' => 'Test Conference', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->batch = BatchLog::create([
            'batch_no' => 20261210000000, 'event_id' => $this->event->id, 'email' => 'lead@example.com',
            'confirmed' => 'No', 'token' => 'BTOK1', 'total_registration_fees' => 0,
        ]);
        $this->accommodation = EventFees::create(['event_id' => $this->event->id, 'fee_type' => 'accommodation', 'description' => 'Hostel', 'fee_amount' => 300, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->registration = EventFees::create(['event_id' => $this->event->id, 'fee_type' => 'registration_fee', 'description' => 'Standard', 'fee_amount' => 200, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
    }

    private function form(array $overrides = []): array
    {
        $title = Dropdown::firstOrCreate(['lookup_code_id' => 22, 'full_name' => 'Mr.'], ['active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);

        return array_merge([
            'title' => [$title->id],
            'first_name' => 'Kwame',
            'surname' => 'Asante',
            'gender' => 1,
            'date_of_birth' => '1992-05-14',
            'marital_status' => 1,
            'nationality_id' => 1,
            'phone_number' => '0241112222',
            'email' => 'lead@example.com',
            'profession' => 1,
            'residence_country_id' => 1,
            'languages_spoken' => 'English',
            'need_accommodation' => 1,
            'emergency_contacts_name' => '',
            'emergency_contacts_phone_number' => '',
            'disability' => 0,
            'special_needs' => 'None',
            'accommodation_fee' => $this->accommodation->id,
            'registration_fee' => $this->registration->id,
            'amount_to_pay' => '0.00',
        ], $overrides);
    }

    private function asBatch(): static
    {
        return $this->withSession(['registrant' => $this->batch]);
    }

    public function test_a_new_member_is_added_to_the_batch_and_confirmed(): void
    {
        $this->asBatch()->post(route('batch.add_member'), $this->form())
            ->assertSessionHas('success', 'KWAME ASANTE was added to your batch and confirmed.');

        $stage = RegistrantStage::where('first_name', 'Kwame')->firstOrFail();
        $this->assertSame((string) $this->batch->batch_no, (string) $stage->batch_no);
        $this->assertSame((string) $this->event->id, (string) $stage->event_id);
        $this->assertSame('+233241112222', $stage->phone_number);
        $this->assertSame('Yes', $stage->confirmed);

        $registrant = Registrant::where('stage_id', $stage->id)->firstOrFail();
        $this->assertNotEmpty($registrant->registration_no);
        $this->assertEquals(500, $registrant->total_fee);
    }

    public function test_only_a_logged_in_batch_can_add_members(): void
    {
        $this->post(route('batch.add_member'), $this->form())->assertRedirect(route('registrant_login', absolute: false));
        $this->get(route('batch.new_member'))->assertRedirect(route('registrant_login', absolute: false));

        $this->assertSame(0, RegistrantStage::count());
    }

    public function test_someone_already_registered_is_listed_not_registered_again(): void
    {
        // Kwame registered on his own first.
        $own = RegistrantStage::create([
            'title' => 1, 'first_name' => 'Kwame', 'surname' => 'Asante', 'gender' => 1, 'date_of_birth' => '1992-05-14',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '+233241112222', 'email' => 'k@example.com', 'address' => 'N/A',
            'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English', 'need_accommodation' => 1,
            'emergency_contacts_name' => 'N/A', 'event_id' => $this->event->id, 'disability' => 0, 'token' => 'OWN1',
        ]);

        foreach ([1, 2] as $attempt) {
            $this->asBatch()->post(route('batch.add_member'), $this->form())
                ->assertSessionHas('info', "KWAME ASANTE is already registered for this event, so they weren't added again. They're listed under Already registered, where you can include them in this batch.");
        }

        $this->assertSame(1, RegistrantStage::count());
        $match = BatchUploadMatch::sole();
        $this->assertSame([$own->id, $this->batch->id, null], [(int) $match->stage_id, (int) $match->batch_log_id, $match->row_no]);
    }

    public function test_adding_someone_already_in_this_batch_says_so(): void
    {
        $this->asBatch()->post(route('batch.add_member'), $this->form());

        $this->asBatch()->post(route('batch.add_member'), $this->form())
            ->assertSessionHas('info', 'KWAME ASANTE is already a member of this batch.');

        $this->assertSame(1, RegistrantStage::count());
        $this->assertSame(0, BatchUploadMatch::count());
    }

    public function test_missing_details_are_reported(): void
    {
        $this->asBatch()->post(route('batch.add_member'), $this->form(['first_name' => '', 'accommodation_fee' => '']))
            ->assertSessionHasErrors(['first_name', 'accommodation_fee']);

        $this->assertSame(0, RegistrantStage::count());
    }

    public function test_the_add_member_form_posts_to_the_add_member_route(): void
    {
        $this->asBatch()->get(route('batch.new_member'))
            ->assertOk()
            ->assertSee(route('batch.add_member'), false)
            ->assertSee('lead@example.com')
            ->assertDontSee('name="id"', false);
    }
}
