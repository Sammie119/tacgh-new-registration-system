<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\PaymentTransfer;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Models\User;
use App\Services\Payments\PaymentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Finance moves a whole payment from one registrant to another, after reviewing it. */
class PaymentTransferTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $finance;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = $this->makeEvent();
        $this->finance = $this->userWith([RolesEnum::FINANCE->value => 'Write']);
    }

    private function makeEvent(): Event
    {
        return Event::create([
            'name' => 'Campmeeting 2026', 'description' => 'desc', 'code_prefix' => 'EV',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'Yes', 'status' => 'Pending', 'active_flag' => 1, 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function userWith(array $roles): User
    {
        $user = User::factory()->create(['event_id' => $this->event->id, 'name' => 'Finance Person']);
        foreach ($roles as $name => $access) {
            $role = Role::firstOrCreate(['name' => $name]);
            $user->assignRole($role);
            AssignPermissionToRole::create([
                'user_id' => $user->id, 'role_id' => $role->id,
                'permission_id' => Permission::firstOrCreate(['name' => $access])->id,
                'created_by' => 1, 'updated_by' => 1,
            ]);
        }

        return $user;
    }

    /** $fee null = not confirmed. */
    private function person(string $first, ?float $fee = 500, ?Event $event = null): RegistrantStage
    {
        $event ??= $this->event;
        $i = ++$this->seq;
        $stage = RegistrantStage::create([
            'title' => 1, 'first_name' => $first, 'surname' => 'Mensah', 'gender' => 1, 'date_of_birth' => '1990-01-01',
            'marital_status' => 1, 'nationality_id' => 1, 'phone_number' => sprintf('+2335400%05d', $i), 'email' => "p{$i}@example.com",
            'address' => 'N/A', 'position_held' => 1, 'profession' => 1, 'residence_country_id' => 1, 'languages_spoken' => 'English',
            'need_accommodation' => 0, 'emergency_contacts_name' => 'N/A', 'attendance_type' => 'In-Person', 'event_id' => $event->id, 'disability' => 0,
            'token' => "TOK{$i}", 'batch_no' => 0,
        ]);
        if ($fee !== null) {
            Registrant::create(['registration_no' => "EV-26-{$i}", 'stage_id' => $stage->id, 'event_id' => $event->id, 'total_fee' => $fee]);
        }

        return $stage;
    }

    private function payment(RegistrantStage $stage, float $amount, array $attrs = []): OnlinePayment
    {
        return OnlinePayment::create($attrs + [
            'reg_id' => $stage->id, 'event_id' => $stage->event_id, 'amount_paid' => $amount, 'amount_to_pay' => 500,
            'approved' => 1, 'payment_mode' => 'Paystack', 'payment_token' => 'TX'.(++$this->seq),
            'paystack_reference' => 'APOSA-26-REF'.$this->seq, 'date_paid' => '2026-12-20', 'batch_no' => 0,
        ]);
    }

    private function paid(RegistrantStage $stage): float
    {
        return (float) OnlinePayment::where('reg_id', $stage->id)->actualPayments()->sum('amount_paid');
    }

    public function test_the_review_shows_both_registrants_the_amount_and_the_reference(): void
    {
        $kofi = $this->person('Kofi');
        $ama = $this->person('Ama');
        $payment = $this->payment($kofi, 300);

        $this->actingAs($this->finance)->get(route('payment_transfer.create', $payment))
            ->assertOk()->assertSee('EV-26-2')->assertSee('KOFI');

        $this->actingAs($this->finance)->post(route('payment_transfer.review', $payment), ['receiver' => 'EV-26-2', 'reason' => 'Paid under the wrong name'])
            ->assertOk()
            ->assertSeeInOrder(['300.00', $payment->paystack_reference])
            ->assertSee('KOFI')->assertSee('AMA')
            ->assertSee('Paid under the wrong name')
            ->assertSee('Confirm transfer');

        // Reviewing changes nothing.
        $this->assertSame($kofi->id, (int) $payment->fresh()->reg_id);
    }

    public function test_confirming_moves_the_payment_once_and_keeps_a_history(): void
    {
        $kofi = $this->person('Kofi');
        $ama = $this->person('Ama');
        $payment = $this->payment($kofi, 300);

        $this->actingAs($this->finance)->post(route('payment_transfer.store', $payment), [
            'from_stage_id' => $kofi->id, 'to_stage_id' => $ama->id, 'reason' => 'Paid under the wrong name',
        ])->assertRedirect(route('payments'))->assertSessionHas('success');

        $this->assertSame($ama->id, (int) $payment->fresh()->reg_id);
        $this->assertSame(0.0, $this->paid($kofi));
        $this->assertSame(300.0, $this->paid($ama));
        $this->assertSame(1, OnlinePayment::count()); // moved, not copied

        $transfer = PaymentTransfer::sole();
        $this->assertSame([$kofi->id, $ama->id, 300.0, $payment->paystack_reference, $this->finance->id],
            [(int) $transfer->from_stage_id, (int) $transfer->to_stage_id, (float) $transfer->amount, $transfer->reference, (int) $transfer->transferred_by]);
        $this->assertSame(1, Activity::where('description', 'Payment transferred')->count());

        // Submitting again (double click, back button) moves nothing more.
        $this->actingAs($this->finance)->post(route('payment_transfer.store', $payment), [
            'from_stage_id' => $kofi->id, 'to_stage_id' => $ama->id, 'reason' => 'again',
        ])->assertSessionHas('error');
        $this->assertSame(1, PaymentTransfer::count());
        $this->assertSame(300.0, $this->paid($ama));

        // Both payment histories show the transfer.
        $this->actingAs($this->finance)->get("/execute_form/view/payment_history/{$ama->id}")->assertSee('transferred <strong>in</strong>', false);
        $this->actingAs($this->finance)->get("/execute_form/view/payment_history/{$kofi->id}")->assertSee('transferred <strong>out</strong>', false);
    }

    public function test_a_paystack_replay_after_the_transfer_does_not_record_it_again(): void
    {
        $kofi = $this->person('Kofi');
        $ama = $this->person('Ama');
        $payment = $this->payment($kofi, 300);
        $this->actingAs($this->finance)->post(route('payment_transfer.store', $payment), ['from_stage_id' => $kofi->id, 'to_stage_id' => $ama->id, 'reason' => 'x']);

        $result = (new PaymentRecorder)->recordSuccess(['reference' => $payment->paystack_reference, 'id' => $payment->payment_token, 'amount' => 30000], ['registrant' => $kofi]);

        $this->assertSame(PaymentRecorder::ALREADY_RECORDED, $result);
        $this->assertSame(1, OnlinePayment::count());
        $this->assertSame(0.0, $this->paid($kofi));
    }

    public function test_transfers_that_would_be_wrong_are_refused(): void
    {
        $kofi = $this->person('Kofi');
        $payment = $this->payment($kofi, 300);
        $cases = [
            'not confirmed' => $this->person('Esi', fee: null),
            'other event' => $this->person('Yaw', event: $this->makeEvent()),
            'owes less' => $this->person('Akua', fee: 200),
            'same person' => $kofi,
        ];

        foreach ($cases as $why => $to) {
            $this->actingAs($this->finance)->post(route('payment_transfer.store', $payment), [
                'from_stage_id' => $kofi->id, 'to_stage_id' => $to->id, 'reason' => 'x',
            ])->assertSessionHas('error');
            $this->assertSame($kofi->id, (int) $payment->fresh()->reg_id, $why);
        }

        // The review page explains instead of offering Confirm.
        $this->actingAs($this->finance)->post(route('payment_transfer.review', $payment), ['receiver' => Registrant::where('stage_id', $cases['owes less']->id)->value('registration_no'), 'reason' => 'x'])
            ->assertOk()->assertSee("This transfer can't be made", false)->assertSee('more than the receiving registrant owes')->assertDontSee('Confirm transfer');

        // A finance clearance row isn't a payment.
        $clearance = $this->payment($kofi, 0, ['payment_mode' => OnlinePayment::CLEARANCE_MODE, 'approved' => 2]);
        $ama = $this->person('Ama');
        $this->actingAs($this->finance)->post(route('payment_transfer.store', $clearance), ['from_stage_id' => $kofi->id, 'to_stage_id' => $ama->id, 'reason' => 'x'])
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentTransfer::count());
    }

    public function test_only_finance_and_admins_with_write_access_can_transfer(): void
    {
        $kofi = $this->person('Kofi');
        $ama = $this->person('Ama');
        $payment = $this->payment($kofi, 300);
        $form = ['from_stage_id' => $kofi->id, 'to_stage_id' => $ama->id, 'reason' => 'x'];

        $registrar = $this->userWith([RolesEnum::REGISTRAR->value => 'Write']);
        $this->actingAs($registrar)->get(route('payment_transfer.create', $payment))->assertForbidden();
        $this->actingAs($registrar)->post(route('payment_transfer.store', $payment), $form)->assertForbidden();

        $readOnly = $this->userWith([RolesEnum::FINANCE->value => 'Read']);
        $this->actingAs($readOnly)->post(route('payment_transfer.store', $payment), $form)->assertSessionHas('error');

        $this->assertSame($kofi->id, (int) $payment->fresh()->reg_id);
        $this->assertSame(0, PaymentTransfer::count());

        // A payment of another event isn't found.
        $other = $this->payment($this->person('Yaw', event: $this->makeEvent()), 100);
        $this->actingAs($this->finance)->get(route('payment_transfer.create', $other))->assertNotFound();
    }

    public function test_the_payment_history_offers_transfer_to_finance(): void
    {
        $kofi = $this->person('Kofi');
        $payment = $this->payment($kofi, 300);

        $this->actingAs($this->finance)->get("/execute_form/view/payment_history/{$kofi->id}")
            ->assertSee(route('payment_transfer.create', $payment), false);
    }
}
