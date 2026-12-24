<?php

namespace App\Services\Payments;

use App\Models\Admin\OnlinePayment;
use App\Models\PaymentTransfer;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a whole payment from one registrant to another (e.g. paid under
 * the wrong person). The payment row is moved, never copied, so it counts
 * once; its Paystack reference / receipt stay on it, so it can't be
 * recorded again either. Every transfer is kept in payment_transfers.
 */
class PaymentTransferService
{
    /** What the payment is known by: Paystack reference, receipt or transaction number. */
    public static function reference(OnlinePayment $payment): ?string
    {
        return $payment->paystack_reference ?: ($payment->payment_token ?: $payment->transaction_no);
    }

    /** Fee, paid and balance for a registrant in an event (null fee when not confirmed). */
    public function account(int $stageId, $eventId): array
    {
        $record = Registrant::primaryFor($stageId, $eventId);
        $paid = (float) OnlinePayment::where(['reg_id' => $stageId, 'event_id' => $eventId])->actualPayments()->sum('amount_paid');
        $fee = $record ? (float) $record->total_fee : null;

        return [
            'record' => $record,
            'fee' => $fee,
            'paid' => $paid,
            'balance' => $fee === null ? null : max($fee - $paid, 0),
        ];
    }

    /**
     * Why this payment can't go to $to, or [] when it can.
     *
     * @return string[]
     */
    public function check(OnlinePayment $payment, ?RegistrantStage $to, $eventId): array
    {
        $amount = (float) $payment->amount_paid;

        if ((string) $payment->event_id !== (string) $eventId) {
            return ['This payment is not in the current event.'];
        }
        if ($payment->payment_mode === OnlinePayment::CLEARANCE_MODE || $amount <= 0) {
            return ['Only a real payment with an amount can be transferred (not a finance clearance).'];
        }
        if (! $to) {
            return ['Choose the registrant to receive the payment.'];
        }
        if ((int) $to->id === (int) $payment->reg_id) {
            return ['The payment already belongs to this registrant. Choose someone else.'];
        }
        if ((string) $to->event_id !== (string) $eventId) {
            return ['The receiving registrant is registered for another event.'];
        }

        $account = $this->account($to->id, $eventId);
        if (! $account['record']) {
            return ['The receiving registrant has not confirmed their registration yet, so they have no fee to pay. Ask them to confirm first.'];
        }
        if ($amount > $account['balance'] + 0.001) {
            return ['The payment (GHS '.number_format($amount, 2).') is more than the receiving registrant owes (GHS '.number_format($account['balance'], 2).'). A transfer can\'t overpay them.'];
        }

        return [];
    }

    /**
     * Move the payment. $expectedFromStageId is who the admin saw it on when
     * reviewing: if it has moved since (double submit, another admin), refuse.
     */
    public function transfer(OnlinePayment $payment, int $expectedFromStageId, RegistrantStage $to, string $reason, $eventId): PaymentTransfer
    {
        $transfer = DB::transaction(function () use ($payment, $expectedFromStageId, $to, $reason, $eventId) {
            $locked = OnlinePayment::whereKey($payment->id)->lockForUpdate()->first();

            if (! $locked || (int) $locked->reg_id !== $expectedFromStageId) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been transferred or changed since you reviewed it. Nothing was moved.']);
            }
            if ($errors = $this->check($locked, $to, $eventId)) {
                throw ValidationException::withMessages(['payment' => $errors[0]]);
            }

            $receiverFee = (float) Registrant::primaryFor($to->id, $eventId)->total_fee;

            $locked->update([
                'reg_id' => $to->id,
                // The receiver's batch (0 = individual), so batch totals follow the money.
                'batch_no' => (int) $to->batch_no,
                'amount_to_pay' => $receiverFee,
                'event_total_fee' => $receiverFee,
            ]);

            return PaymentTransfer::create([
                'online_payment_id' => $locked->id,
                'from_stage_id' => $expectedFromStageId,
                'to_stage_id' => $to->id,
                'amount' => $locked->amount_paid,
                'reference' => self::reference($locked),
                'reason' => $reason,
                'event_id' => $eventId,
                'transferred_by' => auth()->id(),
            ]);
        });

        activity('finance')
            ->causedBy(auth()->user())
            ->performedOn($payment)
            ->withProperties([
                'from_stage_id' => $transfer->from_stage_id,
                'to_stage_id' => $transfer->to_stage_id,
                'amount' => (float) $transfer->amount,
                'reference' => $transfer->reference,
                'reason' => $reason,
            ])
            ->log('Payment transferred');

        // Now paid in full: place them in a room as a payment would.
        (new PaymentRecorder)->allocateRoomsFor([$to]);

        return $transfer;
    }
}
