<?php

return [
    //    APIV1_MNOTIFY_API_KEY
    'sms_mnotify' => [
        'api_key' => env('APIV2_MNOTIFY_API_KEY', ''),
        'api_endpoint' => env('MNOTIFY_ENDPOINT', ''),
        'sender_id' => env('MNOTIFY_SENDER_ID', ''),
        //        'sms_mgs'=>env('SMS_MSG',''),
    ],

    // WhatsApp: ChatbotsAfrica (official WhatsApp Business API).
    'whatsapp_chatbotsafrica' => [
        'api_key' => env('CHATBOTSAFRICA_API_KEY', ''),
        'base_url' => env('CHATBOTSAFRICA_BASE_URL', 'https://api.chatbotsafrica.com/api/v1.0'),
    ],

];
