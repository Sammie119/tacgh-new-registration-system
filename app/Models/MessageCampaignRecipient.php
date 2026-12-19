<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One message of a campaign: one person (or batch leader) on one channel. */
class MessageCampaignRecipient extends Model
{
    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const STATUSES = [self::PENDING, self::SENDING, self::SENT, self::FAILED, self::SKIPPED];

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];

    public function campaign()
    {
        return $this->belongsTo(MessageCampaign::class, 'message_campaign_id');
    }
}
