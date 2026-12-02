<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AccommodationService;
use Illuminate\Http\Request;

class AccommodationRoomController extends Controller
{
    private AccommodationService $accommodationService;

    public function __construct(AccommodationService $accommodationService)
    {
        $this->accommodationService = $accommodationService;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'block_id' => 'required',
            'total_rooms' => 'required',
            'residence_id' => 'required',
            'rooms' => 'required',
        ]);

        return $this->accommodationService->generateRoomsStore($request->all());
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        return $this->accommodationService->accommodationRoomShow($id);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'name' => 'nullable|string|max:255',
            'prefix' => 'nullable|string|max:20',
            'suffix' => 'nullable|string|max:20',
            'gender' => 'required|in:M,F,A',
            'assign' => 'required|in:0,1',
            'type' => 'required|in:Regular,Reserved,Special',
            'total_occupants' => 'required|integer|min:1|max:100',
            'special_acc' => 'nullable|integer',
        ], [
            'total_occupants.required' => 'Enter the number of beds.',
            'total_occupants.integer' => 'Beds must be a whole number.',
            'total_occupants.min' => 'A room needs at least 1 bed.',
        ]);

        $request['id'] = $id;

        return $this->accommodationService->accommodationRoomUpdate($request->all());
    }
}
