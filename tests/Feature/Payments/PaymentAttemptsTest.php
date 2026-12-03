<?php

namespace Tests\Feature\Payments;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_webhook_secret';

    private Event $event;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); // no SMS/WhatsApp
        config(['services.paystack.payment_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => self::SECRET]);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function person(string $name, float $fee = 500, int $batchNo = 0): RegistrantStage
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 4, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 0, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => 'Yes',
            'token' => "PT{$i}", 'batch_no' => $batchNo,
        ]);
        Registrant::create(['registration_no' => "EV-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => $fee]);

        return $stage;
    }

    /** What Paystack's verify endpoint returns, by reference (set per test). */
    private array $paystackTransactions = [];

    private bool $fakeRegistered = false;

    /**
     * Paystack: initialize succeeds; verify answers from $paystackTransactions
     * (400 "not found" otherwise). Registered once - Http::fake uses the first
     * matching stub - and later calls just add transactions.
     */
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

    private function successTx(string $reference, float $amount, int $id = 5550001): array
    {
        return [$reference => ['id' => $id, 'status' => 'success', 'amount' => (int) round($amount * 100), 'channel' => 'mobile_money',
            'transaction_date' => now()->toIso8601String(), 'paid_at' => now()->toIso8601String(), 'gateway_response' => 'Approved']];
    }

    private function payNow(RegistrantStage $stage, float $amount): PaymentAttempt
    {
        $this->withSession(['registrant' => $stage])->post(route('make_payment'), ['stage_id' => $stage->id, 'total_fee' => $amount])
            ->assertRedirect('https://checkout.paystack.com/x');

        return PaymentAttempt::latest('id')->first();
    }

    private function webhook(array $payload, ?string $signature = null)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/paystack/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature ?? hash_hmac('sha512', $body, self::SECRET),
        ], $body);
    }

    private function financeUser(): User
    {
        $user = User::factory()->create(['event_id' => $this->event->id]);
        $user->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));

        return $user;
    }

    // ---- Attempts ----

    public function test_pay_now_saves_a_pending_attempt_that_never_counts_as_paid(): void
    {
        $this->fakePaystack();
        $stage = $this->person('Ama');

        $attempt = $this->payNow($stage, 200);

        $this->assertSame(PaymentAttempt::PENDING, $attempt->status);
        $this->assertSame($stage->id, (int) $attempt->stage_id);
        $this->assertSame(200.0, $attempt->amount);
        $this->assertStringStartsWith('APOSA-', $attempt->reference);
        $this->assertSame(0, OnlinePayment::count());

        $this->withSession(['registrant' => $stage])->get(route('registrant_page'))
            ->assertSee('data-payment-status="Not paid"', false)
            ->assertSee('data-pending-attempt', false)
            ->assertSee($attempt->reference);
    }

    public function test_a_refused_checkout_is_marked_failed(): void
    {
        Http::fake(['api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Invalid Subaccount.'], 404)]);
        $stage = $this->person('Ama');

        $this->withSession(['registrant' => $stage])->from(route('registrant_page'))
            ->post(route('make_payment'), ['stage_id' => $stage->id, 'total_fee' => 200]);

        $attempt = PaymentAttempt::first();
        $this->assertSame(PaymentAttempt::FAILED, $attempt->status);
        $this->assertSame('Invalid Subaccount.', $attempt->failure_reason);
    }

    // ---- Webhook ----

    public function test_webhook_with_a_bad_signature_is_rejected(): void
    {
        $this->fakePaystack();
        $attempt = $this->payNow($this->person('Ama'), 200);

        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]], 'not-the-signature')
            ->assertStatus(401);

        $this->assertSame(0, OnlinePayment::count());
        $this->assertSame(PaymentAttempt::PENDING, $attempt->fresh()->status);
    }

    public function test_webhook_records_the_payment_once_with_its_reference(): void
    {
        $stage = $this->person('Ama');
        $this->fakePaystack();
        $attempt = $this->payNow($stage, 200);
        $this->fakePaystack($this->successTx($attempt->reference, 200));

        $payload = ['event' => 'charge.success', 'data' => ['reference' => $attempt->reference, 'amount' => 20000]];
        $this->webhook($payload)->assertOk();
        $this->webhook($payload)->assertOk(); // Paystack retries

        $this->assertSame(1, OnlinePayment::count());
        $payment = OnlinePayment::first();
        $this->assertSame($stage->id, (int) $payment->reg_id);
        $this->assertEquals(200, $payment->amount_paid);
        $this->assertSame($attempt->reference, $payment->paystack_reference);
        $this->assertSame(PaymentAttempt::PAID, $attempt->fresh()->status);
        $this->assertSame(200.0, $attempt->fresh()->paid_amount);
    }

    public function test_the_amount_comes_from_paystack_not_the_webhook_body(): void
    {
        $stage = $this->person('Ama');
        $this->fakePaystack();
        $attempt = $this->payNow($stage, 200);
        $this->fakePaystack($this->successTx($attempt->reference, 150)); // Paystack really received 150

        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference, 'amount' => 99999900]])->assertOk();

        $this->assertEquals(150, OnlinePayment::sum('amount_paid'));
    }

    public function test_batch_split_comes_from_the_attempt_without_the_leaders_session(): void
    {
        $batch = BatchLog::create(['batch_no' => 7, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B7', 'total_registration_fees' => 0]);
        $a = $this->person('Akos', 300, 7);
        $b = $this->person('Kofi', 300, 7);
        $this->fakePaystack();
        $this->withSession(['registrant' => $batch])->post(route('batch_payment'), [
            'batch_id' => $batch->id, 'batch' => 'batch', 'total_amount_paid' => 400, 'total_fee_to_pay' => 600,
            'reg' => [1 => ['registrant_id' => $a->id, 'amount_paid' => 100], 2 => ['registrant_id' => $b->id, 'amount_paid' => 300]],
        ])->assertRedirect('https://checkout.paystack.com/x');
        $attempt = PaymentAttempt::first();
        $this->assertSame($batch->id, (int) $attempt->batch_log_id);
        $this->assertCount(2, $attempt->allocation);

        // Webhook arrives with no session at all.
        $this->flushSession();
        $this->fakePaystack($this->successTx($attempt->reference, 400));
        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]])->assertOk();

        $this->assertEquals(100, OnlinePayment::where('reg_id', $a->id)->sum('amount_paid'));
        $this->assertEquals(300, OnlinePayment::where('reg_id', $b->id)->sum('amount_paid'));
        $this->assertSame(2, OnlinePayment::where('paystack_reference', $attempt->reference)->count());
    }

    public function test_returning_to_the_site_and_the_webhook_record_one_payment(): void
    {
        $stage = $this->person('Ama');
        $this->fakePaystack();
        $attempt = $this->payNow($stage, 500);
        $this->fakePaystack($this->successTx($attempt->reference, 500));

        $this->withSession(['registrant' => $stage])->get(route('registrant_page', ['reference' => $attempt->reference]))
            ->assertOk()->assertSee('data-payment-status="Paid in full"', false);
        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]])->assertOk();

        $this->assertSame(1, OnlinePayment::count());
        $this->withSession(['registrant' => $stage])->get(route('registrant_page'))->assertDontSee('data-pending-attempt', false);
    }

    // ---- Scheduled check ----

    public function test_scheduled_check_records_missed_payments_and_closes_abandoned_ones(): void
    {
        $this->fakePaystack();
        $paid = $this->payNow($this->person('Paidbutleft'), 500);
        $abandoned = $this->payNow($this->person('Walkedaway'), 500);
        $old = $this->payNow($this->person('Neveropened'), 500);
        $recent = $this->payNow($this->person('Juststarted'), 500);
        PaymentAttempt::whereIn('id', [$paid->id, $abandoned->id])->update(['created_at' => now()->subHour()]);
        PaymentAttempt::where('id', $old->id)->update(['created_at' => now()->subDays(2)]);

        $this->fakePaystack($this->successTx($paid->reference, 500) + [
            $abandoned->reference => ['id' => 7, 'status' => 'abandoned', 'amount' => 50000, 'gateway_response' => 'The transaction was not completed'],
        ]);

        $this->artisan('payments:check-pending')->assertSuccessful();

        $this->assertSame(PaymentAttempt::PAID, $paid->fresh()->status);
        $this->assertSame(1, OnlinePayment::where('paystack_reference', $paid->reference)->count());
        $this->assertSame(PaymentAttempt::ABANDONED, $abandoned->fresh()->status);
        $this->assertSame(PaymentAttempt::EXPIRED, $old->fresh()->status);
        $this->assertSame(PaymentAttempt::PENDING, $recent->fresh()->status); // under 30 minutes: not checked yet
        $this->assertNull($recent->fresh()->last_checked_at);
    }

    public function test_a_late_payment_on_an_expired_attempt_is_still_recorded(): void
    {
        $stage = $this->person('Ama');
        $this->fakePaystack();
        $attempt = $this->payNow($stage, 500);
        $attempt->update(['status' => PaymentAttempt::EXPIRED]);

        $this->fakePaystack($this->successTx($attempt->reference, 500));
        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]])->assertOk();

        $this->assertSame(PaymentAttempt::PAID, $attempt->fresh()->status);
        $this->assertEquals(500, OnlinePayment::sum('amount_paid'));
    }

    // ---- Finance: Payment History and Payment Attempts page ----

    public function test_payment_history_shows_the_paystack_reference(): void
    {
        $stage = $this->person('Ama');
        $this->fakePaystack();
        $attempt = $this->payNow($stage, 500);
        $this->fakePaystack($this->successTx($attempt->reference, 500));
        $this->webhook(['event' => 'charge.success', 'data' => ['reference' => $attempt->reference]]);

        $this->actingAs($this->financeUser())->get("/execute_form/view/payment_history/{$stage->id}")
            ->assertOk()->assertSeeInOrder(['Paystack Ref.', $attempt->reference]);
    }

    public function test_payment_attempts_page_lists_filters_and_exports(): void
    {
        $this->fakePaystack();
        $ama = $this->payNow($this->person('Ama'), 200);
        $kofi = $this->payNow($this->person('Kofi'), 300);
        $kofi->update(['status' => PaymentAttempt::ABANDONED]);
        $finance = $this->financeUser();

        $this->actingAs($finance)->get(route('payment_attempts'))
            ->assertOk()
            ->assertSeeInOrder(['All', '2', 'Pending', '1', 'Paid', '0', 'Abandoned', '1'])
            ->assertSee($ama->reference)->assertSee('AMA TEST');

        $this->actingAs($finance)->get(route('payment_attempts', ['search' => $kofi->reference]))
            ->assertSee($kofi->reference)->assertDontSee($ama->reference);
        $this->actingAs($finance)->get(route('payment_attempts', ['status' => 'abandoned']))
            ->assertSee('KOFI TEST')->assertDontSee('AMA TEST');

        Excel::fake();
        $this->actingAs($finance)->get(route('payment_attempts.export'))->assertOk();
        Excel::assertDownloaded('payment-attempts-'.now()->format('Y-m-d').'.xlsx', fn ($export) => count($export->array()) === 2
            && in_array($ama->reference, array_column($export->array(), 1), true));
    }

    public function test_payment_attempts_page_is_for_finance_and_this_event_only(): void
    {
        $this->fakePaystack();
        $mine = $this->payNow($this->person('Ama'), 200);
        $other = Event::create(['name' => 'Other', 'description' => 'd', 'code_prefix' => 'OT', 'start_date' => now(), 'end_date' => now(), 'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $foreign = PaymentAttempt::create(['reference' => 'APOSA-26-FOREIGN', 'event_id' => $other->id, 'amount' => 50, 'status' => 'pending']);

        $this->actingAs($this->financeUser())->get(route('payment_attempts'))
            ->assertSee($mine->reference)->assertDontSee('APOSA-26-FOREIGN');
        $this->actingAs($this->financeUser())->post(route('payment_attempts.check', $foreign))->assertNotFound();

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($allocator)->get(route('payment_attempts'))->assertForbidden();
    }

    public function test_check_now_asks_paystack_and_records_a_payment(): void
    {
        $this->fakePaystack();
        $attempt = $this->payNow($this->person('Ama'), 200);
        $this->fakePaystack($this->successTx($attempt->reference, 200));

        $this->actingAs($this->financeUser())->from(route('payment_attempts'))
            ->post(route('payment_attempts.check', $attempt))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'now Paid'));

        $this->assertSame(PaymentAttempt::PAID, $attempt->fresh()->status);
        $this->assertSame(1, OnlinePayment::count());
    }
}
