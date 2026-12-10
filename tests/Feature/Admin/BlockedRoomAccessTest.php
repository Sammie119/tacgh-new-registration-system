<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BlockedRoomAccessTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Accommodation $residence;

    private AccommodationBlock $block;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::create([
            'name' => 'Test Conference', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
        $this->residence = Accommodation::create(['name' => 'Hostel A', 'venue_id' => 1, 'created_by' => 1, 'updated_by' => 1]);
        $this->block = AccommodationBlock::create([
            'name' => 'Block 1', 'residence_id' => $this->residence->id, 'total_rooms' => 10,
            'total_floors' => 1, 'gender' => 'A', 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function room(int $assign): AccommodationRoom
    {
        return AccommodationRoom::create([
            'room_no' => 101, 'floor_no' => 1, 'floor_name' => 'Ground', 'block_id' => $this->block->id,
            'residence_id' => $this->residence->id, 'total_occupants' => 2, 'prefix' => 'R', 'suffix' => '',
            'gender' => 'A', 'assign' => $assign, 'type' => 'Regular', 'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    private function user(RolesEnum $role): User
    {
        $user = User::factory()->create(['event_id' => $this->event->id]);
        $user->assignRole(Role::firstOrCreate(['name' => $role->value]));

        return $user;
    }

    private function open(User $user, AccommodationRoom $room)
    {
        return $this->actingAs($user)->from(route('accommodations', $this->residence->id))->get(route('room', $room->id));
    }

    public function test_other_roles_get_an_error_instead_of_the_blocked_room(): void
    {
        $room = $this->room(assign: 0);

        foreach ([RolesEnum::ROOMALLOCATOR, RolesEnum::SYSTEMADMIN] as $role) {
            $this->open($this->user($role), $room)
                ->assertRedirect(route('accommodations', $this->residence->id))
                ->assertSessionHas('error', AccommodationRoom::BLOCKED_MESSAGE);
        }
    }

    public function test_a_super_admin_can_open_a_blocked_room(): void
    {
        $this->open($this->user(RolesEnum::SUPERADMIN), $this->room(assign: 0))->assertOk();
    }

    public function test_the_system_developer_role_is_allowed_by_the_rule(): void
    {
        // The accommodation routes don't admit System Developer, so check the rule itself.
        $this->assertTrue($this->room(assign: 0)->canBeOpenedBy($this->user(RolesEnum::SYSTEMDEVELOPER)));
    }

    public function test_a_room_in_a_blocked_block_or_residence_counts_as_blocked(): void
    {
        $room = $this->room(assign: 1);
        $allocator = $this->user(RolesEnum::ROOMALLOCATOR);

        $this->block->update(['status' => 'Blocked']);
        $this->open($allocator, $room)->assertSessionHas('error', AccommodationRoom::BLOCKED_MESSAGE);

        $this->block->update(['status' => 'Active']);
        $this->residence->update(['status' => 'Blocked']);
        $this->open($allocator, $room)->assertSessionHas('error', AccommodationRoom::BLOCKED_MESSAGE);
    }

    public function test_an_open_room_still_opens_for_a_room_allocator(): void
    {
        $this->open($this->user(RolesEnum::ROOMALLOCATOR), $this->room(assign: 1))->assertOk();
    }

    public function test_other_roles_cannot_edit_or_unblock_a_blocked_room(): void
    {
        $room = $this->room(assign: 0);

        $this->actingAs($this->user(RolesEnum::ROOMALLOCATOR))->post(route('room', $room->id), [
            'gender' => 'A', 'assign' => 1, 'type' => 'Regular', 'total_occupants' => 4,
        ])->assertSessionHas('error', AccommodationRoom::BLOCKED_MESSAGE);

        $this->assertSame(0, (int) $room->fresh()->assign);
        $this->assertSame(2, (int) $room->fresh()->total_occupants);
    }
}
