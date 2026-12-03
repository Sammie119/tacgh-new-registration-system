<?php

namespace Tests\Feature\Registrant;

use App\Exceptions\PaystackException;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** A Paystack refusal or outage gives registrants a friendly message, never a raw error page. */
class PaystackErrorsTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.payment_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function person(string $token, int $batchNo = 0): RegistrantStage
    {
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => 'Ama', 'surname' => 'Mensah', 'gender' => 4, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => '+233541234567', 'email' => "{$token}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 1, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => 'Yes',
            'token' => $token, 'batch_no' => $batchNo,
        ]);
        Registrant::create(['registration_no' => "EV-{$token}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 500]);

        return $stage;
    }

    private function paystackRefuses(): void
    {
        Http::fake(['api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Invalid Subaccount.'], 404)]);
    }

    public function test_individual_pay_now_shows_a_friendly_message_when_paystack_refuses(): void
    {
        $this->paystackRefuses();
        Log::spy();
        $stage = $this->person('IND1');

        $this->withSession(['registrant' => $stage])->from(route('registrant_page'))
            ->post(route('make_payment'), ['stage_id' => $stage->id, 'total_fee' => 500])
            ->assertRedirect(route('registrant_page'))
            ->assertSessionHas('error', PaystackException::FRIENDLY_MESSAGE);

        $this->assertSame(0, OnlinePayment::count());
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => str_contains($msg, 'Paystack initialize refused') && ($ctx['reply']['message'] ?? null) === 'Invalid Subaccount.');
    }

    public function test_batch_pay_now_shows_a_friendly_message_when_paystack_is_unreachable(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'));
        $batch = BatchLog::create(['batch_no' => 4, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B4', 'total_registration_fees' => 0]);
        $member = $this->person('BAT1', 4);

        $this->withSession(['registrant' => $batch])->from(route('registrant_page_batch'))
            ->post(route('batch_payment'), [
                'batch_id' => $batch->id, 'batch' => 'batch', 'total_amount_paid' => 500, 'total_fee_to_pay' => 500,
                'reg' => [1 => ['registrant_id' => $member->id, 'amount_paid' => 500]],
            ])
            ->assertRedirect(route('registrant_page_batch'))
            ->assertSessionHas('error', PaystackException::FRIENDLY_MESSAGE);
    }

    public function test_returning_from_paystack_when_verification_fails_still_shows_the_page(): void
    {
        $this->paystackRefuses();
        $stage = $this->person('IND2');

        $this->withSession(['registrant' => $stage])
            ->get(route('registrant_page', ['reference' => 'APOSA-26-abc']))
            ->assertOk()
            ->assertSee("We couldn't confirm your payment with Paystack just now");

        $this->assertSame(0, OnlinePayment::count());
    }
}
