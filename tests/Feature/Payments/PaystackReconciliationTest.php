<?php

namespace Tests\Feature\Payments;

use App\Enums\RolesEnum;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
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

class PaystackReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $finance;

    private int $seq = 0;

    /** @var array<string, array> Paystack's successful transactions, keyed by reference */
    private array $paystack = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config(['services.paystack.payment_url' => 'https://api.paystack.co', 'services.paystack.secret_key' => 'sk_test_x']);
        $this->event = Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->finance = User::factory()->create(['event_id' => $this->event->id]);
        $this->finance->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));

        Http::fake([
            'api.paystack.co/transaction/verify/*' => function ($request) {
                $tx = $this->paystack[basename(parse_url($request->url(), PHP_URL_PATH))] ?? null;

                return $tx ? Http::response(['status' => true, 'message' => 'Verification successful', 'data' => $tx])
                    : Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400);
            },
            'api.paystack.co/transaction*' => fn () => Http::response(['status' => true, 'data' => array_values($this->paystack), 'meta' => ['pageCount' => 1]]),
        ]);
    }

    private function person(string $name, float $fee): RegistrantStage
    {
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 4, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "r{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1,
            'languages_spoken' => 'English', 'need_accommodation' => 0, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $this->event->id, 'disability' => 0, 'confirmed' => 'Yes', 'token' => "RC{$i}",
        ]);
        Registrant::create(['registration_no' => "EV-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $this->event->id, 'total_fee' => $fee]);

        return $stage;
    }

    private function onPaystack(string $reference, int $id, float $amount, string $name = 'Payer'): void
    {
        $this->paystack[$reference] = ['id' => $id, 'reference' => $reference, 'status' => 'success', 'amount' => (int) round($amount * 100),
            'channel' => 'mobile_money', 'transaction_date' => now()->toIso8601String(), 'paid_at' => now()->toIso8601String(),
            'customer' => ['email' => 'payer@example.com'], 'metadata' => ['name' => $name, 'phone' => '+233540000000']];
    }

    private function recorded(RegistrantStage $stage, float $amount, string $token, ?string $reference = null): OnlinePayment
    {
        return OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'payment_mode' => 'mobile_money',
            'transaction_no' => $token, 'payment_token' => $token, 'paystack_reference' => $reference, 'amount_to_pay' => 0,
            'amount_paid' => $amount, 'date_paid' => now()->toDateString(), 'approved' => 1, 'payment_status' => 1]);
    }

    private function scenario(): array
    {
        $a = $this->person('Akos', 500);
        $b = $this->person('Bea', 300);
        $c = $this->person('Cobby', 200);
        $d = $this->person('Dede', 100);

        // A paid on Paystack, never recorded (closed the tab) - has an attempt.
        PaymentAttempt::create(['reference' => 'APOSA-26-AAA', 'event_id' => $this->event->id, 'stage_id' => $a->id, 'amount' => 500, 'status' => 'abandoned']);
        $this->onPaystack('APOSA-26-AAA', 101, 500, 'AKOS TEST');
        // B: matched, but stored before references were kept.
        $this->onPaystack('APOSA-26-BBB', 102, 300);
        $matched = $this->recorded($b, 300, '102');
        // C: Paystack 200, recorded 150.
        $this->onPaystack('APOSA-26-CCC', 103, 200);
        $this->recorded($c, 150, '103', 'APOSA-26-CCC');
        // Another app's payment on the same Paystack account: ignored.
        $this->onPaystack('OTHER-SHOP-1', 104, 999);
        // D: recorded here, not on Paystack.
        $this->recorded($d, 100, '999');
        // B also has a logged manual correction (cash) - overpaid, but not "missing from Paystack".
        $this->actingAs($this->finance);
        $correction = $this->recorded($b, 100, 'CASH-1');
        activity('finance')->performedOn($correction)->log('Online payment correction recorded');
        // An unfinished attempt.
        PaymentAttempt::create(['reference' => 'APOSA-26-PEND', 'event_id' => $this->event->id, 'stage_id' => $d->id, 'amount' => 50, 'status' => 'pending']);

        return compact('a', 'b', 'c', 'd', 'matched');
    }

    public function test_report_shows_each_section(): void
    {
        $s = $this->scenario();

        $response = $this->actingAs($this->finance)->get(route('paystack_reconciliation'));

        $response->assertOk();
        // Our Paystack payments only: 500 + 300 + 200 (OTHER-SHOP excluded).
        $response->assertSee('GHS 1,000.00')->assertSee('3 successful payments')->assertDontSee('OTHER-SHOP-1');
        $response->assertSeeInOrder(['1. Paid on Paystack, not recorded', 'APOSA-26-AAA', 'AKOS TEST', '500.00', 'Abandoned', 'Record now'], false);
        $response->assertSeeInOrder(['2. Recorded, not found on Paystack', 'DEDE TEST', '999', '100.00'], false);
        $response->assertDontSee('CASH-1'); // logged correction left out
        $response->assertSeeInOrder(['3. Amount differs', 'APOSA-26-CCC', '200.00', '150.00', '50.00'], false);
        $response->assertSeeInOrder(['4. Overpaid registrants', 'BEA TEST', '300.00', '400.00', '100.00'], false);
        $response->assertSeeInOrder(['5. Unfinished payment attempts', 'Pending', '1'], false);

        // Older payments get their Paystack reference filled in.
        $this->assertSame('APOSA-26-BBB', $s['matched']->fresh()->paystack_reference);
    }

    public function test_record_now_records_a_missed_payment(): void
    {
        $s = $this->scenario();

        $this->actingAs($this->finance)->from(route('paystack_reconciliation'))
            ->post(route('paystack_reconciliation.record'), ['reference' => 'APOSA-26-AAA'])
            ->assertSessionHas('success', 'Recorded APOSA-26-AAA: GHS 500.00.');

        $payment = OnlinePayment::where('reg_id', $s['a']->id)->first();
        $this->assertEquals(500, $payment->amount_paid);
        $this->assertSame('APOSA-26-AAA', $payment->paystack_reference);
        $this->assertSame(PaymentAttempt::PAID, PaymentAttempt::where('reference', 'APOSA-26-AAA')->value('status'));

        // Pressing it again doesn't record it twice.
        $this->actingAs($this->finance)->post(route('paystack_reconciliation.record'), ['reference' => 'APOSA-26-AAA'])
            ->assertSessionHas('success', 'APOSA-26-AAA was already recorded.');
        $this->assertSame(1, OnlinePayment::where('reg_id', $s['a']->id)->count());

        $this->actingAs($this->finance)->get(route('paystack_reconciliation'))
            ->assertSee('Every Paystack payment in this period is recorded.');
    }

    public function test_record_now_refuses_without_an_attempt(): void
    {
        $this->onPaystack('APOSA-26-ZZZ', 201, 80);

        $this->actingAs($this->finance)->post(route('paystack_reconciliation.record'), ['reference' => 'APOSA-26-ZZZ'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, "can't tell who paid"));
        $this->assertSame(0, OnlinePayment::count());
    }

    public function test_export_and_access(): void
    {
        $this->scenario();
        Excel::fake();

        $this->actingAs($this->finance)->get(route('paystack_reconciliation.export'))->assertOk();
        Excel::assertDownloaded('paystack-reconciliation-'.now()->format('Y-m-d').'.xlsx', function ($export) {
            $sections = array_count_values(array_column($export->array(), 0));

            return ($sections['Paid on Paystack, not recorded'] ?? 0) === 1 && ($sections['Amount differs'] ?? 0) === 1
                && ($sections['Recorded, not found on Paystack'] ?? 0) === 1 && ($sections['Overpaid'] ?? 0) === 1;
        });

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($allocator)->get(route('paystack_reconciliation'))->assertForbidden();
    }

    public function test_paystack_being_down_shows_a_message(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Service unavailable'], 503)]);

        $this->actingAs($this->finance)->get(route('paystack_reconciliation'))
            ->assertOk()->assertSee("Couldn't reach Paystack: Service unavailable", false);
    }
}
