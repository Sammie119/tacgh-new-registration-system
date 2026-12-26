<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\Event;
use App\Services\Admin\AccommodationService;
use Illuminate\Http\Request;

class AccommodationController extends Controller
{
    private AccommodationService $accommodationService;

    public function __construct(AccommodationService $accommodationService)
    {
        $this->accommodationService = $accommodationService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index($id)
    {
        return $this->accommodationService->accommodations($id);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'accommodation_id' => 'required',
            'accommodation' => 'required',
        ]);

        return $this->accommodationService->accommodationStore($request->all());
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'total_blocks' => 'required',
            'gender' => 'required',
        ]);

        return $this->accommodationService->accommodationUpdate($request->all());
    }

    public function allocateRoomsSingle()
    {
        $venue = Event::find(get_logged_in_user_event_id())?->venue_id;
        abort_if(! $venue, 404, 'Event not found.');

        return $this->accommodationService->allocateRoomsSingle($venue);
    }

    public function occupancyReport()
    {
        $event = Event::find(get_logged_in_user_event_id());
        abort_if(! $event?->venue_id, 404, 'Event or venue not found.');

        return $this->accommodationService->occupancyReport($event->venue_id, $event->id);
    }

    public function exportOccupancyReport()
    {
        $event = Event::find(get_logged_in_user_event_id());
        abort_if(! $event?->venue_id, 404, 'Event or venue not found.');

        return $this->accommodationService->exportOccupancy($event->venue_id, $event->id);
    }

    public function batchRoomAllocationIndex(Request $request)
    {
        return $this->accommodationService->batchRoomAllocationIndex(get_logged_in_user_event_id(), $request->query('search'));
    }

    public function assignRoomsForBatch(Request $request)
    {
        $request->validate(['batch_no' => 'required']);

        return $this->accommodationService->assignRoomsForBatch($request->batch_no, get_logged_in_user_event_id());
    }

    /**
     * Remove the specified resource from storage.
     */
    public static function destroy($id)
    {
        return AccommodationService::accommodationDelete($id);
    }
}
