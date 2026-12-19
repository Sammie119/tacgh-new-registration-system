<?php

namespace App\Jobs;

use App\Http\Traits\SMSNotify;
use App\Models\NotificationLog;
use App\Models\RegistrantStage;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhatsappNotificationJob
{
    use Dispatchable, Queueable, SerializesModels;
    use SMSNotify;

    /**
     * Create a new job instance.
     */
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
     * Execute the job. Returns whether waapi accepted the message.
     */
    public function handle(): bool
    {
        $response = $this->sendWhatsApp($this->to, $this->msg);
        $decoded = json_decode($response, true);
        $success = is_array($decoded) && ($decoded['status'] ?? null) === 'success';
        if (! $success) {
            $reason = is_array($decoded) ? ($decoded['message'] ?? $decoded['error'] ?? null) : $response;
            $this->error = is_string($reason) && $reason !== '' ? $reason : 'No reason given';
        }

        NotificationLog::create([
            'channel' => 'whatsapp',
            'recipient' => $this->to,
            'message' => $this->msg,
            'success' => $success,
            'response' => $response,
            'registrant_id' => $this->registrantId,
            'event_id' => $this->eventId ?? ($this->registrantId ? RegistrantStage::find($this->registrantId)?->event_id : null),
        ]);

        return $success;
    }

    /** Why waapi didn't send it, after handle() returned false. */
    public function error(): ?string
    {
        return $this->error;
    }
}
