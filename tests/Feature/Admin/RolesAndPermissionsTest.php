<?php

namespace Tests\Feature\Admin;

use App\Enums\RolesEnum;
use App\Http\Middleware\EnsureWriteAccess;
use App\Models\Admin\AssignedRoomEpisode;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\Admin\Event;
use App\Models\User;
use App\Services\Admin\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::create([
            'name' => 'Test Conference', 'description' => 'desc', 'code_prefix' => 'TC',
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
            'is_payment_required' => 'No', 'status' => 'In-Progress', 'active_flag' => 1,
            'created_by' => 1, 'updated_by' => 1,
        ]);
    }

    /**
     * A user holding these roles. Pass 'Read' or 'Write' to set the user's own
     * access for a role, as User Management does; otherwise the role's default
     * (Write, see TestCase) applies.
     *
     * @param  array<string, string|null>  $roles  role name => 'Read' | 'Write' | null
     */
    private function userWith(array $roles, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['event_id' => $this->event->id]);

        foreach ($roles as $name => $access) {
            $role = Role::firstOrCreate(['name' => $name]);
            $user->assignRole($role);

            if ($access) {
                AssignPermissionToRole::create([
                    'user_id' => $user->id, 'role_id' => $role->id,
                    'permission_id' => Permission::firstOrCreate(['name' => $access])->id,
                    'created_by' => 1, 'updated_by' => 1,
                ]);
            }
        }

        return $user;
    }

    // ---- Read / Write ----

    public function test_a_read_only_room_allocator_can_view_but_not_change_anything(): void
    {
        $allocator = $this->userWith([RolesEnum::ROOMALLOCATOR->value => 'Read']);

        $this->actingAs($allocator)->get(route('batch_room_allocation'))->assertOk();

        $this->actingAs($allocator)->from(route('batch_room_allocation'))
            ->post(route('add_roommate'), ['room_id' => 1, 'event_id' => $this->event->id, 'registration_no' => 'REG-1'])
            ->assertRedirect(route('batch_room_allocation'))
            ->assertSessionHas('error', EnsureWriteAccess::MESSAGE);

        $this->assertSame(0, AssignedRoomEpisode::count());
    }

    public function test_the_same_allocator_with_write_access_gets_past_the_check(): void
    {
        $allocator = $this->userWith([RolesEnum::ROOMALLOCATOR->value => 'Write']);

        $this->actingAs($allocator)
            ->post(route('add_roommate'), ['room_id' => 1, 'event_id' => $this->event->id, 'registration_no' => 'REG-1'])
            ->assertRedirect()
            ->assertSessionMissing('error', EnsureWriteAccess::MESSAGE); // refused later, for its own reason: there is no REG-1
    }

    public function test_access_is_judged_per_role_the_page_allows(): void
    {
        // Write on Finance, Read on Room Allocator.
        $user = $this->userWith([RolesEnum::FINANCE->value => 'Write', RolesEnum::ROOMALLOCATOR->value => 'Read']);

        $this->actingAs($user)->post(route('add_roommate'), ['room_id' => 1, 'registration_no' => 'X'])
            ->assertSessionHas('error', EnsureWriteAccess::MESSAGE);

        $this->actingAs($user)->post(route('cash_payment'), [])
            ->assertSessionMissing('error', EnsureWriteAccess::MESSAGE);
    }

    public function test_without_a_per_user_setting_the_roles_own_default_applies(): void
    {
        $readRole = Role::create(['name' => RolesEnum::ROOMALLOCATOR->value]);
        $readRole->syncPermissions([Permission::firstOrCreate(['name' => 'Read'])]);
        $user = $this->userWith([RolesEnum::ROOMALLOCATOR->value => null]);

        $this->assertFalse($user->canWriteAs([RolesEnum::ROOMALLOCATOR->value]));
        $this->actingAs($user)->post(route('add_roommate'), [])->assertSessionHas('error', EnsureWriteAccess::MESSAGE);
    }

    public function test_read_only_users_cannot_open_create_forms_or_delete(): void
    {
        $user = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Read']);

        $this->actingAs($user)->get('/execute_form/create/venue')->assertForbidden();
        $this->actingAs($user)->getJson('/execute_form/delete/venue/1')
            ->assertForbidden()
            ->assertJson(['message' => EnsureWriteAccess::MESSAGE]);
    }

    public function test_read_only_users_see_the_badge_and_no_add_buttons(): void
    {
        $user = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Read']);

        $this->actingAs($user)->get(route('venues'))
            ->assertOk()
            ->assertSee('Read-only')
            ->assertDontSee('/execute_form/create/venue', false);

        $writer = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);
        $this->actingAs($writer)->get(route('venues'))
            ->assertSee('/execute_form/create/venue', false)
            ->assertDontSee('bi-eye"></i> Read-only', false);
    }

    // ---- User management ----

    public function test_a_system_admin_can_manage_users(): void
    {
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);
        $target = $this->userWith([RolesEnum::FINANCE->value => null]);
        Role::firstOrCreate(['name' => RolesEnum::ROOMALLOCATOR->value]);

        $this->actingAs($admin)->get(route('users'))->assertOk();
        $this->actingAs($admin)->post(route('user_roles'), [
            'id' => $target->id, 'roles' => [RolesEnum::ROOMALLOCATOR->value], 'permissions' => ['Write'],
        ])->assertSessionHas('success');

        $this->assertTrue($target->fresh()->hasRole(RolesEnum::ROOMALLOCATOR->value));
    }

    public function test_a_super_admin_cannot_reach_the_system_admin_menu(): void
    {
        $superAdmin = $this->userWith([RolesEnum::SUPERADMIN->value => 'Write']);
        $this->actingAs($superAdmin);

        foreach (['users', 'events', 'venues', 'categories', 'downloads'] as $page) {
            $this->get(route($page))->assertForbidden();
        }
        $this->post(route('user_roles'), ['id' => $superAdmin->id, 'roles' => ['x'], 'permissions' => ['Write']])->assertForbidden();
        $this->get('/execute_form/create/event')->assertForbidden();
        $this->get("/execute_form/view/fees/{$this->event->id}")->assertForbidden();

        // Everything outside that menu still works.
        $this->get(route('forms'))->assertOk();
        $this->get(route('tokens_report'))->assertOk();
        $this->get(route('all_registrant'))->assertOk();
        $this->post(route('event.switch'), ['event_id' => $this->event->id])->assertSessionMissing('errors');
    }

    public function test_only_a_system_developer_can_give_the_system_developer_role(): void
    {
        Role::firstOrCreate(['name' => RolesEnum::SYSTEMDEVELOPER->value]);
        Permission::firstOrCreate(['name' => 'Write']);
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->post(route('user_roles'), [
            'id' => $admin->id, 'roles' => [RolesEnum::SYSTEMDEVELOPER->value], 'permissions' => ['Write'],
        ])->assertSessionHas('error', AuthService::DEVELOPER_ONLY_MESSAGE);
        $this->assertFalse($admin->fresh()->hasRole(RolesEnum::SYSTEMDEVELOPER->value));

        // The role isn't even offered to them.
        $this->actingAs($admin)->get("/execute_form/view/user_roles/{$admin->id}")
            ->assertOk()
            ->assertDontSee(RolesEnum::SYSTEMDEVELOPER->value);

        $developer = $this->userWith([RolesEnum::SYSTEMDEVELOPER->value => 'Write', RolesEnum::SYSTEMADMIN->value => 'Write']);
        $this->actingAs($developer)->post(route('user_roles'), [
            'id' => $admin->id, 'roles' => [RolesEnum::SYSTEMDEVELOPER->value], 'permissions' => ['Write'],
        ])->assertSessionHas('success');
        $this->assertTrue($admin->fresh()->hasRole(RolesEnum::SYSTEMDEVELOPER->value));
    }

    public function test_a_system_developer_account_cannot_be_changed_or_deleted_by_others(): void
    {
        $developer = $this->userWith([RolesEnum::SYSTEMDEVELOPER->value => 'Write']);
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);

        $this->actingAs($admin)->put(route('register'), ['id' => $developer->id, 'name' => 'Changed', 'email' => 'changed@example.com'])
            ->assertSessionHas('error', AuthService::DEVELOPER_ONLY_MESSAGE);
        $this->actingAs($admin)->getJson("/execute_form/delete/user/{$developer->id}")->assertForbidden();

        $this->assertNotSame('Changed', $developer->fresh()->name);
        $this->assertNotNull($developer->fresh());
    }

    // ---- Sidebar ----

    public function test_sidebar_links_match_what_each_role_can_open(): void
    {
        $admin = $this->userWith([RolesEnum::SYSTEMADMIN->value => 'Write']);
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertSee(route('users'), false)
            ->assertSee(route('events'), false)
            ->assertSee(route('venues'), false)
            ->assertSee(route('categories'), false)
            ->assertSee(route('downloads'), false)
            ->assertDontSee(route('roles'), false);

        // No System Admin menu for Super Admin, but Forms stays.
        $superAdmin = $this->userWith([RolesEnum::SUPERADMIN->value => 'Write']);
        $this->actingAs($superAdmin)->get(route('dashboard'))
            ->assertDontSee('System Admin</span>', false)
            ->assertDontSee(route('users'), false)
            ->assertDontSee(route('events'), false)
            ->assertDontSee(route('venues'), false)
            ->assertDontSee(route('categories'), false)
            ->assertDontSee(route('downloads'), false)
            ->assertDontSee('Manage events')
            ->assertSee(route('forms'), false);

        $developer = $this->userWith([RolesEnum::SYSTEMDEVELOPER->value => 'Write']);
        $this->actingAs($developer)->get(route('dashboard'))
            ->assertSee(route('roles'), false)
            ->assertDontSee(route('users'), false)
            ->assertDontSee(route('forms'), false);
    }

    // ---- Registrar ----

    public function test_a_registrar_can_view_registrants_but_not_rooms_or_attendance(): void
    {
        $registrar = $this->userWith([RolesEnum::REGISTRAR->value => 'Write']);

        $this->actingAs($registrar)->get(route('all_registrant'))->assertOk();
        $this->actingAs($registrar)->get(route('all_registrant.export'))->assertOk();
        $this->actingAs($registrar)->get(route('allocate_room'))->assertForbidden();
        $this->actingAs($registrar)->post(route('registrant.attendance', 1), ['action' => 'check_in'])->assertForbidden();
    }

    // ---- Disabled accounts ----

    public function test_a_disabled_user_cannot_sign_in(): void
    {
        $user = $this->userWith([RolesEnum::FINANCE->value => 'Write'], ['active_flag' => 0]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'event_id' => $this->event->id])
            ->assertSessionHasErrors(['email' => 'This account has been disabled. Please contact a System Admin.']);
        $this->assertGuest();
    }

    // ---- Dashboard ----

    public function test_only_finance_and_admins_see_money_on_the_dashboard(): void
    {
        $allocator = $this->userWith([RolesEnum::ROOMALLOCATOR->value => 'Write']);
        $this->actingAs($allocator)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Revenue <span>| Total</span>', false)
            ->assertDontSee('collected vs expected');

        $finance = $this->userWith([RolesEnum::FINANCE->value => 'Write']);
        $this->actingAs($finance)->get(route('dashboard'))
            ->assertSee('Revenue <span>| Total</span>', false)
            ->assertSee('collected vs expected');
    }
}
