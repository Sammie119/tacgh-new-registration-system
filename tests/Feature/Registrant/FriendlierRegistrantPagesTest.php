<?php

namespace Tests\Feature\Registrant;

use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class FriendlierRegistrantPagesTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(): Event
    {
        return Event::create([
            'name' => 'Test Conference', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function createStage(Event $event, string $token, array $overrides = []): RegistrantStage
    {
        return RegistrantStage::create(array_merge([
            'title' => 1, 'first_name' => 'Ama', 'surname' => 'Mensah', 'gender' => 1,
            'date_of_birth' => '1990-01-01', 'marital_status' => 1, 'nationality_id' => 1,
            'phone_number' => '+233541234567', 'email' => 'ama@example.com', 'address' => 'Address',
            'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1,
            'emergency_contacts_name' => 'Contact', 'attendance_type' => 'In-Person',
            'event_id' => $event->id, 'disability' => 0, 'confirmed' => 'Yes',
            'token' => $token,
        ], $overrides));
    }

    private function confirmedIndividual(float $paid): RegistrantStage
    {
        $event = $this->createEvent();
        $stage = $this->createStage($event, 'TOK1');
        Registrant::create(['registration_no' => 'TC-26-0001', 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => 100]);
        if ($paid > 0) {
            OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'amount_paid' => $paid, 'amount_to_pay' => 100, 'payment_mode' => 'Paystack']);
        }

        return $stage;
    }

    public function test_individual_page_shows_not_paid_with_the_full_balance(): void
    {
        $stage = $this->confirmedIndividual(0);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertOk();
        $response->assertSee('data-payment-status="Not paid"', false);
        $response->assertSee('name="total_fee"', false);
        $response->assertSee('value="100.00"', false);
    }

    public function test_individual_page_shows_part_paid_with_the_remaining_balance(): void
    {
        $stage = $this->confirmedIndividual(40);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertOk();
        $response->assertSee('data-payment-status="Part-paid"', false);
        $response->assertSee('value="60.00"', false);
    }

    public function test_individual_page_shows_paid_in_full_without_a_pay_form(): void
    {
        $stage = $this->confirmedIndividual(100);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertOk();
        $response->assertSee('data-payment-status="Paid in full"', false);
        $response->assertDontSee('id="makePaymentForm"', false);
        $response->assertSee(route('registrant.slip'), false);
    }

    public function test_slip_requires_a_logged_in_registrant(): void
    {
        $this->get(route('registrant.slip'))->assertRedirect(route('registrant_login'));
    }

    public function test_slip_shows_the_registration_details(): void
    {
        $stage = $this->confirmedIndividual(40);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant.slip'));

        $response->assertOk();
        $response->assertSee('TC-26-0001');
        $response->assertSee('Test Conference');
        $response->assertSee('TOK1');
        $response->assertSee('GHS 60.00');
        $response->assertSee('Not yet allocated');
    }

    public function test_slip_is_not_available_before_confirmation(): void
    {
        $event = $this->createEvent();
        $stage = $this->createStage($event, 'TOK1', ['confirmed' => 'No']);

        $this->withSession(['registrant' => $stage])->get(route('registrant.slip'))
            ->assertRedirect(route('registrant_page'));
    }

    private function batchWithMembers(int $count, int $batchNo = 7): BatchLog
    {
        $event = $this->createEvent();
        $batch = BatchLog::create([
            'batch_no' => $batchNo, 'event_id' => $event->id, 'email' => "batch{$batchNo}@example.com",
            'confirmed' => 'No', 'token' => "BTOK{$batchNo}", 'total_registration_fees' => 0,
        ]);

        foreach (range(1, $count) as $i) {
            $stage = $this->createStage($event, "TOK{$batchNo}X{$i}", ['batch_no' => $batchNo, 'first_name' => "Member{$i}"]);
            // Every other member confirmed and part-paid.
            if ($i % 2 === 1) {
                Registrant::create(['registration_no' => "REG-{$batchNo}-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => 100]);
                OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'amount_paid' => 25, 'amount_to_pay' => 100]);
            }
        }

        return $batch;
    }

    public function test_batch_page_shows_summary_cards(): void
    {
        $batch = $this->batchWithMembers(3);

        $response = $this->withSession(['registrant' => $batch])->get(route('registrant_page_batch'));

        $response->assertOk();
        // 3 members, 2 confirmed (1st and 3rd), 200 due, 50 paid.
        $response->assertSeeInOrder(['Members', '3', 'Confirmed', '2', 'of 3', '1 still to confirm'], false);
        $response->assertSee('data-payment-status="Part-paid"', false);
        $response->assertSee('GHS 200.00');
        $response->assertSee('GHS 150.00');
        $response->assertSee('Needs confirming');
    }

    public function test_batch_page_query_count_does_not_grow_with_the_batch(): void
    {
        $small = $this->batchWithMembers(2);
        DB::enableQueryLog();
        $this->withSession(['registrant' => $small])->get(route('registrant_page_batch'))->assertOk();
        $smallCount = count(DB::getQueryLog());
        DB::flushQueryLog();

        $large = $this->batchWithMembers(12, 8);
        DB::flushQueryLog();
        $this->withSession(['registrant' => $large])->get(route('registrant_page_batch'))->assertOk();
        $largeCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($smallCount, $largeCount, "Batch page ran {$smallCount} queries for 2 members but {$largeCount} for 12.");
    }

    public function test_input_text_marks_the_field_invalid_and_keeps_the_typed_value(): void
    {
        view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['first_name' => ['The first name field is required.']])));
        $session = app('session.store');
        $session->put('_old_input', ['first_name' => 'Kofi']);
        request()->setLaravelSession($session);

        $html = Blade::render('<x-input-text name="first_name" label="First Name" value="Original" />');

        $this->assertStringContainsString('is-invalid', $html);
        $this->assertStringContainsString('The first name field is required.', $html);
        $this->assertStringContainsString('value="Kofi"', $html);
        $this->assertStringNotContainsString('Original', $html);
    }

    public function test_input_select_keeps_the_picked_option_after_a_failed_submit(): void
    {
        view()->share('errors', new ViewErrorBag);
        $session = app('session.store');
        $session->put('_old_input', ['gender' => '2']);
        request()->setLaravelSession($session);

        $html = Blade::render('<x-input-select name="gender" label="Gender" :options="$options" :selected="1" />', [
            'options' => [['id' => 1, 'name' => 'Male'], ['id' => 2, 'name' => 'Female']],
        ]);

        $this->assertMatchesRegularExpression('/selected\s+value="2"/', $html);
        $this->assertDoesNotMatchRegularExpression('/selected\s+value="1"/', $html);
        $this->assertStringNotContainsString('is-invalid', $html);
    }

    // ---- #1 Registration progress bar ----

    public function test_individual_progress_is_on_confirm_before_confirmation(): void
    {
        $event = $this->createEvent();
        $stage = $this->createStage($event, 'TOK1', ['confirmed' => 'No']);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertOk();
        $response->assertSee('data-progress-step="2"', false);
        $response->assertSee('Step 2 of 4 · Confirm');
    }

    public function test_individual_progress_is_on_payment_while_a_balance_is_due(): void
    {
        $stage = $this->confirmedIndividual(40);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertSee('data-progress-step="3"', false);
        $response->assertSee('Pay the balance of GHS 60.00');
    }

    public function test_individual_progress_is_complete_once_paid_in_full(): void
    {
        $stage = $this->confirmedIndividual(100);

        $response = $this->withSession(['registrant' => $stage])->get(route('registrant_page'));

        $response->assertSee('data-progress-step="complete"', false);
        $response->assertSee('All steps complete');
    }

    public function test_batch_progress_lists_members_still_to_confirm(): void
    {
        $batch = $this->batchWithMembers(3);
        $unconfirmed = RegistrantStage::where(['batch_no' => 7, 'first_name' => 'Member2'])->first();

        $response = $this->withSession(['registrant' => $batch])->get(route('registrant_page_batch'));

        $response->assertSee('data-progress-step="2"', false);
        $response->assertSee('2 of 3 done');
        $response->assertSee('1 member still needs confirming');
        $response->assertSee('data-bs-url="/registrant/batch/confirmation/'.$unconfirmed->id.'"', false);
    }

    public function test_batch_progress_moves_to_payment_then_done(): void
    {
        $batch = $this->batchWithMembers(1); // one confirmed member, part-paid

        $this->withSession(['registrant' => $batch])->get(route('registrant_page_batch'))
            ->assertSee('data-progress-step="3"', false)
            ->assertDontSee('still needs confirming');

        $stageId = RegistrantStage::where('batch_no', 7)->value('id');
        OnlinePayment::create(['reg_id' => $stageId, 'event_id' => $batch->event_id, 'amount_paid' => 75, 'amount_to_pay' => 100]);

        $this->withSession(['registrant' => $batch])->get(route('registrant_page_batch'))
            ->assertSee('data-progress-step="complete"', false);
    }
}
