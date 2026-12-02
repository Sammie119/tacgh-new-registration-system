<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\Event;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Lets a signed-in user pick their active event, as on the login screen. */
class ChooseEventController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();

        // Already working on an event - nothing to choose.
        if ($user->event_id) {
            return redirect()->intended(route('dashboard'));
        }

        return view('admin.event.choose', [
            'events' => Event::where('active_flag', 1)->orderBy('name')->get(['id', 'name', 'start_date', 'end_date']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'event_id' => ['required', Rule::exists('events', 'id')->where('active_flag', 1)->whereNull('deleted_at')],
        ]);

        $request->user()->update(['event_id' => $data['event_id']]);

        return redirect()->intended(route('dashboard'));
    }
}
