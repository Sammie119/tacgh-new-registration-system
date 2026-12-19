<?php

/**
 * Created by PhpStorm.
 * User: mantey
 * Date: 09/11/2021
 * Time: 11:19 PM
 */

namespace App\Http\Traits;

trait SMSNotify
{
    public function sendMessage($to, $message, $type = 'sms'): void
    {
        if ($type == 'sms') {
            $this->sendSms($to, $message);
        } elseif ($type == 'whatsapp') {
            //            $this->sendWhatsAppNotification($to,$message);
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

    public function sendWhatsApp($to, $message)
    {
        $to = substr($to, 1);
        $apiKey = config('reg_notification.whatsapp_waapi.apiKey');
        $endpoint = config('reg_notification.whatsapp_waapi.api_endpoint');

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode([
                'chatId' => $to.'@c.us',
                'message' => $message,
            ]),
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                "authorization: Bearer $apiKey",
                'content-type: application/json',
            ],
        ]);

        $response = curl_exec($curl);
        $err = curl_error($curl);

        curl_close($curl);

        if ($err) {
            return 'cURL Error #:'.$err;
        } else {
            return $response;
        }
    }
}
