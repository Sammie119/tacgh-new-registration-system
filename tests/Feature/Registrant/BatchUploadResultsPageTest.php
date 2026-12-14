<?php

namespace Tests\Feature\Registrant;

use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The batch page shows everyone in the upload, new and already registered. */
class BatchUploadResultsPageTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private BatchLog $batch;

    private int $seq = 0;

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
            'batch_no' => 20261214000000, 'event_id' => $this->event->id, 'email' => 'lead@example.com',
            'confirmed' => 'No', 'token' => 'BTOK1', 'total_registration_fees' => 0,
        ]);
    }

    private function person(string $first, int $batchNo = 0, ?float $fee = null, float $paid = 0): RegistrantStage
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $first, 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "secret{$i}@example.com",
            'address' => 'N/A', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English',
            'need_accommodation' => 1, 'emergency_contacts_name' => 'N/A', 'event_id' => $this->event->id, 'disability' => 0,
            'token' => "T{$i}", 'batch_no' => $batchNo,
        ]);
        if ($fee !== null) {
            Registrant::create(['registration_no' => "TC-26-000{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => $fee]);
            if ($paid > 0) {
                OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'amount_paid' => $paid, 'amount_to_pay' => $fee, 'approved' => 2]);
            }
        }

        return $stage;
    }

    private function match(array $attributes): BatchUploadMatch
    {
        return $this->batch->uploadMatches()->create($attributes + ['event_id' => $this->event->id, 'surname' => 'Mensah']);
    }

    public function test_the_page_lists_new_members_and_already_registered_people_separately(): void
    {
        $this->person('Newone', $this->batch->batch_no, fee: 500);
        $this->person('Newtwo', $this->batch->batch_no);
        $paidUp = $this->person('Kwame', fee: 500, paid: 500);          // registered individually, paid
        $elsewhere = $this->person('Esi', batchNo: 55);                  // in another batch, not confirmed

        $this->match(['row_no' => 3, 'first_name' => 'Kwame', 'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $paidUp->id]);
        $this->match(['row_no' => 4, 'first_name' => 'Esi', 'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $elsewhere->id]);
        $this->match(['row_no' => 6, 'first_name' => 'Newone', 'kind' => BatchUploadMatch::REPEAT, 'first_row' => 2]);
        $this->match(['row_no' => 7, 'first_name' => 'Kwame', 'kind' => BatchUploadMatch::REPEAT, 'first_row' => 3]);

        $response = $this->withSession(['registrant' => $this->batch])->get(route('registrant_page_batch'))->assertOk();

        $response->assertSeeInOrder(['In your upload', '6 people', '2 new registrations', '2 already registered', '2 listed twice'])
            ->assertSee('Already registered - not added again')
            ->assertSeeInOrder(['KWAME MENSAH', 'Already registered', 'TC-26-0003', 'Individually', 'Confirmed', 'Paid in full'])
            ->assertSeeInOrder(['ESI MENSAH', 'Not confirmed yet', 'In another batch', 'Not confirmed', 'Awaiting confirmation'])
            ->assertSee('listed twice in this file (rows 2 and 6);', false)
            ->assertSee('registered once.')
            ->assertSee('already registered (see above).')
            // No contact details of people outside the batch.
            ->assertDontSee($paidUp->email)
            ->assertDontSee($paidUp->phone_number)
            ->assertDontSee($elsewhere->email);

        // The batch's own totals (and payment) still count only its new members.
        $response->assertSee('value="500.00"', false);
    }

    public function test_a_batch_where_everyone_was_already_registered_explains_it(): void
    {
        $kwame = $this->person('Kwame', fee: 500);
        $this->match(['row_no' => 2, 'first_name' => 'Kwame', 'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $kwame->id]);

        $this->withSession(['registrant' => $this->batch])->get(route('registrant_page_batch'))
            ->assertOk()
            ->assertSee('Everyone in your upload was already registered')
            ->assertSee('Balance due');
    }

    public function test_a_batch_with_no_matches_looks_as_before(): void
    {
        $this->person('Newone', $this->batch->batch_no);

        $this->withSession(['registrant' => $this->batch])->get(route('registrant_page_batch'))
            ->assertOk()
            ->assertDontSee('In your upload')
            ->assertDontSee('Already registered - not added again');
    }
}
