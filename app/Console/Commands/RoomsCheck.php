<?php

namespace App\Console\Commands;

use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Event;
use App\Models\Registrant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Health check for room allocation data. Always reports; with --fix it
 * makes only two safe repairs:
 *  - clear a room number left on a person's record when they have no
 *    active room assignment (left behind when a roommate was removed);
 *  - recount block and residence room totals.
 * It never moves anyone between rooms and never changes room genders.
 */
class RoomsCheck extends Command
{
    protected $signature = 'rooms:check
                            {--event= : Only this event id (room-number and gender checks)}
                            {--fix : Clear stale room numbers and recount room totals}';

    protected $description = 'Report room allocation problems; --fix clears stale room numbers and recounts room totals';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $eventIds = $this->option('event')
            ? [(int) $this->option('event')]
            : Registrant::query()->distinct()->pluck('event_id')->all();

        foreach ($eventIds as $eventId) {
            $eventName = Event::withTrashed()->find($eventId)?->name ?? "Event $eventId";
            $this->newLine();
            $this->info($eventName);

            // 1. Room on the record, but no active assignment.
            $activeByRegistrant = AssignedRoomEpisode::where(['event_id' => $eventId, 'active_flag' => 1])
                ->pluck('room_id', 'registrant_id');
            $stale = Registrant::where('event_id', $eventId)
                ->whereNotNull('room_no')->where('room_no', '!=', 0)
                ->get(['id', 'stage_id', 'registration_no', 'room_no'])
                ->reject(fn ($r) => $activeByRegistrant->has($r->id));

            $this->line("  Room on record but no room assignment: {$stale->count()}");
            if ($stale->isNotEmpty()) {
                $this->table(['Reg. no.', 'Name', 'Room on record'], $stale->take(50)->map(fn ($r) => [
                    $r->registration_no, event_registrant_name($r->stage_id), get_room_number($r->room_no) ?? "Room {$r->room_no}",
                ])->all());
                if ($stale->count() > 50) {
                    $this->line('  … and '.($stale->count() - 50).' more');
                }
            }

            if ($fix && $stale->isNotEmpty()) {
                DB::transaction(function () use ($stale) {
                    foreach ($stale as $record) {
                        $oldRoom = $record->room_no;
                        $record->update(['room_no' => null]);
                        activity('rooms')->performedOn($record)
                            ->withProperties(['registration_no' => $record->registration_no, 'cleared_room_id' => (int) $oldRoom])
                            ->log('Stale room number cleared (rooms:check --fix)');
                    }
                });
                $this->warn("  Fixed: cleared {$stale->count()} stale room numbers.");
            }

            // 2. People in a room tagged for the other gender (report only).
            $wrongGender = DB::table('assigned_room_episodes as a')
                ->join('registrants as r', 'r.id', '=', 'a.registrant_id')
                ->join('registrants_stage as s', 's.id', '=', 'r.stage_id')
                ->join('accommodation_rooms as rm', 'rm.id', '=', 'a.room_id')
                ->where(['a.event_id' => $eventId, 'a.active_flag' => 1])
                ->whereNull('a.deleted_at')
                ->whereIn('rm.gender', ['M', 'F'])
                ->whereRaw("rm.gender <> CASE WHEN s.gender = 3 THEN 'M' ELSE 'F' END")
                ->count();
            $this->line("  People in a room tagged for the other gender: {$wrongGender} (not changed; re-tag rooms on their page if they are mixed)");

            // 3. Over-full rooms (report only).
            $overFull = AccommodationRoom::query()
                ->whereRaw('total_occupants < (SELECT COUNT(*) FROM assigned_room_episodes a WHERE a.room_id = accommodation_rooms.id AND a.event_id = ? AND a.active_flag = 1 AND a.deleted_at IS NULL)', [$eventId])
                ->get(['id']);
            $this->line("  Over-full rooms: {$overFull->count()}".($overFull->isNotEmpty() ? ' ('.$overFull->map(fn ($r) => get_room_number($r->id))->implode('; ').')' : ''));
        }

        // 4. Room totals (venue-wide, not per event).
        $this->newLine();
        $this->info('Room totals');
        $wrongBlocks = AccommodationBlock::withCount('rooms')->get()->filter(fn ($b) => (int) $b->total_rooms !== (int) $b->rooms_count);
        $wrongResidences = Accommodation::withCount('rooms')->get()->filter(fn ($r) => (int) $r->total_rooms !== (int) $r->rooms_count);
        foreach ($wrongResidences as $r) {
            $this->line("  {$r->name}: shows {$r->total_rooms}, has {$r->rooms_count}");
        }
        foreach ($wrongBlocks as $b) {
            $this->line("  Block {$b->name}: shows {$b->total_rooms}, has {$b->rooms_count}");
        }
        $this->line("  Totals that don't match: {$wrongResidences->count()} residence(s), {$wrongBlocks->count()} block(s)");
        if ($fix) {
            $wrongResidences->each(fn ($r) => $r->update(['total_rooms' => $r->rooms_count]));
            $wrongBlocks->each(fn ($b) => $b->update(['total_rooms' => $b->rooms_count]));
            if ($wrongResidences->isNotEmpty() || $wrongBlocks->isNotEmpty()) {
                $this->warn('  Fixed: room totals recounted.');
            }
        }

        // 5. Rooms whose gender differs from their block's (report only).
        $mismatch = AccommodationRoom::query()
            ->join('accommodation_blocks', 'accommodation_blocks.id', '=', 'accommodation_rooms.block_id')
            ->whereColumn('accommodation_rooms.gender', '!=', 'accommodation_blocks.gender')
            ->count();
        $this->line("  Rooms tagged with a different gender from their block: {$mismatch} (not changed)");

        $this->newLine();
        $this->line($fix ? 'Done. Only stale room numbers and room totals were changed.' : 'Nothing was changed. Run with --fix to clear stale room numbers and recount room totals.');

        return self::SUCCESS;
    }
}
