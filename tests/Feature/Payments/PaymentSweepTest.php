<?php

namespace Tests\Feature\Payments;

use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** Pending checkouts are followed up from the site's own traffic - no cron. */
class PaymentSweepTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private int $seq = 0;

    /** @var array<string, array> */
    private array $paystack = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config([
            'payments.web_sweep' => true, 'payments.sweep_minutes' => 15, 'payments.sweep_batch' => 10,
            'services.paystack.payment_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x',
        ]);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        Http::fake(['api.paystack.co/transaction/verify/*' => function ($request) {
            $tx = $this->paystack[basename(parse_url($request->url(), PHP_URL_PATH))] ?? null;

            return $tx ? Http::response(['status' => true, 'message' => 'Verification successful', 'data' => $tx])
                : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
        }]);
    }

    private function attempt(string $name, int $minutesAgo, bool $paidOnPaystack = false): PaymentAttempt
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 4, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "s{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 0, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => 'Yes', 'token' => "SW{$i}",
        ]);
        Registrant::create(['registration_no' => "EV-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => 500]);
        $attempt = PaymentAttempt::create(['reference' => "APOSA-26-SW{$i}", 'event_id' => $this->event->id, 'stage_id' => $stage->id, 'amount' => 500, 'status' => 'pending']);
        $attempt->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        if ($paidOnPaystack) {
            $this->paystack[$attempt->reference] = ['id' => 800 + $i, 'reference' => $attempt->reference, 'status' => 'success', 'amount' => 50000,
                'channel' => 'mobile_money', 'transaction_date' => now()->toIso8601String(), 'paid_at' => now()->toIso8601String()];
        }

        return $attempt;
    }

    public function test_a_page_visit_follows_up_old_pending_checkouts(): void
    {
        $paid = $this->attempt('Paidleft', 60, paidOnPaystack: true);
        $fresh = $this->attempt('Juststarted', 5, paidOnPaystack: true);

        $this->get('/')->assertOk();

        $this->assertSame(PaymentAttempt::PAID, $paid->fresh()->status);
        $this->assertSame(1, OnlinePayment::where('paystack_reference', $paid->reference)->count());
        $this->assertSame(PaymentAttempt::PENDING, $fresh->fresh()->status); // under 30 minutes: left for the webhook
    }

    public function test_it_runs_at_most_once_per_window(): void
    {
        $this->attempt('First', 60);
        $this->get('/')->assertOk();
        Http::assertSentCount(1);

        $this->attempt('Second', 60);
        $this->get('/')->assertOk();
        $this->get('/registrant_login')->assertOk();
        Http::assertSentCount(1); // still inside the 15-minute window

        $this->travel(16)->minutes();
        $this->get('/')->assertOk();
        Http::assertSentCount(3); // window passed: both pending attempts checked again
    }

    public function test_each_sweep_checks_a_limited_batch(): void
    {
        config(['payments.sweep_batch' => 2]);
        foreach (range(1, 5) as $n) {
            $this->attempt("Person{$n}", 60);
        }

        $this->get('/')->assertOk();

        Http::assertSentCount(2);
        $this->assertSame(2, PaymentAttempt::whereNotNull('last_checked_at')->count());
    }

    public function test_paystack_failing_never_breaks_the_page(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn () => throw new \RuntimeException('boom'));
        Log::spy();
        $this->attempt('Ama', 60);

        $this->get('/')->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains($msg, 'Pending payment sweep failed'));
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['payments.web_sweep' => false]);
        $this->attempt('Ama', 60, paidOnPaystack: true);

        $this->get('/')->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_registrant_sees_their_payment_as_soon_as_they_look(): void
    {
        config(['payments.web_sweep' => false]); // only the page's own check
        $attempt = $this->attempt('Ama', 5, paidOnPaystack: true);

        $this->withSession(['registrant' => $attempt->stage])->get(route('registrant_page'))
            ->assertOk()
            ->assertSee('data-payment-status="Paid in full"', false)
            ->assertDontSee('data-pending-attempt', false);

        $this->assertSame(PaymentAttempt::PAID, $attempt->fresh()->status);
    }

    public function test_the_command_uses_the_same_sweep(): void
    {
        config(['payments.web_sweep' => false]);
        $paid = $this->attempt('Ama', 60, paidOnPaystack: true);

        $this->artisan('payments:check-pending')
            ->expectsOutputToContain('Checked 1 pending attempt(s): 1 paid.')
            ->assertSuccessful();

        $this->assertSame(PaymentAttempt::PAID, $paid->fresh()->status);
    }
}
