<?php

namespace App\Services\Admin;

use App\Exports\RowsExport;
use App\Helpers\Utils;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\Admin\EventVenue;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Pipelines\Registration\RoomAllocationPipe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class AccommodationService
{
    public function accommodations($id)
    {
        $data['venue'] = EventVenue::find($id);
        abort_if(! $data['venue'], 404, 'Venue not found.');
        $data['accommodations'] = Accommodation::where('venue_id', $id)->orderByDesc('id')->get();

        return view('admin.accommodation.resident.index', $data);
    }

    public function accommodationStore(array $data)
    {
        if (empty($data['accommodation'][1])) {
            return redirect(route('venues', absolute: false))->with('error', 'List of Resident is Empty!!!');
        }

        $results = 0;
        foreach ($data['accommodation'] as $value) {
            if (empty($value['id'])) {
                $results = Accommodation::updateOrCreate([
                    'venue_id' => $data['accommodation_id'],
                    'name' => trim($value['name']),
                    'total_blocks' => trim($value['total_blocks']),
                    'gender' => trim($value['gender']),
                ],
                    [
                        'status' => trim($value['status']),
                        //                        'active_flag' => isset($value['active_flag']) ? 1 : 0,
                        'created_by' => get_logged_in_user_id(),
                        'updated_by' => get_logged_in_user_id(),
                    ]);
            } else {
                $residence = Accommodation::find($value['id']);
                if (! $residence) {
                    continue;
                }

                $results = $residence->update([
                    'venue_id' => $data['accommodation_id'],
                    'name' => trim($value['name']),
                    'total_blocks' => trim($value['total_blocks']),
                    'gender' => trim($value['gender']),
                    'status' => trim($value['status']),
                    //                    'active_flag' => isset($value['active_flag']) ? 1 : 0,
                    'updated_by' => get_logged_in_user_id(),
                ]);
            }
        }

        if ($results) {
            return redirect(route('venues', absolute: false))->with('success', 'Residents Created Successfully!!!');
        }

        return redirect(route('venues', absolute: false))->with('error', 'Residents Creation Unsuccessful!!!');
    }

    public function accommodationUpdate(array $data)
    {
        $residence = Accommodation::find($data['id']);
        if (! $residence) {
            return back()->with('error', 'Residence was not found!!!');
        }

        $results = $residence->update([
            'name' => trim($data['name']),
            'total_blocks' => trim($data['total_blocks']),
            'gender' => trim($data['gender']),
            'status' => isset($data['status']) ? 'Active' : 'Blocked',
            'active_flag' => isset($data['active_flag']) ? 1 : 0,
            'updated_by' => get_logged_in_user_id(),
        ]);

        if ($results) {
            return back()->with('success', 'Residents Updated Successfully!!!');
        }

        return back()->with('error', 'Residents Update Unsuccessful!!!');
    }

    public static function accommodationDelete($id)
    {
        $record = Accommodation::find($id);
        if ($record) {
            $record->delete();

            return 1;
        }

        return 0;
    }

    public function blockStore(array $data)
    {
        if (empty($data['blocks'][1])) {
            return back()->with('error', 'List of Block is Empty!!!');
        }

        $results = 0;
        foreach ($data['blocks'] as $value) {
            if (empty($value['id'])) {
                $results = AccommodationBlock::updateOrCreate([
                    'residence_id' => $data['resident_id'],
                    'name' => trim($value['name']),
                ],
                    [
                        'total_rooms' => $value['total_rooms'],
                        'total_floors' => trim($value['total_floors']),
                        'gender' => trim($value['gender']),
                        'status' => trim($value['status']),
                        'active_flag' => 1,
                        'created_by' => get_logged_in_user_id(),
                        'updated_by' => get_logged_in_user_id(),
                    ]);
            } else {
                $block = AccommodationBlock::find($value['id']);
                if (! $block) {
                    continue;
                }

                $results = $block->update([
                    'residence_id' => $data['resident_id'],
                    'name' => trim($value['name']),
                    'total_rooms' => trim($value['total_rooms']),
                    'total_floors' => trim($value['total_floors']),
                    'gender' => trim($value['gender']),
                    'status' => trim($value['status']),
                    'active_flag' => 1,
                    'updated_by' => get_logged_in_user_id(),
                ]);
            }
        }

        //        Accommodation::find($data['resident_id'])->update(['total_rooms' => $total_rooms]);

        if ($results) {
            return back()->with('success', 'Blocks Created Successfully!!!');
        }

        return back()->with('error', 'Blocks Creation Unsuccessful!!!');
    }

    public function generateRoomsStore(array $data)
    {
        if (empty($data['rooms'][1])) {
            return back()->with('error', 'List of Room is Empty!!!');
        }

        $block = AccommodationBlock::find($data['block_id']);
        $residence = Accommodation::find($data['residence_id']);

        foreach ($data['rooms'] as $value) {
            for ($i = $value['room_no_from']; $i <= $value['room_no_to']; $i++) {
                AccommodationRoom::create([
                    'room_no' => $i,
                    'floor_no' => $value['floor_no'],
                    'block_id' => $data['block_id'],
                    'residence_id' => $data['residence_id'],
                    'total_occupants' => $value['beds_per_room'],
                    'floor_name' => 'NULL',
                    'prefix' => $value['prefix'],
                    'suffix' => $value['suffix'],
                    'assign' => 1,
                    'gender' => $block->gender,
                    'created_by' => get_logged_in_user_id(),
                    'updated_by' => get_logged_in_user_id(),
                ]);
            }
        }

        // Count, don't add: adding the block's running total to the
        // residence counted the block's existing rooms again every time.
        $block->update(['total_rooms' => AccommodationRoom::where('block_id', $block->id)->count()]);
        $residence->update(['total_rooms' => AccommodationRoom::where('residence_id', $residence->id)->count()]);

        return back()->with('success', 'Blocks Created Successfully!!!');
    }

    public function accommodationRoomShow($id)
    {
        $data['room'] = AccommodationRoom::find($id);
        abort_if(! $data['room'], 404, 'Room not found.');

        $eventId = get_logged_in_user_event_id();
        $data['venue_id'] = Accommodation::find($data['room']->residence_id)?->venue_id;

        // Everything below is loaded in a fixed number of queries - the page
        // used to look up each participant's name one by one (thousands of
        // queries for a large event).
        $data['roommates'] = AssignedRoomEpisode::where(['room_id' => $data['room']->id, 'event_id' => $eventId, 'active_flag' => 1])
            ->with('registrant.stage')
            ->orderBy('id')
            ->get();

        $records = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))
            ->whereHas('stage')
            ->with('stage:id,title,first_name,other_names,surname')
            ->get(['id', 'stage_id', 'registration_no']);
        $titles = Dropdown::whereIn('id', $records->pluck('stage.title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');
        $placed = AssignedRoomEpisode::where(['event_id' => $eventId, 'active_flag' => 1])->pluck('room_id', 'registrant_id');

        $option = fn ($record) => [
            'registration_no' => $record->registration_no,
            'name' => strtoupper(trim(preg_replace('/\s+/', ' ', title_names($record->stage->title, $titles).' '.$record->stage->first_name.' '.$record->stage->other_names.' '.$record->stage->surname))),
        ];
        // Add: people without a room. Transfer: people in some other room.
        $data['add_options'] = $records->filter(fn ($r) => ! $placed->has($r->id))->map($option)->values();
        $data['transfer_options'] = $records->filter(fn ($r) => $placed->has($r->id) && (int) $placed[$r->id] !== (int) $data['room']->id)->map($option)->values();
        $data['title_names'] = $titles;

        return view('admin.accommodation.room.room', $data);
    }

    public function accommodationRoomUpdate(array $data)
    {
        $room = AccommodationRoom::find($data['id']);
        if (! $room) {
            return back()->with('error', 'Room was not found!!!');
        }

        $occupants = get_total_room_occupants($room->id, get_logged_in_user_event_id());
        if ((int) $data['total_occupants'] < $occupants) {
            return back()->withInput()->with('error', "This room has {$occupants} people in it. Move some out before setting Beds below {$occupants}.");
        }

        $room->update([
            'name' => $data['name'],
            'prefix' => $data['prefix'],
            'suffix' => $data['suffix'],
            'gender' => $data['gender'],
            'assign' => $data['assign'],
            'type' => $data['type'],
            'total_occupants' => $data['total_occupants'],
            'special_acc' => ($data['type'] ?? null) === 'Special' ? ($data['special_acc'] ?? 0) : 0,
            'updated_by' => get_logged_in_user_id(),
        ]);

        return back()->with('success', 'Room Updated Successfully!!!');
    }

    public function allocateRoomsSingle($id)
    {
        $data['accommodations'] = Accommodation::where('venue_id', $id)->orderByDesc('id')->get();
        $data['venue'] = EventVenue::find($id);

        return view('admin.accommodation.allocation_room', $data);
    }

    public function occupancyReport($venueId, $eventId)
    {
        return view('admin.accommodation.occupancy_report', $this->occupancyData($venueId, $eventId));
    }

    /** "Export to Excel" on the Occupancy report - one row per block plus residence totals. */
    public function exportOccupancy($venueId, $eventId)
    {
        $data = $this->occupancyData($venueId, $eventId);
        $percent = fn ($occupied, $capacity) => $capacity > 0 ? round($occupied / $capacity * 100) : 0;

        $rows = [];
        foreach ($data['residences'] as $residence) {
            foreach ($residence->blocks as $block) {
                $rows[] = [$residence->name, $block->name, $block->capacity, $block->occupied, $block->vacant, $percent($block->occupied, $block->capacity)];
            }
            $rows[] = [$residence->name, 'TOTAL', $residence->capacity, $residence->occupied, $residence->vacant, $percent($residence->occupied, $residence->capacity)];
        }
        $rows[] = ['ALL RESIDENCES', '', $data['overall']->capacity, $data['overall']->occupied, $data['overall']->vacant, $percent($data['overall']->occupied, $data['overall']->capacity)];

        return Excel::download(
            new RowsExport(['Residence', 'Block', 'Capacity', 'Occupied', 'Vacant', '% Full'], $rows),
            'occupancy-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    private function occupancyData($venueId, $eventId): array
    {
        $residences = Accommodation::where('venue_id', $venueId)->orderBy('name')->get(['id', 'name']);

        $blocks = AccommodationBlock::whereIn('residence_id', $residences->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'name', 'residence_id']);

        $blockIds = $blocks->pluck('id');

        $capacityByBlock = AccommodationRoom::whereIn('block_id', $blockIds)
            ->selectRaw('block_id, SUM(total_occupants) as capacity')
            ->groupBy('block_id')
            ->get()
            ->pluck('capacity', 'block_id');

        $roomIdsByBlock = AccommodationRoom::whereIn('block_id', $blockIds)
            ->get(['id', 'block_id'])
            ->groupBy('block_id')
            ->map(fn ($rooms) => $rooms->pluck('id'));

        $occupiedByRoom = AssignedRoomEpisode::where('event_id', $eventId)
            ->where('active_flag', 1)
            ->whereIn('room_id', $roomIdsByBlock->flatten())
            ->selectRaw('room_id, COUNT(*) as occupied')
            ->groupBy('room_id')
            ->get()
            ->pluck('occupied', 'room_id');

        $data['residences'] = $residences->map(function ($residence) use ($blocks, $capacityByBlock, $roomIdsByBlock, $occupiedByRoom) {
            $residence->blocks = $blocks->where('residence_id', $residence->id)->map(function ($block) use ($capacityByBlock, $roomIdsByBlock, $occupiedByRoom) {
                $capacity = (int) ($capacityByBlock[$block->id] ?? 0);
                $occupied = ($roomIdsByBlock[$block->id] ?? collect())
                    ->sum(fn ($roomId) => $occupiedByRoom[$roomId] ?? 0);

                $block->capacity = $capacity;
                $block->occupied = $occupied;
                $block->vacant = max($capacity - $occupied, 0);

                return $block;
            });

            $residence->capacity = $residence->blocks->sum('capacity');
            $residence->occupied = $residence->blocks->sum('occupied');
            $residence->vacant = $residence->blocks->sum('vacant');

            return $residence;
        });

        $data['overall'] = (object) [
            'capacity' => $data['residences']->sum('capacity'),
            'occupied' => $data['residences']->sum('occupied'),
            'vacant' => $data['residences']->sum('vacant'),
        ];
        $data['event'] = Event::find($eventId);
        $data['venue'] = EventVenue::find($venueId);

        return $data;
    }

    /** Member statuses on Batch Room Allocation, in the order they're decided. */
    public const BATCH_STATUSES = [
        'unconfirmed' => 'Not confirmed',
        'placed' => 'Placed',
        'no_room_needed' => 'No room needed',
        'awaiting_payment' => 'Awaiting payment',
        'under_6' => 'Under 6 (with parent)',
        'no_age' => 'Age unknown',
        'eligible' => 'Eligible now',
    ];

    /** $search: part of a batch number, coordinator email or phone (0XX… or +233… both match). */
    public function batchRoomAllocationIndex($eventId, ?string $search = null)
    {
        $data['search'] = $search = trim((string) $search);
        $data['batches'] = BatchLog::where('event_id', $eventId)
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $phone = '%'.ltrim(Utils::normalizeGhanaPhone($search), '+').'%';
                $q->where(fn ($q) => $q->where('batch_no', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone_number', 'like', $like)
                    ->orWhere('phone_number', 'like', $phone));
            })
            ->orderByDesc('id')
            ->paginate(50)->withQueryString();

        // Everything for the visible batches in a fixed number of queries.
        // Members registered in each batch plus the already-registered
        // people it includes (BatchLog::memberStageIds()).
        $memberIds = BatchLog::memberStageIdsFor($data['batches']->getCollection(), $eventId);
        $stages = RegistrantStage::whereIn('id', $memberIds->flatten()->unique())
            ->where('need_accommodation', 1)
            ->get(['id', 'batch_no', 'gender', 'need_accommodation']);

        $members = $this->batchMembers($stages, $eventId)->keyBy(fn ($m) => (int) $m->stage->id);
        $data['status_counts'] = $memberIds->map(fn ($ids) => $members->only($ids->all())->countBy('status'))
            ->filter(fn ($counts) => $counts->isNotEmpty());

        return view('admin.accommodation.batch_room_allocation', $data);
    }

    public function assignRoomsForBatch($batchNo, $eventId)
    {
        $batchLog = BatchLog::where(['batch_no' => $batchNo, 'event_id' => $eventId])->first();
        if (! $batchLog) {
            return back()->with('error', 'Batch was not found for this event!!!');
        }

        // Only which batch to process comes from the client - every
        // member's eligibility is re-derived here.
        // Including the already-registered people the batch includes.
        $stages = $batchLog->memberStages()->filter(fn ($s) => (int) $s->need_accommodation === 1)->values();
        $members = $this->batchMembers($stages, $eventId);

        $placed = 0;
        $notPlaced = collect();   // gender => count (no usable bed)
        $waitingForType = collect(); // accommodation option => count (its rooms are full)
        foreach ($members->where('status', 'eligible') as $member) {
            $outcome = (new RoomAllocationPipe)->autoRoomAllocation([
                'registrant' => $member->stage,
                'confirmed_registrant' => $member->record,
            ]);

            if ($outcome === RoomAllocationPipe::PLACED || $outcome === RoomAllocationPipe::ALREADY_PLACED) {
                $placed += $outcome === RoomAllocationPipe::PLACED ? 1 : 0;
            } elseif ($outcome === RoomAllocationPipe::ROOM_TYPE_FULL) {
                $option = EventFees::find($member->record->accommodation_type)?->description ?? 'their room type';
                $waitingForType[$option] = ($waitingForType[$option] ?? 0) + 1;
            } else {
                $notPlaced[$member->gender] = ($notPlaced[$member->gender] ?? 0) + 1;
            }
        }

        $counts = $members->countBy('status');
        $lines = [];
        if ($placed) {
            $lines[] = "Placed {$placed} ".Str::plural('person', $placed).'.';
        }
        foreach ($notPlaced as $gender => $count) {
            $who = $gender === 'M' ? ($count === 1 ? 'man' : 'men') : ($count === 1 ? 'woman' : 'women');
            $lines[] = "{$count} {$who} not placed: no free bed that automatic allocation can use for ".($gender === 'M' ? 'men' : 'women')
                .'. Check the residence/block/room gender and blocks set to "Blocked", or place them by hand.';
        }
        foreach ($waitingForType as $option => $count) {
            $lines[] = "{$count} waiting for a \"{$option}\" room: those rooms are full. Free one up or place them by hand.";
        }
        foreach (['under_6' => 'under 6, staying with a parent (place by hand if needed)', 'no_age' => 'with no age on record (check date of birth and fees), not placed automatically', 'awaiting_payment' => 'awaiting payment or finance clearance', 'unconfirmed' => 'not yet confirmed'] as $status => $text) {
            if ($counts[$status] ?? 0) {
                $lines[] = "{$counts[$status]} {$text}.";
            }
        }
        if (! $lines) {
            $lines[] = 'Everyone in this batch who needs a room already has one.';
        }

        return back()->with($notPlaced->isNotEmpty() || $waitingForType->isNotEmpty() ? 'error' : 'success', implode(' ', $lines));
    }

    /**
     * Each member's room-allocation status, using the same rules as
     * automatic allocation (RoomAllocationPipe) so the page never counts
     * someone as "eligible" who can't actually be placed:
     *  - judged from actual room assignments, not registrants.room_no
     *    (which can be left behind);
     *  - paid in full or cleared by finance (Utils::isEligibleForRoomAllocation);
     *  - 6 or older (younger children stay with a parent).
     */
    public function batchMembers($stages, $eventId)
    {
        $stageIds = $stages->pluck('id');
        $records = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))
            ->whereIn('stage_id', $stageIds)
            ->get()->keyBy('stage_id');
        // Placed = an active room on ANY of the person's records (some people
        // have duplicate records), keyed by person.
        $roomByStage = AssignedRoomEpisode::where(['assigned_room_episodes.event_id' => $eventId, 'active_flag' => 1])
            ->join('registrants', 'registrants.id', '=', 'assigned_room_episodes.registrant_id')
            ->whereIn('registrants.stage_id', $stageIds)
            ->pluck('assigned_room_episodes.room_id', 'registrants.stage_id');
        $paid = OnlinePayment::whereIn('reg_id', $stageIds)
            ->selectRaw('reg_id, SUM(amount_paid) as paid, MAX(approved) as approved')
            ->groupBy('reg_id')->get()->keyBy('reg_id');
        $ages = DB::table('vw_registration')->whereIn('stage_id', $stageIds)->pluck('age', 'stage_id');

        return $stages->map(function ($stage) use ($records, $roomByStage, $paid, $ages) {
            $record = $records->get($stage->id);
            $roomId = $record ? ($roomByStage[$stage->id] ?? null) : null;
            $amountPaid = (float) ($paid[$stage->id]->paid ?? 0);
            $approved = (int) ($paid[$stage->id]->approved ?? 1);
            $age = $ages[$stage->id] ?? null;
            $paidUp = $record && Utils::isEligibleForRoomAllocation($record->total_fee, $amountPaid, $approved);

            // Age before payment: children under 6 are never placed
            // automatically (they stay with a parent), so that's their room
            // status whatever they've paid - the Payment column still shows it.
            $status = match (true) {
                ! $record => 'unconfirmed',
                (bool) $roomId => 'placed',
                (int) ($stage->need_accommodation ?? 1) !== 1 => 'no_room_needed',
                $age === null => 'no_age',
                (int) $age < 6 => 'under_6',
                ! $paidUp => 'awaiting_payment',
                default => 'eligible',
            };
            $fee = (float) ($record->total_fee ?? 0);

            return (object) [
                'stage' => $stage,
                'record' => $record,
                'room_id' => $roomId,
                'gender' => (int) $stage->gender === 3 ? 'M' : 'F',
                'age' => $age,
                'fully_paid' => $record && $fee > 0 && $amountPaid >= $fee,
                'cleared' => $approved === 2,
                'fee' => $fee,
                'paid' => $amountPaid,
                'balance' => max($fee - $amountPaid, 0),
                'status' => $status,
            ];
        });
    }
}
