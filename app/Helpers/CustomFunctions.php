<?php

use App\Enums\RolesEnum;
use App\Exceptions\NoActiveEventException;
use App\Models\Admin\Accommodation;
use App\Models\Admin\AccommodationBlock;
use App\Models\Admin\AccommodationRoom;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\Country;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\EventFees;
use App\Models\RegistrantStage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Spatie\Permission\Models\Permission;

if (! function_exists('get_logged_in_user_id')) {
    function get_logged_in_user_id(): int
    {
        return Auth::user()->id;
    }
}

if (! function_exists('get_logged_in_user_event_id')) {
    function get_logged_in_user_event_id(): int
    {
        $eventId = Auth::user()?->event_id;

        // No active event (e.g. the account was signed out elsewhere): send
        // the user to pick one instead of failing with a TypeError.
        if (! $eventId) {
            throw new NoActiveEventException;
        }

        return (int) $eventId;
    }
}

if (! function_exists('get_user_name')) {
    function get_user_name($id): string
    {
        $user = User::find($id);
        if ($user) {
            return $user->name;
        }

        return '';
    }
}

if (! function_exists('get_permission_name')) {
    function get_permission_name($id): string
    {
        $permission = Permission::find($id);

        if ($permission) {
            return $permission->name;
        }

        return '';

    }
}

if (! function_exists('use_roles_sidebar')) {
    function use_roles_sidebar($role_name)
    {
        return auth()->user()->hasRole($role_name->value);

    }
}

if (! function_exists('can_write')) {
    /**
     * Whether the logged-in user has Write access - for the given roles, or
     * through any of their roles when none are given.
     */
    function can_write(?array $roles = null): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return $roles === null ? $user->canWriteAnywhere() : $user->canWriteAs(array_map(fn ($r) => $r instanceof RolesEnum ? $r->value : $r, $roles));
    }
}

if (! function_exists('page_writable')) {
    /**
     * Whether the logged-in user may change things on the current page: Write
     * on one of the roles its route allows (any role for the shared
     * /execute_form loader). Pages with no role, like the profile, are.
     */
    function page_writable(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        $request = request();
        $roles = \App\Http\Middleware\EnsureWriteAccess::routeRoles($request);
        if ($roles) {
            return $user->canWriteAs($roles);
        }

        return str_starts_with($request->path(), 'execute_form') ? $user->canWriteAnywhere() : true;
    }
}

if (! function_exists('can_open_route')) {
    /** Whether the logged-in user holds a role the named route allows (true when it asks for none). */
    function can_open_route(string $name): bool
    {
        $user = auth()->user();
        $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName($name);
        if (! $user || ! $route) {
            return false;
        }

        $roles = collect($route->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'role:'))
            ->flatMap(fn ($m) => explode('|', explode(',', substr($m, 5))[0]))
            ->all();

        return ! $roles || $user->hasAnyRole($roles);
    }
}

if (! function_exists('get_active_flag')) {
    function get_active_flag($active_flag)
    {
        if ($active_flag === 1) {
            return '<span class="badge rounded-pill bg-success">Enabled</span>';
        }

        return '<span class="badge rounded-pill bg-danger">Disabled</span>';
    }
}

if (! function_exists('get_dropdown_name')) {
    function get_dropdown_name($id): ?string
    {
        $dropdown = Dropdown::find($id);
        if ($dropdown) {
            return $dropdown->full_name;
        }

        return null;
    }
}

if (! function_exists('title_ids')) {
    /**
     * A registrant can hold several titles (e.g. Mr. and Dr.), stored as
     * comma-separated lookup IDs in the title column ("1,7"). Older rows
     * and batch imports hold a single ID, which parses the same way.
     */
    function title_ids($title): array
    {
        return array_values(array_map('intval', array_filter(
            array_map('trim', explode(',', (string) $title)),
            fn ($id) => $id !== '' && ctype_digit($id)
        )));
    }
}

if (! function_exists('title_names')) {
    /**
     * "1,7" -> "Mr. Dr.". Pass an id => full_name map when one is already
     * loaded (list views) to avoid a query per row.
     */
    function title_names($title, $names = null): string
    {
        $ids = title_ids($title);
        if (! $ids) {
            return '';
        }

        $names ??= Dropdown::whereIn('id', $ids)->pluck('full_name', 'id');

        return collect($ids)->map(fn ($id) => $names[$id] ?? null)->filter()->implode(' ');
    }
}

if (! function_exists('get_gender')) {
    function get_gender($gender)
    {
        if ($gender === 'M') {
            return 'Male';
        } elseif ($gender === 'F') {
            return 'Female';
        } else {
            return 'Mixed';
        }
    }
}

if (! function_exists('get_registrant_login')) {
    function get_registrant_login()
    {
        return Session::get('registrant');
    }
}

if (! function_exists('get_country')) {
    function get_country($id): ?string
    {
        $result = Country::find($id);
        if ($result) {
            return $result->name;
        }

        return null;
    }
}

if (! function_exists('get_event')) {
    function get_event($id)
    {
        $result = Event::find($id);
        if ($result) {
            return $result;
        }

        return null;
    }
}

if (! function_exists('event_registration_code')) {
    function event_registration_code($input, $pad_len = 7, $prefix = null, $subfix = null)
    {
        if (is_string($prefix)) {
            return sprintf('%s%s', $prefix, str_pad($input, $pad_len, '0', STR_PAD_LEFT));
        }

        return str_pad($input, $pad_len, '0', STR_PAD_LEFT);
    }
}

if (! function_exists('event_registrant_name')) {
    function event_registrant_name($id)
    {

        $reg = RegistrantStage::find($id);
        if ($reg) {
            $name = title_names($reg->title).' '.$reg->first_name.' '.$reg->other_names.' '.$reg->surname;

            return strtoupper($name);
        }

        return null;

    }
}

if (! function_exists('get_registration_type')) {
    function get_registration_type($id)
    {

        $reg = EventFees::find($id);
        if ($reg) {
            return $reg->description;
        }

        return null;

    }
}

if (! function_exists('get_total_room_occupants')) {
    function get_total_room_occupants($room_id, $event_id)
    {
        return AssignedRoomEpisode::where(['event_id' => $event_id, 'room_id' => $room_id, 'active_flag' => 1])->count();
    }
}

if (! function_exists('get_room_number')) {
    function get_room_number($room_id)
    {
        $room = AccommodationRoom::find($room_id);
        if ($room) {
            $residence = Accommodation::find($room->residence_id);
            $block = AccommodationBlock::find($room->block_id);

            if (! $residence || ! $block) {
                return null;
            }

            $roomName = $room->prefix.''.$room->room_no.''.$room->suffix;
            $resName = $residence->name;
            $blockName = $block->name;

            return "$roomName in $resName, $blockName";
        }

        return null;

    }
}

if (! function_exists('event_registrant_age')) {
    function event_registrant_age($id)
    {

        $reg = DB::table('vw_registration')->where('stage_id', $id)->first();
        if ($reg) {
            return $reg->age;
        }

        return null;

    }
}

if (! function_exists('room_names')) {
    /**
     * "A12 in GUSS, Block A" for many rooms in one query (get_room_number()
     * does one room at a time). COALESCE: CONCAT is NULL if any part is,
     * and most rooms have no prefix/suffix.
     */
    function room_names($roomIds): Collection
    {
        $roomIds = collect($roomIds)->filter()->unique()->values();
        if ($roomIds->isEmpty()) {
            return collect();
        }

        return AccommodationRoom::whereIn('accommodation_rooms.id', $roomIds)
            ->join('accommodations', 'accommodations.id', '=', 'accommodation_rooms.residence_id')
            ->join('accommodation_blocks', 'accommodation_blocks.id', '=', 'accommodation_rooms.block_id')
            ->selectRaw("accommodation_rooms.id, CONCAT(COALESCE(accommodation_rooms.prefix, ''), accommodation_rooms.room_no, COALESCE(accommodation_rooms.suffix, ''), ' in ', accommodations.name, ', ', accommodation_blocks.name) as room_name")
            ->pluck('room_name', 'accommodation_rooms.id');
    }
}

if (! function_exists('versioned_asset')) {
    /**
     * asset() plus ?v=<file modified time>, so browsers fetch a changed file
     * straight after a deploy instead of reusing an old cached copy.
     */
    function versioned_asset(string $path): string
    {
        $file = public_path($path);

        return asset($path).(is_file($file) ? '?v='.filemtime($file) : '');
    }
}
