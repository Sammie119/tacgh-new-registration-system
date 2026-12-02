<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Registrant;
use Illuminate\Http\Request;

/**
 * Check-in / check-out at the venue, from All Registrants. Each change is an
 * explicit action (no silent toggling), limited to the active event, and
 * recorded in the audit log.
 */
class AttendanceController extends Controller
{
    public const ACTIONS = ['check_in', 'undo_check_in', 'check_out', 'undo_check_out'];

    public function update(Request $request, $stageId)
    {
        $action = $request->validate(['action' => 'required|in:'.implode(',', self::ACTIONS)])['action'];

        $registrant = Registrant::primaryFor($stageId, get_logged_in_user_event_id());
        if (! $registrant) {
            return back()->with('error', 'That registrant was not found for this event. They may have been removed.');
        }

        $name = preg_replace('/\s+/', ' ', trim((string) event_registrant_name($stageId))) ?: $registrant->registration_no;

        [$changes, $message, $error] = match ($action) {
            'check_in' => $registrant->check_in
                ? [null, null, "$name is already checked in."]
                : [['check_in' => now(), 'check_in_by' => get_logged_in_user_id()], "$name checked in.", null],
            'undo_check_in' => match (true) {
                ! $registrant->check_in => [null, null, "$name is not checked in."],
                (bool) $registrant->check_out => [null, null, "Undo $name's check-out first."],
                default => [['check_in' => null, 'check_in_by' => null], "$name's check-in was undone.", null],
            },
            'check_out' => match (true) {
                ! $registrant->check_in => [null, null, "$name has not checked in yet."],
                (bool) $registrant->check_out => [null, null, "$name is already checked out."],
                default => [['check_out' => now()], "$name checked out.", null],
            },
            'undo_check_out' => $registrant->check_out
                ? [['check_out' => null], "$name's check-out was undone.", null]
                : [null, null, "$name is not checked out."],
        };

        if ($error) {
            return back()->with('error', $error);
        }

        $registrant->update($changes);

        activity('attendance')
            ->causedBy($request->user())
            ->performedOn($registrant)
            ->withProperties(['action' => $action, 'registration_no' => $registrant->registration_no])
            ->log(str_replace('_', ' ', ucfirst($action)));

        return back()->with('success', $message);
    }
}
