<?php

namespace App\Pipelines\Registration;

use App\Http\Traits\SMSNotify;
use App\Jobs\SmsNotificationJob;
use App\Jobs\WhatsappNotificationJob;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Support\Facades\DB;

/**
 * Automatic room allocation, run after someone pays (or is cleared) and
 * from Batch Room Allocation.
 */
class RoomAllocationPipe
{
    use SMSNotify;

    /** Outcomes of autoRoomAllocation(). */
    public const PLACED = 'placed';

    public const ALREADY_PLACED = 'already_placed';

    public const NOT_NEEDED = 'not_needed';

    public const UNDER_6 = 'under_6';

    public const NO_ROOM = 'no_room';                 // no usable free bed for their gender

    public const ROOM_TYPE_FULL = 'room_type_full';   // paid for a room type whose rooms are full

    public const NOT_FOUND = 'not_found';

    /**
     * Try to place one person. Returns one of the outcome constants above.
     *
     * Rules:
     *  - only people who asked for accommodation, aged 6+ (younger children
     *    stay with a parent);
     *  - never a second bed: "already placed" means an active assignment on
     *    any of the person's registration records;
     *  - residence, block and room must suit their gender, the block must be
     *    Active and the room not Blocked;
     *  - if Special rooms are set up at the venue for the accommodation
     *    option they paid for, only those rooms are used - when they're
     *    full the person waits for staff rather than being downgraded.
     *    Options with no Special rooms set up use Regular rooms.
     *
     * The person's details are read from the database rather than from
     * $data['registrant'], which some callers fill from a form.
     */
    public function autoRoomAllocation(array $data): string
    {
        $record = $data['confirmed_registrant'] ?? null;
        $record = $record ? Registrant::find($record->id) : null;
        $stage = $record ? RegistrantStage::find($record->stage_id) : null;
        if (! $record || ! $stage) {
            return self::NOT_FOUND;
        }

        if ((int) $stage->need_accommodation !== 1) {
            return self::NOT_NEEDED;
        }
        if ((event_registrant_age($stage->id) ?? 0) < 6) {
            return self::UNDER_6;
        }

        $event = Event::select('id', 'venue_id')->find($record->event_id);
        if (! $event) {
            return self::NOT_FOUND;
        }

        if ($this->isPlaced($stage->id, $event->id)) {
            return self::ALREADY_PLACED;
        }

        $gender = (int) $stage->gender === 3 ? 'M' : 'F';
        $forGender = fn ($query, $column = 'gender') => $query->where(fn ($q) => $q->where($column, $gender)->orWhere($column, 'A'));

        $venueResidences = Accommodation::where('venue_id', $event->venue_id)->pluck('id');
        $residences = Accommodation::whereIn('id', $venueResidences)->where('active_flag', 1)
            ->where(fn ($q) => $forGender($q))->pluck('id');
        $blocks = AccommodationBlock::whereIn('residence_id', $residences)->where('status', 'Active')
            ->where(fn ($q) => $forGender($q))->pluck('id');

        $free = AccommodationRoom::whereIn('residence_id', $residences)
            ->whereIn('block_id', $blocks)
            ->where(fn ($q) => $forGender($q))
            ->where('assign', 1)
            ->whereRaw('total_occupants > (SELECT COUNT(id) FROM assigned_room_episodes WHERE room_id = accommodation_rooms.id AND event_id = ? AND active_flag = 1 AND deleted_at IS NULL)', [$event->id]);

        // Which room type did they pay for? Special rooms are matched to an
        // accommodation option by name (lookup category 9).
        $option = EventFees::find($record->accommodation_type)?->description ?? '';
        $specialAccId = $option !== '' ? Dropdown::where(['lookup_code_id' => 9, 'full_name' => $option])->value('id') : null;
        $hasSpecialRooms = $specialAccId && AccommodationRoom::whereIn('residence_id', $venueResidences)
            ->where(['type' => 'Special', 'special_acc' => $specialAccId])->exists();

        $candidates = $hasSpecialRooms
            ? $free->where(['type' => 'Special', 'special_acc' => $specialAccId])
            : $free->where('type', 'Regular');
        $candidates = $candidates->orderBy('id')->get();

        foreach ($candidates as $candidate) {
            // Re-check under a lock so two people placed at the same moment
            // can't both take the last bed.
            $outcome = DB::transaction(function () use ($candidate, $event, $record, $stage) {
                $room = AccommodationRoom::where('id', $candidate->id)->lockForUpdate()->first();
                if (! $room || get_total_room_occupants($room->id, $event->id) >= $room->total_occupants) {
                    return 'unavailable';
                }
                if ($this->isPlaced($stage->id, $event->id)) {
                    return self::ALREADY_PLACED;
                }

                // updateOrCreate: a matching inactive row from an earlier
                // placement is reactivated rather than duplicated.
                // registrant_id is the Registrant primary key.
                AssignedRoomEpisode::updateOrCreate([
                    'room_id' => $room->id,
                    'event_id' => $event->id,
                    'registrant_id' => $record->id,
                ], [
                    'checkin_date' => now()->toDateString(),
                    'active_flag' => 1,
                    'created_by' => $stage->id,
                    'updated_by' => $stage->id,
                ]);
                $record->update(['room_no' => $room->id]);

                return self::PLACED;
            });

            if ($outcome === self::ALREADY_PLACED) {
                return $outcome;
            }

            if ($outcome === self::PLACED) {
                $this->notify($stage, $candidate->id);

                return self::PLACED;
            }
        }

        return $hasSpecialRooms ? self::ROOM_TYPE_FULL : self::NO_ROOM;
    }

    /** Active room on any of the person's registration records for the event. */
    private function isPlaced(int $stageId, int $eventId): bool
    {
        return AssignedRoomEpisode::where(['event_id' => $eventId, 'active_flag' => 1])
            ->whereIn('registrant_id', Registrant::where(['stage_id' => $stageId, 'event_id' => $eventId])->select('id'))
            ->exists();
    }

    private function notify(RegistrantStage $stage, int $roomId): void
    {
        $msg = event_registrant_name($stage->id).' , you have been assigned to room '.get_room_number($roomId)
            ."\nLog in to view and print your registration slip: ".route('registrant_login');

        WhatsappNotificationJob::dispatch($stage->whatsapp_number, $msg, $stage->id);

        if ((int) $stage->residence_country_id === 64) {
            SmsNotificationJob::dispatch($stage->phone_number, $msg, $stage->id);
        }
    }
}
