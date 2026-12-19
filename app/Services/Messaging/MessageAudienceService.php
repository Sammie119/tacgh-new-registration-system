<?php

namespace App\Services\Messaging;

use App\Helpers\Utils;
use App\Models\Admin\Dropdown;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Admin\PaymentService;
use App\Services\Admin\PaymentStatusFilter;
use Illuminate\Support\Collection;

/**
 * Who a custom message goes to, for the logged-in user's event:
 * registrants matching filters, hand-picked registrants, or batch leaders.
 * Turns them into one message per person per channel, with the text filled
 * in and anyone who can't be reached on that channel marked skipped.
 */
class MessageAudienceService
{
    public const TYPES = ['filters', 'picked', 'leaders'];

    public const FILTER_OPTIONS = [
        'confirmed' => ['' => 'Everyone', 'yes' => 'Confirmed', 'no' => 'Not confirmed yet'],
        'payment' => ['' => 'Any', 'unpaid' => 'Not paid', 'partial' => 'Part-paid', 'paid' => 'Paid in full', 'nofee' => 'No fee'],
        'registration' => ['' => 'Individuals and batch members', 'individual' => 'Individuals only', 'batch' => 'Batch members only'],
        'attendance_type' => ['' => 'Any', 'In-Person' => 'In-Person', 'Online' => 'Online'],
        'need_accommodation' => ['' => 'Any', 'yes' => 'Needs accommodation', 'no' => 'No accommodation'],
        'room' => ['' => 'Any', 'yes' => 'Room assigned', 'no' => 'Confirmed, no room yet'],
    ];

    /**
     * The people the audience covers, with their numbers and placeholder values.
     *
     * @return Collection<int, array{stage_id: ?int, batch_log_id: ?int, name: string, phone: ?string, whatsapp: ?string, values: array}>
     */
    public function people(int $eventId, array $audience): Collection
    {
        $event = get_event($eventId);

        return match ($audience['type'] ?? null) {
            'filters' => $this->registrants($eventId, $event, fn ($q) => $this->applyFilters($q, (array) ($audience['filters'] ?? []))),
            'picked' => $this->registrants($eventId, $event, fn ($q) => $q->whereIn('registrants_stage.id', array_map('intval', (array) ($audience['stage_ids'] ?? [])))),
            'leaders' => $this->leaders($eventId, $event, $audience['batch_ids'] ?? 'all'),
            default => collect(),
        };
    }

    /**
     * One row per person per channel: final text, number, and pending or
     * skipped (with why). The same text to the same number goes once.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function messages(int $eventId, array $audience, string $channel, string $body): Collection
    {
        $channels = $channel === 'both' ? ['sms', 'whatsapp'] : [$channel];
        $seen = [];
        $rows = collect();

        foreach ($this->people($eventId, $audience) as $person) {
            $text = MessageTemplate::render($body, $person['values']);

            foreach ($channels as $ch) {
                [$phone, $skip] = $ch === 'sms' ? $this->smsNumber($person['phone']) : $this->whatsappNumber($person['whatsapp'] ?: $person['phone']);

                if (! $skip && $text === '') {
                    $skip = 'Message is empty for this person';
                }
                if (! $skip) {
                    $key = $ch.'|'.$phone.'|'.$text;
                    if (isset($seen[$key])) {
                        continue; // e.g. a family sharing one phone: they get it once
                    }
                    $seen[$key] = true;
                }

                $rows->push([
                    'channel' => $ch,
                    'stage_id' => $person['stage_id'],
                    'batch_log_id' => $person['batch_log_id'],
                    'name' => $person['name'],
                    'phone' => $phone,
                    'message' => $text,
                    'status' => $skip ? 'skipped' : 'pending',
                    'note' => $skip,
                ]);
            }
        }

        return $rows;
    }

    /** Registrants of the event for the "Pick people" search. */
    public function search(int $eventId, ?string $term, int $limit = 30): Collection
    {
        $term = trim((string) $term);
        if (mb_strlen($term) < 2) {
            return collect();
        }

        $rows = $this->baseQuery($eventId)
            ->where(function ($q) use ($term) {
                $like = '%'.$term.'%';
                $q->where('registrants_stage.first_name', 'like', $like)
                    ->orWhere('registrants_stage.surname', 'like', $like)
                    ->orWhere('registrants_stage.other_names', 'like', $like)
                    ->orWhere('registrants_stage.phone_number', 'like', $like)
                    ->orWhere('registrants.registration_no', 'like', $like);
            })
            ->orderBy('registrants_stage.first_name')
            ->limit($limit)
            ->get();
        $titles = $this->titleNames($rows);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'name' => $this->fullName($r, $titles),
            'reg_no' => $r->registration_no,
            'phone' => $r->phone_number,
        ]);
    }

    private function baseQuery(int $eventId)
    {
        return RegistrantStage::query()
            ->where('registrants_stage.event_id', $eventId)
            ->leftJoin('registrants', function ($join) use ($eventId) {
                $join->on('registrants.stage_id', '=', 'registrants_stage.id')
                    ->whereIn('registrants.id', Registrant::primaryIdsFor($eventId))
                    ->whereNull('registrants.deleted_at');
            })
            ->leftJoinSub(PaymentStatusFilter::payTotals($eventId), 'pay', 'pay.reg_id', '=', 'registrants_stage.id')
            ->select('registrants_stage.*', 'registrants.id as registrant_record_id', 'registrants.registration_no', 'registrants.total_fee', 'registrants.room_no', 'pay.paid_total');
    }

    private function applyFilters($query, array $f): void
    {
        match ($f['confirmed'] ?? '') {
            'yes' => $query->whereNotNull('registrants.id'),
            'no' => $query->whereNull('registrants.id'),
            default => null,
        };
        if (! empty($f['payment']) && array_key_exists($f['payment'], self::FILTER_OPTIONS['payment'])) {
            PaymentStatusFilter::apply($query, $f['payment']);
        }
        match ($f['registration'] ?? '') {
            'individual' => $query->where('registrants_stage.batch_no', 0),
            'batch' => $query->where('registrants_stage.batch_no', '!=', 0),
            default => null,
        };
        if (! empty($f['gender'])) {
            $query->where('registrants_stage.gender', (int) $f['gender']);
        }
        if (in_array($f['attendance_type'] ?? '', ['In-Person', 'Online'], true)) {
            $query->where('registrants_stage.attendance_type', $f['attendance_type']);
        }
        match ($f['need_accommodation'] ?? '') {
            'yes' => $query->where('registrants_stage.need_accommodation', 1),
            'no' => $query->where('registrants_stage.need_accommodation', 0),
            default => null,
        };
        match ($f['room'] ?? '') {
            'yes' => $query->whereNotNull('registrants.room_no'),
            'no' => $query->whereNotNull('registrants.id')->whereNull('registrants.room_no'),
            default => null,
        };
    }

    private function registrants(int $eventId, $event, callable $narrow): Collection
    {
        $query = $this->baseQuery($eventId);
        $narrow($query);
        $rows = $query->orderBy('registrants_stage.id')->get();

        $titles = $this->titleNames($rows);
        $rooms = room_names($rows->pluck('room_no'));

        return $rows->map(function ($r) use ($titles, $rooms, $event) {
            $confirmed = $r->registrant_record_id !== null;
            $fee = (float) ($r->total_fee ?? 0);
            $paid = (float) ($r->paid_total ?? 0);

            return [
                'stage_id' => (int) $r->id,
                'batch_log_id' => null,
                'name' => $this->fullName($r, $titles),
                'phone' => $r->phone_number,
                'whatsapp' => $r->whatsapp_number,
                'values' => [
                    'name' => $this->fullName($r, $titles),
                    'first_name' => trim((string) $r->first_name),
                    'reg_no' => $r->registration_no,
                    'event' => $event?->name,
                    'fee' => $confirmed ? number_format($fee, 2) : null,
                    'paid' => $confirmed ? number_format($paid, 2) : null,
                    'balance' => $confirmed ? number_format(max($fee - $paid, 0), 2) : null,
                    'room' => $r->room_no ? ($rooms[$r->room_no] ?? null) : null,
                    // Batch members sign in with their batch's token, not their own.
                    'token' => (int) $r->batch_no === 0 ? $r->token : null,
                ],
            ];
        })->values();
    }

    private function leaders(int $eventId, $event, $batchIds): Collection
    {
        $query = BatchLog::where('event_id', $eventId)->orderBy('id');
        if ($batchIds !== 'all') {
            $query->whereIn('id', array_map('intval', (array) $batchIds));
        }
        $payments = new PaymentService;

        return $query->get()->map(fn (BatchLog $batch) => [
            'stage_id' => null,
            'batch_log_id' => (int) $batch->id,
            'name' => 'Batch '.$batch->batch_no.' leader',
            'phone' => $batch->phone_number,
            'whatsapp' => $batch->whatsapp_number,
            'values' => [
                'name' => 'Batch leader',
                'event' => $event?->name,
                'batch_no' => $batch->batch_no,
                'token' => $batch->token,
                'members' => $batch->memberStageIds()->count(),
                'balance' => number_format($payments->batchOutstandingBalance($batch->id), 2),
            ],
        ])->values();
    }

    /** [number, null] or [number|null, why it's skipped]. mNotify only reaches Ghana numbers. */
    private function smsNumber(?string $phone): array
    {
        $phone = Utils::normalizeGhanaPhone(trim((string) $phone));
        if ($phone === '') {
            return [null, 'No phone number'];
        }

        return preg_match(Utils::GHANA_PHONE_REGEX, $phone) ? [$phone, null] : [$phone, 'SMS only goes to Ghana numbers'];
    }

    /** WhatsApp needs the number with its country code (+233...). */
    private function whatsappNumber(?string $phone): array
    {
        $phone = preg_replace('/\s+/', '', Utils::normalizeGhanaPhone(trim((string) $phone)));
        if ($phone === '') {
            return [null, 'No WhatsApp or phone number'];
        }

        return preg_match('/^\+[0-9]{8,15}$/', $phone) ? [$phone, null] : [$phone, 'Number has no country code'];
    }

    private function titleNames(Collection $rows)
    {
        return Dropdown::whereIn('id', $rows->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');
    }

    private function fullName($r, $titles): string
    {
        return strtoupper(trim(preg_replace('/\s+/', ' ', title_names($r->title, $titles).' '.$r->first_name.' '.$r->other_names.' '.$r->surname)));
    }
}
