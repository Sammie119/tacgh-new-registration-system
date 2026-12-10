<?php

namespace Tests\Unit;

use App\Helpers\Utils;
use App\Models\Admin\AccommodationRoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NullGuardHelpersTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_registration_fee_returns_zero_for_a_nonexistent_id_instead_of_crashing(): void
    {
        $this->assertSame(0, Utils::eventRegistrationFee(999999));
    }

    public function test_can_write_is_false_when_nobody_is_logged_in(): void
    {
        $this->assertFalse(can_write());
    }

    public function test_get_room_number_returns_null_when_the_residence_or_block_is_missing(): void
    {
        $room = AccommodationRoom::create([
            'room_no' => 101, 'floor_no' => 1, 'floor_name' => 'Ground',
            'block_id' => 999999, 'residence_id' => 999999, 'total_occupants' => 2,
            'prefix' => 'R', 'suffix' => '', 'created_by' => 1, 'updated_by' => 1,
        ]);

        $this->assertNull(get_room_number($room->id));
    }
}
