<?php

namespace Tests\Feature\Registrant;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\BatchUploadMatch;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Services\Admin\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An already-registered person from a batch upload can be included in the
 * batch by its leader, then confirmed and paid for with the batch - keeping
 * their own registration and never registered or charged twice.
 */
class BatchIncludeExistingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_webhook_secret';

    private Event $event;

    private BatchLog $batch;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config(['services.paystack.payment_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => self::SECRET]);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->batch = BatchLog::create([
            'batch_no' => 20261215000000, 'event_id' => $this->event->id, 'email' => 'lead@example.com',
            'confirmed' => 'No', 'token' => 'BTOK1', 'total_registration_fees' => 0,
        ]);
    }

    /** $fee null = not confirmed yet (no registrants record). */
    private function person(string $first, int $batchNo = 0, ?float $fee = 500, float $paid = 0, ?Event $event = null): RegistrantStage
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $first, 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'N/A', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English',
            'need_accommodation' => 0, 'emergency_contacts_name' => 'N/A', 'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0,
            'token' => "OWNTOKEN{$i}", 'batch_no' => $batchNo,
        ]);
        if ($fee !== null) {
            $fees = fn ($type) => EventFees::firstOrCreate(['event_id' => $event->id, 'fee_type' => $type], ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
            Registrant::create(['registration_no' => "EV-26-000{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee,
                'accommodation_type' => $fees('accommodation'), 'registration_type' => $fees('registration_fee')]);
            if ($paid > 0) {
                OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $event->id, 'amount_paid' => $paid, 'amount_to_pay' => $fee, 'approved' => 1, 'payment_token' => "OWN{$i}"]);
            }
        }

        return $stage;
    }

    private function existingMatch(RegistrantStage $stage, bool $included = false, ?BatchLog $batch = null): BatchUploadMatch
    {
        return ($batch ?? $this->batch)->uploadMatches()->create([
            'event_id' => $this->event->id, 'row_no' => 2 + $this->seq, 'first_name' => $stage->first_name, 'surname' => 'Mensah',
            'kind' => BatchUploadMatch::EXISTING, 'stage_id' => $stage->id, 'included_at' => $included ? now() : null,
        ]);
    }

    private function asBatch(?BatchLog $batch = null)
    {
        return $this->withSession(['registrant' => $batch ?? $this->batch]);
    }

    /** What Paystack's verify endpoint returns, by reference. */
    private array $paystackTransactions = [];

    private bool $fakeRegistered = false;

    /** Http::fake keeps the first matching stub, so register once and add transactions later. */
    private function fakePaystack(array $verify = []): void
    {
        $this->paystackTransactions = array_merge($this->paystackTransactions, $verify);
        if ($this->fakeRegistered) {
            return;
        }
        $this->fakeRegistered = true;

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']]),
            'api.paystack.co/transaction/verify/*' => function ($request) {
                $reference = basename(parse_url($request->url(), PHP_URL_PATH));
                $tx = $this->paystackTransactions[$reference] ?? null;

                return $tx
                    ? Http::response(['status' => true, 'message' => 'Verification successful', 'data' => $tx + ['reference' => $reference]])
                    : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
            },
        ]);
    }

    private function successTx(string $reference, float $amount, int $id = 7770001): array
    {
        return [$reference => ['id' => $id, 'status' => 'success', 'amount' => (int) round($amount * 100), 'channel' => 'mobile_money',
            'transaction_date' => now()->toIso8601String(), 'paid_at' => now()->toIso8601String(), 'gateway_response' => 'Approved']];
    }

    private function webhook(array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, self::SECRET),
        ], $body);
    }

    // ---- Including ----

    public function test_the_leader_includes_an_already_registered_person(): void
    {
        $kwame = $this->person('Kwame');
        $match = $this->existingMatch($kwame);

        $this->asBatch()->post(route('batch.include_member', $match->id))->assertSessionHas('success');

        $this->assertNotNull($match->fresh()->included_at);
        $this->assertSame([$kwame->id], $this->batch->memberStageIds()->all());
        // Never registered again; their own registration is untouched.
        $this->assertSame(1, RegistrantStage::count());
        $this->assertSame(1, Registrant::count());
        $this->assertSame(0, (int) $kwame->fresh()->batch_no);

        // Including twice changes nothing.
        $this->asBatch()->post(route('batch.include_member', $match->id))->assertSessionHas('success');
        $this->assertSame(1, BatchUploadMatch::count());
    }

    public function test_include_all_includes_every_already_registered_person_of_the_event(): void
    {
        $a = $this->existingMatch($this->person('Kwame'));
        $b = $this->existingMatch($this->person('Esi', batchNo: 55));
        $other = Event::create([
            'name' => 'Other', 'description' => 'desc', 'code_prefix' => 'OT', 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $c = $this->existingMatch($this->person('Yaw', event: $other));
        $repeat = $this->batch->uploadMatches()->create(['event_id' => $this->event->id, 'row_no' => 9, 'first_name' => 'Kwame', 'surname' => 'Mensah', 'kind' => BatchUploadMatch::REPEAT, 'first_row' => 3]);

        $this->asBatch()->post(route('batch.include_all'))->assertSessionHas('success', '2 already-registered people are now included in your batch.');

        $this->assertNotNull($a->fresh()->included_at);
        $this->assertNotNull($b->fresh()->included_at);
        $this->assertNull($c->fresh()->included_at);
        $this->assertNull($repeat->fresh()->included_at);
    }

    public function test_only_the_batchs_own_leader_can_include(): void
    {
        $kwame = $this->person('Kwame');
        $match = $this->existingMatch($kwame);
        $otherBatch = BatchLog::create(['batch_no' => 99, 'event_id' => $this->event->id, 'email' => 'x@example.com', 'confirmed' => 'No', 'token' => 'BTOK2', 'total_registration_fees' => 0]);

        // Not signed in to a batch: back to the login page, with the reason.
        $this->post(route('batch.include_member', $match->id))
            ->assertRedirect(route('registrant_login', absolute: false))->assertSessionHas('error');
        $this->withSession(['registrant' => $kwame])->post(route('batch.include_member', $match->id))
            ->assertRedirect(route('registrant_login', absolute: false));
        $this->withSession(['registrant' => $kwame])->post(route('batch.include_all'))
            ->assertRedirect(route('registrant_login', absolute: false));

        // Another batch's person, or a repeated row: back to the batch page, with the reason.
        $this->asBatch($otherBatch)->post(route('batch.include_member', $match->id))
            ->assertRedirect(route('registrant_page_batch', absolute: false))->assertSessionHas('error');
        $this->asBatch($otherBatch)->post(route('batch.exclude_member', $match->id))
            ->assertRedirect(route('registrant_page_batch', absolute: false));

        $repeat = $this->batch->uploadMatches()->create(['event_id' => $this->event->id, 'row_no' => 9, 'first_name' => 'Kwame', 'surname' => 'Mensah', 'kind' => BatchUploadMatch::REPEAT, 'first_row' => 3]);
        $this->asBatch()->post(route('batch.include_member', $repeat->id))
            ->assertRedirect(route('registrant_page_batch', absolute: false))->assertSessionHas('error');

        $this->assertNull($match->fresh()->included_at);
    }

    public function test_removing_takes_them_out_of_the_batch_but_keeps_their_registration(): void
    {
        $kwame = $this->person('Kwame');
        $match = $this->existingMatch($kwame, included: true);

        $this->asBatch()->post(route('batch.exclude_member', $match->id))->assertSessionHas('success');

        $this->assertNull($match->fresh()->included_at);
        $this->assertTrue($this->batch->memberStageIds()->isEmpty());
        $this->assertNotNull($kwame->fresh());
        $this->assertSame(1, Registrant::where('stage_id', $kwame->id)->count());
    }

    public function test_removing_is_refused_once_the_batch_has_paid_for_them(): void
    {
        $kwame = $this->person('Kwame');
        $match = $this->existingMatch($kwame, included: true);
        OnlinePayment::create(['reg_id' => $kwame->id, 'event_id' => $this->event->id, 'amount_paid' => 100, 'amount_to_pay' => 500, 'approved' => 1, 'batch_no' => $this->batch->batch_no, 'payment_token' => 'X1']);

        $this->asBatch()->post(route('batch.exclude_member', $match->id))->assertSessionHas('error');

        $this->assertNotNull($match->fresh()->included_at);
    }

    public function test_the_delete_button_route_can_never_delete_an_included_persons_registration(): void
    {
        $kwame = $this->person('Kwame');
        $this->existingMatch($kwame, included: true);

        $this->asBatch()->get(route('remove_registrant_from_batch', $kwame->id))->assertForbidden();

        $this->assertNotNull($kwame->fresh());
    }

    // ---- Batch page ----

    public function test_the_batch_page_shows_included_people_with_their_status_and_totals(): void
    {
        $new = $this->person('Newone', $this->batch->batch_no, fee: 300);
        $kwame = $this->person('Kwame', fee: 500, paid: 200);
        $esi = $this->person('Esi', fee: null);
        $ama = $this->person('Ama');
        $this->existingMatch($kwame, included: true);
        $this->existingMatch($esi, included: true);
        $notYet = $this->existingMatch($ama);

        $response = $this->asBatch()->get(route('registrant_page_batch'))->assertOk();

        $response->assertSee('1 new, 2 already registered');
        $response->assertSeeInOrder(['NEWONE', 'New', 'Not paid', 'KWAME', 'Already registered', 'Confirmed', 'Part-paid', 'ESI', 'Already registered', 'Needs confirming', 'Awaiting confirmation']);
        // Totals cover the included people: 300 + 500 fees, 200 paid.
        $response->assertSee('800.00')->assertSee('600.00');
        // Their own login token is not shown to the leader.
        $response->assertDontSee($kwame->token)->assertSee($new->token);
        // Ama can still be included; Kwame and Esi show as included.
        $response->assertSee(route('batch.include_member', $notYet->id), false);
        $response->assertSee('Included');
    }

    public function test_the_leader_can_confirm_an_included_person_once_but_not_edit_a_confirmed_one(): void
    {
        $esi = $this->person('Esi', fee: null);
        $kwame = $this->person('Kwame');
        $ama = $this->person('Ama', fee: null);
        $this->existingMatch($esi, included: true);
        $this->existingMatch($kwame, included: true);
        $this->existingMatch($ama); // listed but not included

        $this->asBatch()->get("/registrant/batch/confirmation/{$esi->id}")->assertOk();
        $this->asBatch()->get("/registrant/batch/confirmation/{$kwame->id}")->assertForbidden();
        $this->asBatch()->get("/registrant/batch/confirmation/{$ama->id}")->assertForbidden();
    }

    // ---- Paying ----

    public function test_the_batch_owes_the_balance_of_included_people_too(): void
    {
        $this->person('Newone', $this->batch->batch_no, fee: 300);
        $this->existingMatch($this->person('Kwame', fee: 500, paid: 200), included: true);
        $this->existingMatch($this->person('Paidup', fee: 400, paid: 400), included: true);   // fully paid: owes 0
        $this->existingMatch($this->person('Notincluded', fee: 900));                         // listed only

        $this->assertEquals(600, (new PaymentService)->batchOutstandingBalance($this->batch->id));
    }

    public function test_a_batch_paystack_payment_covers_an_included_person_once(): void
    {
        $new = $this->person('Newone', $this->batch->batch_no, fee: 300);
        $kwame = $this->person('Kwame', fee: 500, paid: 200);
        $this->existingMatch($kwame, included: true);
        $this->fakePaystack();

        $this->asBatch()->post(route('batch_payment'), [
            'batch_id' => $this->batch->id, 'batch' => 'batch', 'total_amount_paid' => 600, 'total_fee_to_pay' => 800,
            'reg' => [1 => ['registrant_id' => $new->id, 'amount_paid' => 300], 2 => ['registrant_id' => $kwame->id, 'amount_paid' => 300]],
        ])->assertRedirect('https://checkout.paystack.com/x');
        $attempt = PaymentAttempt::sole();
        $this->assertEquals(600, $attempt->amount);

        $this->flushSession();
        $this->fakePaystack($this->successTx($attempt->reference, 600));
        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]])->assertOk();
        // The leader comes back to the page too: still recorded once.
        $this->asBatch()->get(route('registrant_page_batch', ['reference' => $attempt->reference]))->assertOk();

        $this->assertEquals(500, OnlinePayment::where('reg_id', $kwame->id)->sum('amount_paid'));
        $this->assertEquals(300, OnlinePayment::where('reg_id', $new->id)->sum('amount_paid'));
        $this->assertSame(2, OnlinePayment::where('paystack_reference', $attempt->reference)->count());
        // Recorded as part of this batch's payments.
        $this->assertSame(2, OnlinePayment::where(['paystack_reference' => $attempt->reference, 'batch_no' => $this->batch->batch_no])->count());
        $this->assertEquals(0, (new PaymentService)->batchOutstandingBalance($this->batch->id));
    }

    public function test_if_they_paid_themselves_first_the_batch_only_pays_the_rest(): void
    {
        $kwame = $this->person('Kwame', fee: 500);
        $this->existingMatch($kwame, included: true);
        // Kwame pays 400 on his own before the batch pays.
        OnlinePayment::create(['reg_id' => $kwame->id, 'event_id' => $this->event->id, 'amount_paid' => 400, 'amount_to_pay' => 500, 'approved' => 1, 'payment_token' => 'SELF1']);
        $this->fakePaystack();

        // The leader's page still says 500 - the server only charges 100.
        $this->asBatch()->post(route('batch_payment'), [
            'batch_id' => $this->batch->id, 'batch' => 'batch', 'total_amount_paid' => 500, 'total_fee_to_pay' => 500,
            'reg' => [1 => ['registrant_id' => $kwame->id, 'amount_paid' => 500]],
        ])->assertRedirect('https://checkout.paystack.com/x');

        $this->assertEquals(100, PaymentAttempt::sole()->amount);
    }

    public function test_a_listed_but_not_included_person_cannot_be_paid_for_by_the_batch(): void
    {
        $kwame = $this->person('Kwame');
        $this->existingMatch($kwame);

        $this->asBatch()->post(route('batch_payment'), [
            'batch_id' => $this->batch->id, 'batch' => 'batch', 'total_amount_paid' => 500, 'total_fee_to_pay' => 500,
            'reg' => [1 => ['registrant_id' => $kwame->id, 'amount_paid' => 500]],
        ])->assertForbidden();

        $this->assertSame(0, PaymentAttempt::count());
    }

    public function test_finance_can_take_batch_cash_for_an_included_person(): void
    {
        $finance = User::factory()->create(['event_id' => $this->event->id]);
        $finance->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));
        $new = $this->person('Newone', $this->batch->batch_no, fee: 300);
        $kwame = $this->person('Kwame', fee: 500, paid: 200);
        $ama = $this->person('Ama');
        $this->existingMatch($kwame, included: true);
        $this->existingMatch($ama);

        $this->actingAs($finance)->get("/execute_form/view/batch_cash_members/{$this->batch->batch_no}")
            ->assertOk()->assertSeeInOrder(['NEWONE', 'KWAME', 'Already registered', 'value="300.00"'], false)->assertDontSee('AMA MENSAH');

        $this->actingAs($finance)->from(route('payments'))->post(route('cash_payment.batch'), [
            'batch_no' => $this->batch->batch_no, 'date_received' => now()->toDateString(),
            'amounts' => [$new->id => 300, $kwame->id => 300],
        ])->assertSessionHas('success');
        $this->assertEquals(500, OnlinePayment::where('reg_id', $kwame->id)->sum('amount_paid'));
        $this->assertSame(2, OnlinePayment::where(['payment_mode' => 'cash', 'batch_no' => $this->batch->batch_no])->count());

        // Over the balance, or someone only listed: refused.
        $this->actingAs($finance)->from(route('payments'))->post(route('cash_payment.batch'), [
            'batch_no' => $this->batch->batch_no, 'date_received' => now()->toDateString(), 'amounts' => [$ama->id => 100],
        ])->assertSessionHasErrors('amounts');
    }

    /**
     * The real flow: log in with the batch token, open the batch page, then
     * include. Opening the page used to sign the batch out (the downloads
     * list forgot the session), so both Include buttons were refused.
     */
    public function test_a_batch_that_logged_in_and_opened_its_page_can_include(): void
    {
        $this->batch->update(['phone_number' => '+233249990000', 'token' => 'BATCHTOK10']);
        $a = $this->existingMatch($this->person('Kwame'));
        $b = $this->existingMatch($this->person('Ama'));
        $c = $this->existingMatch($this->person('Yaw'));

        $this->post(route('registrant_login'), ['email' => '0249990000', 'password' => 'BATCHTOK10'])
            ->assertRedirect(route('registrant_page_batch', absolute: false));

        $this->get(route('registrant_page_batch'))->assertOk()->assertSee('Include all');
        $this->assertInstanceOf(BatchLog::class, session('registrant'));

        $this->post(route('batch.include_member', $a->id))->assertSessionHas('success');
        $this->assertNotNull($a->fresh()->included_at);

        $this->get(route('registrant_page_batch'))->assertOk();
        $this->post(route('batch.include_all'))->assertSessionHas('success');
        $this->assertNotNull($b->fresh()->included_at);
        $this->assertNotNull($c->fresh()->included_at);
    }
}
