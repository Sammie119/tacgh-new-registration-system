<?php

/**
 * Created by PhpStorm.
 * User: mantey
 * Date: 09/11/2021
 * Time: 11:19 PM
 */

namespace App\Http\Traits;

use App\Helpers\Utils;
use Illuminate\Support\Facades\Http;

trait SMSNotify
{
    public function sendMessage($to, $message, $type = 'sms'): void
    {
        if ($type == 'sms') {
            $this->sendSms($to, $message);
        } elseif ($type == 'whatsapp') {
            $this->sendWhatsApp($to, $message);
        } else {
            return;
        }

    }

    public function sendSms($to, $message)
    {
        try {
            $apiKey = config('reg_notification.sms_mnotify.api_key'); // env('SMS_API_KEY');
            $endPoint = config('reg_notification.sms_mnotify.api_endpoint');
            $sender_id = config('reg_notification.sms_mnotify.sender_id');

            $contact = ["$to"];

            $url = $endPoint.'?key='.$apiKey;
            $data = [
                'recipient' => $contact,
                'sender' => $sender_id,
                'message' => $message,
                'is_schedule' => 'false',
                'schedule_date' => '',
            ];

            $ch = curl_init();
            $headers = [];
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            $body = curl_exec($ch);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                return ['code' => -99, 'message' => 'Could not reach mNotify: '.$curlError];
            }

            // mNotify's answer as it is: success has code 2000; an error may
            // have no code at all (e.g. {"error": "...ip address..."}).
            $result = json_decode($body, true);

            return is_array($result) ? $result : ['code' => -99, 'message' => mb_substr((string) $body, 0, 500)];
        } catch (\Throwable $e) {
            return ['code' => -99, 'message' => 'Sorry some error occurred '.$e->getMessage()];
        }
    }

    /**
     * WhatsApp through ChatbotsAfrica (official WhatsApp Business API).
     * Free text only reaches people who messaged the business number in the
     * last 24 hours; anyone else needs an approved template.
     *
     * @return array{ok: bool, error: ?string, message_id: ?string, raw: string}
     */
    public function sendWhatsApp($to, $message): array
    {
        $apiKey = (string) config('reg_notification.whatsapp_chatbotsafrica.api_key');
        $baseUrl = rtrim((string) config('reg_notification.whatsapp_chatbotsafrica.base_url'), '/');

        if ($apiKey === '') {
            return ['ok' => false, 'error' => 'WhatsApp is not set up (CHATBOTSAFRICA_API_KEY missing)', 'message_id' => null, 'raw' => ''];
        }

        // International format, digits only, no "+": 233241234567.
        $destination = preg_replace('/\D/', '', Utils::normalizeGhanaPhone(trim((string) $to)));

        try {
            $response = Http::connectTimeout(5)->timeout(15)->acceptJson()
                ->post($baseUrl.'/send/message', [
                    'apikey' => $apiKey,
                    'destination' => $destination,
                    'message' => $message,
                ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not reach ChatbotsAfrica: '.$e->getMessage(), 'message_id' => null, 'raw' => ''];
        }

        $raw = (string) $response->body();
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $status = $body['status'] ?? null;
        $errors = array_values(array_filter((array) ($body['errors'] ?? []), fn ($e) => is_string($e) && $e !== ''));

        $ok = $response->successful() && ! $errors
            && ($body['success'] ?? true) !== false
            && ! ($status === false || (is_string($status) && in_array(strtolower($status), ['error', 'failed', 'fail'], true)));

        $error = null;
        if (! $ok) {
            $message = $body['message'] ?? $body['error'] ?? null;
            $error = $errors ? implode(' ', $errors)
                : (is_string($message) && $message !== '' ? $message : 'HTTP '.$response->status());
        }

        // The WhatsApp message id (wamid), wherever the reply puts it.
        preg_match('/wamid\.[A-Za-z0-9=_\-]+/', $raw, $m);

        return ['ok' => $ok, 'error' => $error, 'message_id' => $m[0] ?? null, 'raw' => $raw];
    }
}
