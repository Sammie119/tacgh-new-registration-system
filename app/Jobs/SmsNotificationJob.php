<?php

namespace App\Jobs;

use App\Http\Traits\SMSNotify;
use App\Models\NotificationLog;
use App\Models\RegistrantStage;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SmsNotificationJob
{
    use Dispatchable, Queueable, SerializesModels;
    use SMSNotify;

    private string $to;

    private string $msg;

    private ?int $registrantId;

    private ?int $eventId;

    private ?string $error = null;

    /** $eventId: for messages with no registrant (e.g. to a batch leader), so they still show under the event's Notification Delivery. */
    public function __construct($to, $msg, ?int $registrantId = null, ?int $eventId = null)
    {
        $this->to = $to;
        $this->msg = $msg;
        $this->registrantId = $registrantId;
        $this->eventId = $eventId;
    }

    /**
     * Execute the job. Returns whether mNotify accepted the message.
     */
    public function handle(): bool
    {
        $result = $this->sendSms($this->to, $this->msg);
        // On a connection error sendSms() returns a JSON string, not an array.
        $decoded = is_array($result) ? $result : json_decode((string) $result, true);
        $success = is_array($decoded) && (string) ($decoded['code'] ?? '') === '2000';
        if (! $success) {
            $reason = is_array($decoded) ? ($decoded['error'] ?? $decoded['message'] ?? null) : null;
            $this->error = is_string($reason) && $reason !== '' ? $reason : 'No reason given';
        }

        NotificationLog::create([
            'channel' => 'sms',
            'recipient' => $this->to,
            'message' => $this->msg,
            'success' => $success,
            'response' => is_array($result) ? json_encode($result) : (string) $result,
            'registrant_id' => $this->registrantId,
            'event_id' => $this->eventId ?? ($this->registrantId ? RegistrantStage::find($this->registrantId)?->event_id : null),
        ]);

        return $success;
    }

    /** Why mNotify didn't send it, after handle() returned false. */
    public function error(): ?string
    {
        return $this->error;
    }
}
