<?php

namespace App\Console\Commands;

use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Services\Registrant\DuplicateRegistrantChecker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only report of registration records that need tidying up:
 *  1. people with more than one registration record in an event, and
 *  2. registration numbers that more than one record is using.
 * Nothing is changed; the CSV is for deciding what to remove.
 */
class DuplicateRegistrationsReport extends Command
{
    protected $signature = 'registrants:duplicates
                            {--event= : Only this event id}
                            {--csv : Also write the report to storage/app/reports/}';

    protected $description = 'List people with duplicate registration records and repeated registration numbers (read-only)';

    public function handle(): int
    {
        $eventIds = $this->option('event')
            ? [(int) $this->option('event')]
            : Registrant::withTrashed()->distinct()->pluck('event_id')->all();

        $csv = [['Section', 'Event', 'Person (stage id)', 'Name', 'Record id', 'Registration no.', 'Status', 'Fee', 'Room', 'Checked in', 'Created', 'Payments for this person', 'Suggestion']];

        foreach ($eventIds as $eventId) {
            $eventName = Event::withTrashed()->find($eventId)?->name ?? "Event $eventId";

            // ---- 1. People with more than one live registration record ----
            $stageIds = Registrant::where('event_id', $eventId)
                ->groupBy('stage_id')->havingRaw('COUNT(*) > 1')->pluck('stage_id');

            $this->newLine();
            $this->info("$eventName: {$stageIds->count()} people with more than one registration record");

            $rows = [];
            foreach ($stageIds as $stageId) {
                $records = Registrant::where(['event_id' => $eventId, 'stage_id' => $stageId])->orderBy('id')->get();
                $paid = (float) OnlinePayment::where('reg_id', $stageId)->actualPayments()->sum('amount_paid');
                $name = event_registrant_name($stageId) ?? '(person removed)';
                $primary = $records->first();
                // The earliest record is the one the app uses. If a later one
                // holds a room or check-in the earliest lacks, look closer.
                $laterHasMore = $records->skip(1)->contains(fn ($r) => ($r->room_no && ! $primary->room_no) || ($r->check_in && ! $primary->check_in));

                foreach ($records as $i => $record) {
                    $suggestion = $i === 0
                        ? ($laterHasMore ? 'Review: a later record has the room/check-in' : 'Keep (record the app uses)')
                        : ($laterHasMore ? 'Review before removing' : 'Can be removed');
                    $row = [
                        $stageId, $name, $record->id, $record->registration_no,
                        number_format((float) $record->total_fee, 2),
                        $record->room_no ? (get_room_number($record->room_no) ?? "Room {$record->room_no}") : '',
                        $record->check_in ?? '', (string) $record->created_at,
                        $i === 0 ? number_format($paid, 2) : '', $suggestion,
                    ];
                    $rows[] = $row;
                    $csv[] = array_merge(['Duplicate person', $eventName], array_slice($row, 0, 4), ['Active'], array_slice($row, 4));
                }
            }
            if ($rows) {
                $this->table(['Person', 'Name', 'Record', 'Reg. no.', 'Fee', 'Room', 'Checked in', 'Created', 'Paid (person)', 'Suggestion'], $rows);
            }

            // ---- 2. Registration numbers used by more than one record ----
            $numbers = Registrant::withTrashed()->where('event_id', $eventId)
                ->groupBy('registration_no')->havingRaw('COUNT(*) > 1')->pluck('registration_no');

            $this->info("$eventName: {$numbers->count()} registration numbers used by more than one record");

            $rows = [];
            foreach ($numbers as $number) {
                foreach (Registrant::withTrashed()->where(['event_id' => $eventId, 'registration_no' => $number])->orderBy('id')->get() as $record) {
                    $status = $record->trashed() ? 'Removed' : 'Active';
                    $name = event_registrant_name($record->stage_id) ?? '(person removed)';
                    $rows[] = [$number, $record->id, $record->stage_id, $name, $status, (string) $record->created_at];
                    $csv[] = ['Repeated number', $eventName, $record->stage_id, $name, $record->id, $number, $status, number_format((float) $record->total_fee, 2), '', $record->check_in ?? '', (string) $record->created_at, '', $status === 'Active' ? 'Needs a new number if another active record shares it' : 'Removed record - no action'];
                }
            }
            if ($rows) {
                $this->table(['Reg. no.', 'Record', 'Person', 'Name', 'Status', 'Created'], $rows);
            }

            // ---- 3. The same person registered more than once ----
            // Same first name + surname + date of birth + phone (the rule the
            // registration form and batch upload now enforce).
            $groups = RegistrantStage::where('event_id', $eventId)->orderBy('id')->get()
                ->groupBy(fn ($s) => DuplicateRegistrantChecker::key($s->first_name, $s->surname, $s->date_of_birth, $s->phone_number))
                ->filter(fn ($g) => $g->count() > 1);

            $this->info("$eventName: {$groups->count()} people registered more than once");

            $rows = [];
            foreach ($groups as $group) {
                foreach ($group->values() as $i => $stage) {
                    $record = Registrant::primaryFor($stage->id, $eventId);
                    $paid = (float) OnlinePayment::where('reg_id', $stage->id)->actualPayments()->sum('amount_paid');
                    $how = $stage->batch_no ? "Batch {$stage->batch_no}" : 'Individual';
                    $name = event_registrant_name($stage->id) ?? trim($stage->first_name.' '.$stage->surname);
                    $suggestion = $i === 0 ? 'Earliest registration' : ($paid > 0 || $record?->room_no ? 'Review: has payment/room' : 'Can be removed');
                    $rows[] = [$stage->id, $name, $how, $record->registration_no ?? '(not confirmed)', number_format($paid, 2), (string) $stage->created_at, $suggestion];
                    $csv[] = ['Same person twice', $eventName, $stage->id, $name, $record->id ?? '', $record->registration_no ?? '', $how,
                        number_format((float) ($record->total_fee ?? 0), 2), $record?->room_no ? (get_room_number($record->room_no) ?? '') : '',
                        $record->check_in ?? '', (string) $stage->created_at, number_format($paid, 2), $suggestion];
                }
            }
            if ($rows) {
                $this->table(['Person', 'Name', 'Registered', 'Reg. no.', 'Paid', 'Created', 'Suggestion'], $rows);
            }
        }

        if ($this->option('csv')) {
            $path = 'reports/duplicate-registrations-'.now()->format('Y-m-d-His').'.csv';
            $handle = fopen('php://temp', 'r+');
            foreach ($csv as $line) {
                fputcsv($handle, $line);
            }
            rewind($handle);
            Storage::disk('local')->put($path, stream_get_contents($handle));
            fclose($handle);
            $this->newLine();
            $this->info('CSV written to '.Storage::disk('local')->path($path));
        }

        $this->newLine();
        $this->line('Nothing was changed. This report is read-only.');

        return self::SUCCESS;
    }
}
