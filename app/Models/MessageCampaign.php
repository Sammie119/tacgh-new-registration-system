<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A custom SMS / WhatsApp message sent to registrants from the Messages page. */
class MessageCampaign extends Model
{
    public const SENDING = 'sending';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const CHANNELS = ['sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'both' => 'SMS and WhatsApp'];

    protected $guarded = [];

    protected $casts = ['audience' => 'array'];

    public function recipients()
    {
        return $this->hasMany(MessageCampaignRecipient::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** status => count, every status present. */
    public function statusCounts(): array
    {
        $counts = $this->recipients()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        return collect(MessageCampaignRecipient::STATUSES)
            ->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all();
    }

    public function channelLabel(): string
    {
        return self::CHANNELS[$this->channel] ?? $this->channel;
    }
}
