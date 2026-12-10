<?php

namespace App\Services\Admin;

use App\Helpers\Utils;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use Illuminate\Support\Facades\DB;

/**
 * Manual room placement from a room's page: add, transfer and remove
 * roommates. Everything is checked against the active event, and the
 * person's record (registrants.room_no) is kept in step with their room
 * assignment (assigned_room_episodes).
 */
class AssignRoomEpisodeService
{
    public function addRoomMate(array $data)
    {
        $eventId = get_logged_in_user_event_id();
        [$registrant, $error] = $this->findRegistrant($data['registration_no'], $eventId);
        if ($error) {
            return back()->with('error', $error);
        }
        $regNo = $registrant->registration_no;

        if (event_registrant_age($registrant->stage_id) < 6) {
            return back()->with('error', "Registration No. $regNo is less than 6 years old!!!.");
        }

        $approved = OnlinePayment::where(['reg_id' => $registrant->stage_id, 'event_id' => $eventId])->max('approved');
        $totalPaid = OnlinePayment::where(['reg_id' => $registrant->stage_id, 'event_id' => $eventId])->sum('amount_paid');
        if (! Utils::isEligibleForRoomAllocation($registrant->total_fee, $totalPaid, $approved ?? 1)) {
            return back()->with('error', "Registration No. $regNo has not completed payment yet!!! See Finance Committee.");
        }

        if ($this->activeEpisode($registrant, $eventId)) {
            return back()->with('error', "Registration No. $regNo already assigned to another room!!!");
        }

        $result = DB::transaction(function () use ($data, $eventId, $registrant) {
            [$room, $error] = $this->lockRoomFor($data['room_id'], $eventId, $registrant);
            if ($error) {
                return $error;
            }

            // updateOrCreate, not firstOrCreate: there's no ACTIVE episode
            // for this person (checked above), so a row matching this room
            // must be a stale inactive one that needs reactivating.
            AssignedRoomEpisode::updateOrCreate([
                'room_id' => $room->id,
                'event_id' => $eventId,
                'registrant_id' => $registrant->id,
            ], [
                'checkin_date' => now()->toDateString(),
                'active_flag' => 1,
                'created_by' => get_logged_in_user_id(),
                'updated_by' => get_logged_in_user_id(),
            ]);
            $registrant->update(['room_no' => $room->id]);

            return null;
        });

        if ($result) {
            return back()->with('error', $result);
        }

        $this->log('Roommate added', $registrant, ['room_id' => (int) $data['room_id']]);

        return back()->with('success', "Registration No. $regNo assigned successfully!!!");
    }

    public function transferRoomMate(array $data)
    {
        $eventId = get_logged_in_user_event_id();
        [$registrant, $error] = $this->findRegistrant($data['registration_no'], $eventId);
        if ($error) {
            return back()->with('error', $error);
        }
        $regNo = $registrant->registration_no;

        $current = $this->activeEpisode($registrant, $eventId);
        if (! $current) {
            return back()->with('error', "Registration No. $regNo has not been assigned to room yet!!!");
        }
        if ((int) $current->room_id === (int) $data['room_id']) {
            return back()->with('error', "Registration No. $regNo is already in this room.");
        }
        $fromRoomId = (int) $current->room_id;

        $result = DB::transaction(function () use ($data, $eventId, $registrant, $current) {
            [$room, $error] = $this->lockRoomFor($data['room_id'], $eventId, $registrant);
            if ($error) {
                return $error;
            }

            $current->update(['room_id' => $room->id, 'updated_by' => get_logged_in_user_id()]);
            $registrant->update(['room_no' => $room->id]);

            return null;
        });

        if ($result) {
            return back()->with('error', $result);
        }

        $this->log('Roommate transferred', $registrant, ['from_room_id' => $fromRoomId, 'room_id' => (int) $data['room_id']]);

        return back()->with('success', "Registration No. $regNo has been transferred successfully!!!");
    }

    /** Remove a roommate (from the room page's delete button). Returns 1/0 for the AJAX caller. */
    public static function destroy($id)
    {
        $record = AssignedRoomEpisode::find($id);
        if (! $record) {
            return 0;
        }

        DB::transaction(function () use ($record) {
            $record->delete();

            // Keep the person's record in step: they no longer have this room.
            $registrant = Registrant::find($record->registrant_id);
            if ($registrant && (int) $registrant->room_no === (int) $record->room_id) {
                $registrant->update(['room_no' => null]);
            }

            (new self)->log('Roommate removed', $registrant ?? $record, ['room_id' => (int) $record->room_id]);
        });

        return 1;
    }

    /**
     * The one registration record in the active event with this number.
     * Numbers have been shared by two people in the past, so refuse rather
     * than guess which one is meant.
     *
     * @return array{0: ?Registrant, 1: ?string}
     */
    private function findRegistrant(string $registrationNo, $eventId): array
    {
        $matches = Registrant::where(['registration_no' => $registrationNo, 'event_id' => $eventId])->get();

        if ($matches->isEmpty()) {
            return [null, "Registration No. $registrationNo was not found for this event!!!"];
        }
        if ($matches->pluck('stage_id')->unique()->count() > 1) {
            return [null, "Registration No. $registrationNo is shared by more than one person. Ask a system administrator to fix it before assigning a room."];
        }

        // Same person with duplicate records: use the one that counts.
        return [Registrant::primaryFor($matches->first()->stage_id, $eventId), null];
    }

    /** The person's active room assignment, on any of their registration records. */
    private function activeEpisode(Registrant $registrant, $eventId): ?AssignedRoomEpisode
    {
        return AssignedRoomEpisode::where(['event_id' => $eventId, 'active_flag' => 1])
            ->whereIn('registrant_id', Registrant::where(['stage_id' => $registrant->stage_id, 'event_id' => $eventId])->select('id'))
            ->first();
    }

    /**
     * Lock the room and check it can take this person: it exists, belongs
     * to the event's venue, suits their gender and has a free bed. Must run
     * inside a transaction.
     *
     * @return array{0: ?AccommodationRoom, 1: ?string}
     */
    private function lockRoomFor($roomId, $eventId, Registrant $registrant): array
    {
        $room = AccommodationRoom::with('resident')->where('id', $roomId)->lockForUpdate()->first();
        if (! $room) {
            return [null, 'Room was not found!!!'];
        }

        $roomName = get_room_number($room->id) ?? "Room {$room->room_no}";
        $venueId = Event::find($eventId)?->venue_id;
        if ($venueId && (int) $room->resident?->venue_id !== (int) $venueId) {
            return [null, "$roomName is not at this event's venue."];
        }
        // Automatic allocation skips blocked rooms; by hand, only a Super
        // Admin or System Developer may put people in one.
        if (! $room->canBeOpenedBy(auth()->user())) {
            return [null, AccommodationRoom::BLOCKED_MESSAGE];
        }

        // Same mapping as RoomAllocationPipe: gender lookup 3 is Male.
        $personGender = (int) $registrant->stage?->gender === 3 ? 'M' : 'F';
        if (in_array($room->gender, ['M', 'F'], true) && $room->gender !== $personGender) {
            $forWho = $room->gender === 'M' ? 'men' : 'women';

            return [null, "$roomName is for $forWho only. Pick another room or change the room's gender on its page."];
        }

        // >= not ==: a room whose Beds were lowered below its occupants is full too.
        if (get_total_room_occupants($room->id, $eventId) >= (int) $room->total_occupants) {
            return [null, "$roomName is full!!!"];
        }

        return [$room, null];
    }

    private function log(string $what, $subject, array $properties): void
    {
        activity('rooms')
            ->causedBy(auth()->user())
            ->performedOn($subject)
            ->withProperties($properties + ['registration_no' => $subject->registration_no ?? null])
            ->log($what);
    }
}
