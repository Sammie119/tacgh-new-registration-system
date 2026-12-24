<?php

namespace App\Models;

use App\Models\Admin\OnlinePayment;
use Illuminate\Database\Eloquent\Model;

/** A payment an admin moved from one registrant to another (see the migration). */
class PaymentTransfer extends Model
{
    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2'];

    public function payment()
    {
        return $this->belongsTo(OnlinePayment::class, 'online_payment_id');
    }

    public function fromStage()
    {
        return $this->belongsTo(RegistrantStage::class, 'from_stage_id');
    }

    public function toStage()
    {
        return $this->belongsTo(RegistrantStage::class, 'to_stage_id');
    }

    public function transferredBy()
    {
        return $this->belongsTo(User::class, 'transferred_by');
    }
}
