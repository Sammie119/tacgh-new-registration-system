<?php

namespace App\Models;

use App\Models\Admin\OnlinePayment;
use Illuminate\Database\Eloquent\Model;

/** A Paystack checkout someone started - not a payment until Paystack confirms it. */
class PaymentAttempt extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const ABANDONED = 'abandoned';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const STATUSES = [
        self::PENDING => 'Pending',
        self::PAID => 'Paid',
        self::ABANDONED => 'Abandoned',
        self::FAILED => 'Failed',
        self::EXPIRED => 'Expired',
    ];

    protected $guarded = [];

    protected $casts = [
        'allocation' => 'array',
        'amount' => 'float',
        'paid_amount' => 'float',
        'paid_at' => 'datetime',
        'last_checked_at' => 'datetime',
    ];

    public function stage()
    {
        return $this->belongsTo(RegistrantStage::class, 'stage_id');
    }

    public function batchLog()
    {
        return $this->belongsTo(BatchLog::class, 'batch_log_id');
    }

    /** The payment rows this attempt became (one per batch member). */
    public function payments()
    {
        return $this->hasMany(OnlinePayment::class, 'paystack_reference', 'reference');
    }

    /** Paystack refused to start this checkout. */
    public static function markFailed(?string $reference, string $reason): void
    {
        if ($reference) {
            static::where('reference', $reference)->where('status', self::PENDING)
                ->update(['status' => self::FAILED, 'failure_reason' => mb_substr($reason, 0, 250)]);
        }
    }

    public function isBatch(): bool
    {
        return (bool) $this->batch_log_id;
    }
}
