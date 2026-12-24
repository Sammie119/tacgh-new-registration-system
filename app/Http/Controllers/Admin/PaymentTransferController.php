<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Payments\PaymentTransferService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Finance moves a whole payment from one registrant to another:
 * choose the receiver, review both sides, then confirm.
 */
class PaymentTransferController extends Controller
{
    public function __construct(private PaymentTransferService $transfers) {}

    public function create(OnlinePayment $payment)
    {
        $eventId = $this->ownPayment($payment);

        return view('admin.finance.transfer.create', [
            'payment' => $payment,
            'reference' => PaymentTransferService::reference($payment),
            'from' => RegistrantStage::find($payment->reg_id),
            'from_account' => $this->transfers->account((int) $payment->reg_id, $eventId),
            'receivers' => $this->receivers($eventId, (int) $payment->reg_id),
        ]);
    }

    public function review(Request $request, OnlinePayment $payment)
    {
        $eventId = $this->ownPayment($payment);
        $data = $request->validate([
            'receiver' => 'required|string|max:100',
            'reason' => 'required|string|max:255',
        ], ['receiver.required' => 'Choose the registrant to receive the payment.', 'reason.required' => 'Give a reason for the transfer.']);

        $to = $this->findReceiver($data['receiver'], $eventId);
        if (! $to) {
            return back()->withInput()->withErrors(['receiver' => "No confirmed registrant \"{$data['receiver']}\" in this event. Pick one from the list."]);
        }

        $amount = (float) $payment->amount_paid;
        $fromAccount = $this->transfers->account((int) $payment->reg_id, $eventId);
        $toAccount = $this->transfers->account($to->id, $eventId);

        return view('admin.finance.transfer.review', [
            'payment' => $payment,
            'reference' => PaymentTransferService::reference($payment),
            'amount' => $amount,
            'reason' => $data['reason'],
            'from' => RegistrantStage::find($payment->reg_id),
            'to' => $to,
            'from_account' => $fromAccount,
            'to_account' => $toAccount,
            // Balances once the payment has moved.
            'from_balance_after' => $fromAccount['fee'] === null ? null : max($fromAccount['fee'] - ($fromAccount['paid'] - $amount), 0),
            'to_balance_after' => $toAccount['fee'] === null ? null : max($toAccount['fee'] - ($toAccount['paid'] + $amount), 0),
            'problems' => $this->transfers->check($payment, $to, $eventId),
        ]);
    }

    public function store(Request $request, OnlinePayment $payment)
    {
        $eventId = $this->ownPayment($payment);
        $data = $request->validate([
            'from_stage_id' => 'required|integer',
            'to_stage_id' => 'required|integer',
            'reason' => 'required|string|max:255',
        ]);

        $from = RegistrantStage::find($data['from_stage_id']);
        $to = RegistrantStage::find($data['to_stage_id']);
        if (! $to) {
            return redirect()->route('payments')->with('error', 'The receiving registrant was not found. Nothing was moved.');
        }

        try {
            $transfer = $this->transfers->transfer($payment, (int) $data['from_stage_id'], $to, $data['reason'], $eventId);
        } catch (ValidationException $e) {
            // Back to the start for this payment, which shows who it is on now.
            return redirect()->route('payment_transfer.create', $payment)->with('error', 'Transfer not completed: '.collect($e->errors())->flatten()->first());
        }

        $message = 'Payment of GHS '.number_format((float) $transfer->amount, 2)
            .($transfer->reference ? " ({$transfer->reference})" : '')
            .' transferred from '.event_registrant_name($from?->id).' to '.event_registrant_name($to->id).'.';

        // Moving money off someone who already has a room doesn't take the room back.
        $fromRecord = $from ? Registrant::primaryFor($from->id, $eventId) : null;
        if ($fromRecord?->room_no && ($this->transfers->account($from->id, $eventId)['balance'] ?? 0) > 0) {
            $message .= ' '.event_registrant_name($from->id).' now has a balance but keeps their room - review it in Room Allocation if needed.';
        }

        return redirect()->route('payments')->with('success', $message);
    }

    /** The payment, in the admin's current event. */
    private function ownPayment(OnlinePayment $payment)
    {
        $eventId = get_logged_in_user_event_id();
        abort_unless((string) $payment->event_id === (string) $eventId, 404, 'Payment not found in this event.');

        return $eventId;
    }

    /** Confirmed registrants of the event, for the searchable list: reg no => "NAME (balance GHS x)". */
    private function receivers($eventId, int $exceptStageId)
    {
        $paid = OnlinePayment::where('event_id', $eventId)->actualPayments()
            ->selectRaw('reg_id, SUM(amount_paid) as paid')->groupBy('reg_id')->pluck('paid', 'reg_id');

        return Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))
            ->where('stage_id', '!=', $exceptStageId)
            ->with('stage:id,title,first_name,other_names,surname')
            ->orderBy('registration_no')
            ->get(['id', 'stage_id', 'registration_no', 'total_fee'])
            ->filter(fn ($r) => $r->stage)
            ->map(fn ($r) => [
                'registration_no' => $r->registration_no,
                'label' => strtoupper(trim($r->stage->first_name.' '.$r->stage->other_names.' '.$r->stage->surname))
                    .' (balance GHS '.number_format(max((float) $r->total_fee - (float) ($paid[$r->stage_id] ?? 0), 0), 2).')',
            ])->values();
    }

    /** The receiver by registration number (what the list submits), in this event. */
    private function findReceiver(string $value, $eventId): ?RegistrantStage
    {
        $regNo = trim(explode(' ', trim($value))[0]);
        $stageId = Registrant::where(['event_id' => $eventId, 'registration_no' => $regNo])->orderBy('id')->value('stage_id');

        return $stageId ? RegistrantStage::where('event_id', $eventId)->find($stageId) : null;
    }
}
