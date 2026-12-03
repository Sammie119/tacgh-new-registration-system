<?php

namespace App\Http\Controllers;

use App\Exceptions\PaystackException;
use App\Helpers\PayStackPayment;
use App\Services\Payments\PaymentRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Paystack calls this for every charge, whether or not the registrant
 * comes back to the site. Set it in the Paystack dashboard:
 * Settings -> API Keys & Webhooks -> https://<site>/api/paystack/webhook
 */
class PaystackWebhookController extends Controller
{
    public function __invoke(Request $request)
    {
        $secret = (string) config('services.paystack.secret_key');
        $signature = (string) $request->header('x-paystack-signature');
        $expected = hash_hmac('sha512', $request->getContent(), $secret);

        if ($secret === '' || $signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('Paystack webhook with a bad signature', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $event = $request->input('event');
        $reference = $request->input('data.reference');

        if ($event === 'charge.success' && $reference) {
            try {
                // Don't trust the webhook body for the amount: ask Paystack.
                $reply = (new PayStackPayment)->verifyTransaction($reference);
                if (($reply['data']['status'] ?? null) === 'success') {
                    (new PaymentRecorder)->recordSuccess($reply['data'], null, $reply);
                }
            } catch (PaystackException) {
                // Logged by the client; the scheduled check will retry.
            }
        }

        return response()->json(['received' => true]);
    }
}
