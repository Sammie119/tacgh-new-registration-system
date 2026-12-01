<?php

namespace App\Models\Admin;

use App\Models\Registrant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OnlinePayment extends Model
{
    use HasFactory;

    protected $guarded = [];

    /**
     * payment_mode of the zero-amount row that records finance clearance
     * for a registrant who has not paid anything yet. Clearance lives on
     * online_payments rows (MAX(approved) per reg_id is what room
     * allocation reads), so an unpaid registrant needs a row to hold it.
     */
    public const CLEARANCE_MODE = 'Clearance';

    /** Real money movements only - leaves out clearance-only rows. */
    public function scopeActualPayments($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('payment_mode')->orWhere('payment_mode', '!=', self::CLEARANCE_MODE);
        });
    }

    public function registrant()
    {
        return $this->belongsTo(Registrant::class, 'reg_id', 'stage_id');
    }
}
