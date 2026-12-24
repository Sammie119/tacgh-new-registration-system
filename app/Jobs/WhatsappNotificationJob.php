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
     * Execute the job. Returns whether ChatbotsAfrica accepted the message.
     */
    public function handle(): bool
    {
        $result = $this->sendWhatsApp($this->to, $this->msg);
        $success = (bool) ($result['ok'] ?? false);
        if (! $success) {
            $this->error = $result['error'] ?? 'No reason given';
        }

        NotificationLog::create([
            'channel' => 'whatsapp',
            'recipient' => $this->to,
            'message' => $this->msg,
            'success' => $success,
            'response' => ($result['raw'] ?? '') !== '' ? $result['raw'] : ($result['error'] ?? null),
            'registrant_id' => $this->registrantId,
            'event_id' => $this->eventId ?? ($this->registrantId ? RegistrantStage::find($this->registrantId)?->event_id : null),
        ]);

        return $success;
    }

    /** Why ChatbotsAfrica didn't send it, after handle() returned false. */
    public function error(): ?string
    {
        return $this->error;
    }
}
