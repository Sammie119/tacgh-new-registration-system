<?php

namespace Tests\Feature\Payments;

use App\Enums\RolesEnum;
use App\Jobs\SmsNotificationJob;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CashPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $finance;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $venue = EventVenue::create(['name' => 'UCC', 'region_id' => 1, 'location' => 'Cape Coast', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->event = $this->makeEvent('Campmeeting 2026', $venue->id);
        $this->finance = User::factory()->create(['event_id' => $this->event->id, 'name' => 'Finance Officer']);
        $this->finance->assignRole(Role::firstOrCreate(['name' => RolesEnum::FINANCE->value]));
    }

    private function makeEvent(string $name, ?int $venueId = null): Event
    {
        return Event::create([
            'name' => $name, 'description' => 'desc', 'code_prefix' => 'EV', 'venue_id' => $venueId,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function person(string $name, float $fee = 500, int $batchNo = 0, ?string $phone = null, ?Event $event = null, int $needRoom = 0): RegistrantStage
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $name, 'surname' => 'Test', 'gender' => 3, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => $phone ?? sprintf('+2335400%05d', $i), 'email' => "c{$i}@example.com",
            'address' => 'Address', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 64,
            'languages_spoken' => 'English', 'need_accommodation' => $needRoom, 'emergency_contacts_name' => 'Contact',
            'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0, 'confirmed' => 'Yes',
            'token' => "CT{$i}", 'batch_no' => $batchNo,
        ]);
        $fees = fn ($type) => EventFees::firstOrCreate(['event_id' => $event->id, 'fee_type' => $type], ['description' => 'Standard', 'fee_amount' => 0, 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1])->id;
        Registrant::create(['registration_no' => "AP26-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee,
            'accommodation_type' => $fees('accommodation'), 'registration_type' => $fees('registration_fee')]);

        return $stage;
    }

    private function cash(RegistrantStage $stage, $amount, array $extra = [])
    {
        return $this->actingAs($this->finance)->from(route('payments'))->post(route('cash_payment'), array_merge([
            'stage_id' => $stage->id, 'amount' => $amount, 'date_received' => now()->toDateString(), 'note' => 'At the desk',
        ], $extra));
    }

    public function test_recording_cash_updates_the_balance_texts_the_payer_and_is_logged(): void
    {
        $mavis = $this->person('Mavis', 450, phone: '+233556226864');

        $this->cash($mavis, 450)->assertSessionHas('success', 'Cash payment recorded. Receipt CASH-'.now()->format('y').'-0001. An SMS has been sent to the registrant.');

        $row = OnlinePayment::sole();
        $this->assertSame('cash', $row->payment_mode);
        $this->assertSame('CASH-'.now()->format('y').'-0001', $row->payment_token);
        $this->assertEquals(450, $row->amount_paid);
        $this->assertStringContainsString('Cash received by Finance Officer – At the desk', $row->comment);

        $this->actingAs($this->finance)->get(route('payments', ['status' => 'paid']))->assertSee('MAVIS');

        Bus::assertDispatched(SmsNotificationJob::class, function ($job) {
            $to = (fn () => $this->to)->call($job);
            $msg = (fn () => $this->msg)->call($job);

            return $to === '+233556226864' && str_contains($msg, 'GHS 450.00 for MAVIS TEST')
                && str_contains($msg, 'balance GHS 0.00') && str_contains($msg, 'Receipt CASH-');
        });
        $this->assertSame('Cash payment recorded', Activity::where('log_name', 'finance')->latest('id')->value('description'));
    }

    public function test_part_payment_leaves_the_rest_due_and_shows_on_the_registrant_page(): void
    {
        $stage = $this->person('Akos', 500);

        $this->cash($stage, 200)->assertSessionHas('success');

        $this->withSession(['registrant' => $stage])->get(route('registrant_page'))
            ->assertSee('data-payment-status="Part-paid"', false)
            ->assertSeeInOrder(['Payment History', 'cash', '200.00'], false);
        $this->actingAs($this->finance)->get(route('payments', ['status' => 'partial']))->assertSee('AKOS');
    }

    public function test_receipt_numbers_run_on_per_event(): void
    {
        $a = $this->person('Ama');
        $b = $this->person('Kofi');
        $this->cash($a, 100);
        $this->cash($b, 100);
        $this->cash($a, 50);

        $yy = now()->format('y');
        $this->assertSame(["CASH-{$yy}-0001", "CASH-{$yy}-0002", "CASH-{$yy}-0003"], OnlinePayment::orderBy('id')->pluck('payment_token')->all());

        // Another event starts its own sequence.
        $other = $this->makeEvent('Youth Camp');
        $this->finance->update(['event_id' => $other->id]);
        $this->cash($this->person('Esi', 300, event: $other), 300);
        $this->assertSame("CASH-{$yy}-0001", OnlinePayment::where('event_id', $other->id)->value('payment_token'));
    }

    public function test_invalid_cash_is_refused(): void
    {
        $stage = $this->person('Ama', 300);
        $this->cash($stage, 100);

        $this->cash($stage, 250)->assertSessionHasErrors(['amounts' => 'AMA TEST: only GHS 200.00 is due.']);
        $this->cash($stage, 0)->assertSessionHasErrors('amount');
        $this->cash($stage, 50, ['date_received' => now()->addDay()->toDateString()])->assertSessionHasErrors('date_received');

        $elsewhere = $this->person('Elsewhere', 300, event: $this->makeEvent('Other'));
        $this->cash($elsewhere, 50)->assertSessionHasErrors('registrant');

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($allocator)->post(route('cash_payment'), ['stage_id' => $stage->id, 'amount' => 50, 'date_received' => now()->toDateString()])
            ->assertForbidden();

        $this->assertSame(1, OnlinePayment::count());
    }

    public function test_batch_cash_is_split_per_member_under_one_receipt(): void
    {
        BatchLog::create(['batch_no' => 9, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B9', 'total_registration_fees' => 0]);
        $isaac = $this->person('Isaac', 550, 9, '+233556689548');
        $mavis = $this->person('Mavis', 450, 9, '+233556226864');
        $child = $this->person('Mani', 250, 9, '+233556226864'); // shares Mavis's phone
        $skipped = $this->person('Mayeyi', 250, 9, '+233556226864');

        $this->actingAs($this->finance)->get('/execute_form/view/batch_cash_members/9')
            ->assertOk()->assertSeeInOrder(['ISAAC', '550.00', 'value="550.00"', 'MAVIS', 'value="450.00"'], false);

        $this->actingAs($this->finance)->from(route('payments'))->post(route('cash_payment.batch'), [
            'batch_no' => 9, 'date_received' => now()->toDateString(),
            'amounts' => [$isaac->id => 550, $mavis->id => 200, $child->id => 250, $skipped->id => 0],
        ])->assertSessionHas('success');

        $receipt = 'CASH-'.now()->format('y').'-0001';
        $this->assertSame(3, OnlinePayment::where('payment_token', $receipt)->count());
        $this->assertSame(0, OnlinePayment::where('reg_id', $skipped->id)->count());
        $this->assertEquals(200, OnlinePayment::where('reg_id', $mavis->id)->sum('amount_paid'));

        // One SMS per phone: Isaac's, and one combined for the shared family phone.
        Bus::assertDispatchedTimes(SmsNotificationJob::class, 2);
        Bus::assertDispatched(SmsNotificationJob::class, function ($job) {
            $msg = (fn () => $this->msg)->call($job);

            return (fn () => $this->to)->call($job) === '+233556226864'
                && str_contains($msg, 'GHS 200.00 for MAVIS TEST') && str_contains($msg, 'balance GHS 250.00')
                && str_contains($msg, 'GHS 250.00 for MANI TEST');
        });
    }

    public function test_batch_cash_refuses_an_amount_over_a_members_balance(): void
    {
        BatchLog::create(['batch_no' => 9, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B9', 'total_registration_fees' => 0]);
        $a = $this->person('Isaac', 550, 9);
        $b = $this->person('Mavis', 450, 9);

        $this->actingAs($this->finance)->from(route('payments'))->post(route('cash_payment.batch'), [
            'batch_no' => 9, 'date_received' => now()->toDateString(), 'amounts' => [$a->id => 550, $b->id => 999],
        ])->assertSessionHasErrors('amounts');

        $this->assertSame(0, OnlinePayment::count()); // nothing saved when one line is wrong
    }

    public function test_paying_in_full_with_cash_allocates_a_room(): void
    {
        $residence = Accommodation::create(['name' => 'Hall 1', 'venue_id' => $this->event->venue_id, 'gender' => 'A', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $block = AccommodationBlock::create(['name' => 'Block A', 'residence_id' => $residence->id, 'total_rooms' => 1, 'total_floors' => 1, 'gender' => 'A', 'status' => 'Active', 'created_by' => 1, 'updated_by' => 1]);
        $room = AccommodationRoom::create(['room_no' => 1, 'floor_no' => 1, 'floor_name' => 'G', 'block_id' => $block->id, 'residence_id' => $residence->id,
            'total_occupants' => 4, 'prefix' => '', 'suffix' => '', 'gender' => 'A', 'type' => 'Regular', 'assign' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $stage = $this->person('Kofi', 500, needRoom: 1);

        $this->cash($stage, 500);

        $this->assertTrue(AssignedRoomEpisode::where(['room_id' => $room->id, 'active_flag' => 1])->exists());
    }

    public function test_voiding_removes_a_cash_receipt_but_never_a_paystack_payment(): void
    {
        $stage = $this->person('Ama', 500);
        $this->cash($stage, 300);
        $paystack = OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'payment_mode' => 'mobile_money',
            'payment_token' => '555', 'amount_paid' => 100, 'amount_to_pay' => 500, 'date_paid' => now()->toDateString()]);
        $receipt = 'CASH-'.now()->format('y').'-0001';

        $this->actingAs($this->finance)->get("/execute_form/view/payment_history/{$stage->id}")
            ->assertSee(route('cash_payment.void', $receipt), false);

        $this->actingAs($this->finance)->from(route('payments'))->post(route('cash_payment.void', '555'), ['reason' => 'test'])
            ->assertSessionHasErrors('receipt');
        $this->actingAs($this->finance)->from(route('payments'))->post(route('cash_payment.void', $receipt), ['reason' => 'Entered twice'])
            ->assertSessionHas('success');

        $this->assertSame([$paystack->id], OnlinePayment::pluck('id')->all());
        $this->assertSame('Entered twice', Activity::where('description', 'Cash payment voided')->latest('id')->first()->properties['reason']);
    }

    public function test_reports_treat_cash_separately_from_paystack(): void
    {
        $stage = $this->person('Ama', 500);
        $this->cash($stage, 300);
        OnlinePayment::create(['reg_id' => $stage->id, 'event_id' => $this->event->id, 'payment_mode' => 'mobile_money',
            'payment_token' => '555', 'amount_paid' => 100, 'amount_to_pay' => 500, 'date_paid' => now()->toDateString()]);

        $this->actingAs($this->finance)->get(route('financial_report', ['report' => 'generate_report']))
            ->assertSeeInOrder(['Registration Fees – Online (Paystack)', '100.00', 'Registration Fees – Cash', '300.00']);

        \Illuminate\Support\Facades\Http::fake(['api.paystack.co/*' => \Illuminate\Support\Facades\Http::response(['status' => true, 'data' => [], 'meta' => ['pageCount' => 1]])]);
        config(['services.paystack.payment_url' => 'https://api.paystack.co']);
        $this->actingAs($this->finance)->get(route('paystack_reconciliation'))
            ->assertOk()->assertDontSee('CASH-'.now()->format('y').'-0001');
    }

    public function test_cash_payments_page_lists_every_receipt_with_totals_search_and_export(): void
    {
        BatchLog::create(['batch_no' => 9, 'event_id' => $this->event->id, 'email' => 'lead@example.com', 'confirmed' => 'No', 'token' => 'B9', 'total_registration_fees' => 0]);
        $ama = $this->person('Ama', 500);
        $isaac = $this->person('Isaac', 550, 9);
        $mavis = $this->person('Mavis', 450, 9);
        $this->cash($ama, 300, ['note' => 'Paid at the desk']);
        $this->actingAs($this->finance)->post(route('cash_payment.batch'), [
            'batch_no' => 9, 'date_received' => now()->toDateString(), 'amounts' => [$isaac->id => 550, $mavis->id => 450],
        ]);
        // Paystack payments are not listed.
        OnlinePayment::create(['reg_id' => $ama->id, 'event_id' => $this->event->id, 'payment_mode' => 'mobile_money',
            'payment_token' => '555', 'amount_paid' => 100, 'amount_to_pay' => 500, 'date_paid' => now()->toDateString()]);
        $yy = now()->format('y');

        $this->actingAs($this->finance)->get(route('cash_payments'))
            ->assertOk()
            ->assertSee('GHS 1,300.00')
            ->assertSee('2 / 3')
            ->assertSeeInOrder(["CASH-{$yy}-0002", 'ISAAC TEST', '+ 1 other', '1,000.00', 'Finance Officer',
                "CASH-{$yy}-0001", 'AMA TEST', '300.00', 'Paid at the desk'])
            ->assertDontSee('MAVIS TEST')   // batch rows stay on one line
            ->assertSee("/execute_form/view/cash_receipt/CASH-{$yy}-0002", false)
            ->assertDontSee('555');

        // View: everyone on the receipt, with the void form.
        $this->actingAs($this->finance)->get("/execute_form/view/cash_receipt/CASH-{$yy}-0002")
            ->assertOk()
            ->assertSeeInOrder(['ISAAC TEST', '550.00', 'MAVIS TEST', '450.00', 'Total (2 people)', '1,000.00'])
            ->assertSee(route('cash_payment.void', "CASH-{$yy}-0002"), false);
        $this->actingAs($this->finance)->get('/execute_form/view/cash_receipt/CASH-99-9999')->assertNotFound();

        $this->actingAs($this->finance)->get(route('cash_payments', ['search' => 'mavis']))
            ->assertSee("CASH-{$yy}-0002")->assertDontSee("CASH-{$yy}-0001");
        $this->actingAs($this->finance)->get(route('cash_payments', ['from' => now()->addDay()->toDateString()]))
            ->assertSee('No cash payments match this search');

        \Maatwebsite\Excel\Facades\Excel::fake();
        $this->actingAs($this->finance)->get(route('cash_payments.export'))->assertOk();
        \Maatwebsite\Excel\Facades\Excel::assertDownloaded('cash-payments-'.now()->format('Y-m-d').'.xlsx',
            fn ($export) => count($export->array()) === 3 && array_sum(array_column($export->array(), 4)) == 1300);

        $allocator = User::factory()->create(['event_id' => $this->event->id]);
        $allocator->assignRole(Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($allocator)->get(route('cash_payments'))->assertForbidden();
    }
}
