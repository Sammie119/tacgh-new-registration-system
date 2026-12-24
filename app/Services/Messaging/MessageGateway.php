<?php

namespace App\Services\Messaging;

use App\Jobs\SmsNotificationJob;
use App\Jobs\WhatsappNotificationJob;
use Illuminate\Support\Facades\Log;

/**
 * Sends one message through the existing notification jobs (mNotify SMS,
 * ChatbotsAfrica WhatsApp), so it is also logged under Notification Delivery.
 * Its own class so tests can replace it.
 */
class MessageGateway
{
    /** @return array{ok: bool, note: ?string} */
    public function send(string $channel, string $to, string $text, ?int $stageId, ?int $eventId): array
    {
        $service = $channel === 'sms' ? 'SMS' : 'WhatsApp';

        try {
            $job = $channel === 'sms'
                ? new SmsNotificationJob($to, $text, $stageId, $eventId)
                : new WhatsappNotificationJob($to, $text, $stageId, $eventId);
            $ok = $job->handle();
        } catch (\Throwable $e) {
            Log::warning('Custom message could not be sent', ['channel' => $channel, 'error' => $e->getMessage()]);

            return ['ok' => false, 'note' => 'Could not reach the '.($channel === 'sms' ? 'SMS' : 'WhatsApp').' service'];
        }

        // The provider's own reason, e.g. "this api key cannot be used from your ip address ...".
        return ['ok' => $ok, 'note' => $ok ? null : mb_substr($service.' service: '.($job->error() ?? 'rejected'), 0, 250)];
    }
}
