<?php

namespace App\Services\Admin;

use App\Models\Admin\OnlinePayment;

/**
 * Payment status rules shared by Finances and Messages. The query must join
 * `registrants` and the payTotals() subquery as `pay`.
 */
class PaymentStatusFilter
{
    /** reg_id, paid_total, approved_max for the event's payments. */
    public static function payTotals($eventId)
    {
        return OnlinePayment::where('event_id', $eventId)
            ->selectRaw('reg_id, SUM(amount_paid) as paid_total, MAX(approved) as approved_max')
            ->groupBy('reg_id');
    }

    public static function apply($query, ?string $status): void
    {
        $paid = 'COALESCE(pay.paid_total, 0)';
        $fee = 'registrants.total_fee > 0';

        match ($status) {
            'unpaid' => $query->whereRaw("{$fee} AND {$paid} <= 0"),
            'partial' => $query->whereRaw("{$fee} AND {$paid} > 0 AND {$paid} < registrants.total_fee"),
            'paid' => $query->whereRaw("{$fee} AND {$paid} >= registrants.total_fee"),
            'approved' => $query->whereRaw("{$fee} AND COALESCE(pay.approved_max, 0) + 0 = 2 AND {$paid} < registrants.total_fee"),
            'nofee' => $query->whereRaw('registrants.total_fee <= 0'),
            default => null,
        };
    }
}
