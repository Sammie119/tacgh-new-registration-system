<?php

namespace App\Services\Admin;

use App\Enums\RolesEnum;
use App\Models\Admin\AssignPermissionToRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AuthService
{
    public const DEVELOPER_ONLY_MESSAGE = 'Only a System Developer can manage System Developer accounts or give that role.';

    /**
     * System Developer accounts, and the role itself, are managed only by a
     * System Developer - so a System Admin or Super Admin can't make
     * themselves one, or change or remove one.
     */
    public static function canManage(?User $target): bool
    {
        return ! $target?->hasRole(RolesEnum::SYSTEMDEVELOPER->value)
            || (bool) auth()->user()?->hasRole(RolesEnum::SYSTEMDEVELOPER->value);
    }

    public function index()
    {
        $data['users'] = User::where('id', '!=', 1)->orderByDesc('created_at')->get();

        return view('auth.index', $data);
    }

    public function store(array $data)
    {
        $results = User::firstOrCreate([
            'email' => trim($data['email']),
        ],
            [
                'email' => trim($data['email']),
                'name' => trim($data['name']),
                'password' => Hash::make($data['password']),
                'active_flag' => isset($data['active_flag']) ? 1 : 0,
                'created_by' => get_logged_in_user_id(),
                'updated_by' => get_logged_in_user_id(),
            ]);

        if ($results) {
            activity('user-management')
                ->causedBy(auth()->user())
                ->performedOn($results)
                ->withProperties(['name' => $results->name, 'email' => $results->email])
                ->log('User created');

            return redirect(route('users', absolute: false))->with('success', 'User Created Successfully.');
        }

        return redirect(route('users', absolute: false))->with('error', 'User Creation Unsuccessful!!!');

    }

    public function update(array $data)
    {
        $record = User::find($data['id']);
        if (! $record) {
            return redirect(route('users', absolute: false))->with('error', 'User not found!!!');
        }
        if (! self::canManage($record)) {
            return redirect(route('users', absolute: false))->with('error', self::DEVELOPER_ONLY_MESSAGE);
        }

        $results = $record->update(
            [
                'name' => trim($data['name']),
                'email' => trim($data['email']),
                'active_flag' => isset($data['active_flag']) ? 1 : 0,
                'updated_by' => get_logged_in_user_id(),
            ]
        );

        $passwordChanged = ! empty($data['password']);
        if ($passwordChanged) {
            $results = $record->update(['password' => Hash::make($data['password'])]);
        }

        if ($results) {
            activity('user-management')
                ->causedBy(auth()->user())
                ->performedOn($record)
                ->withProperties([
                    'name' => $record->name,
                    'email' => $record->email,
                    'password_changed' => $passwordChanged,
                ])
                ->log('User updated');

            return redirect(route('users', absolute: false))->with('success', 'User Updated Successfully!!!');
        }

        return redirect(route('users', absolute: false))->with('error', 'User Update Unsuccessful!!!');
    }

    public static function delete($id)
    {
        $record = User::find($id);
        if ($record && ! self::canManage($record)) {
            return 0;
        }
        if ($record) {
            activity('user-management')
                ->causedBy(auth()->user())
                ->performedOn($record)
                ->withProperties(['name' => $record->name, 'email' => $record->email])
                ->log("User deleted: {$record->name}");

            $record->delete();
            DB::table('assign_permission_to_roles')->where('user_id', $id)->delete();

            return 1;
        }

        return 0;
    }

    public function assignRolesToUser(array $data)
    {
        $user = User::find($data['id']);
        if (! $user) {
            return redirect(route('users', absolute: false))->with('error', 'User not found!!!');
        }
        $givesDeveloper = in_array(RolesEnum::SYSTEMDEVELOPER->value, (array) $data['roles'], true);
        if (! self::canManage($user) || ($givesDeveloper && ! auth()->user()?->hasRole(RolesEnum::SYSTEMDEVELOPER->value))) {
            return redirect(route('users', absolute: false))->with('error', self::DEVELOPER_ONLY_MESSAGE);
        }

        $user->syncRoles($data['roles']);
        $user->syncPermissions($data['permissions']);

        activity('user-management')
            ->causedBy(auth()->user())
            ->performedOn($user)
            ->withProperties(['roles' => $data['roles'], 'permissions' => $data['permissions']])
            ->log('Roles assigned to user');

        DB::table('assign_permission_to_roles')->where('user_id', $data['id'])->delete();

        foreach ($data['roles'] as $key => $value) {
            $roleId = $this->getRoleNPermissionID($value, 'role');
            $permissionId = $this->getRoleNPermissionID($data['permissions'][$key] ?? null, 'permission');

            if (! $roleId || ! $permissionId) {
                continue;
            }

            AssignPermissionToRole::create([
                'user_id' => $data['id'],
                'role_id' => $roleId,
                'permission_id' => $permissionId,
                'created_by' => get_logged_in_user_id(),
                'updated_by' => get_logged_in_user_id(),
            ]);
        }

        return redirect(route('users', absolute: false))->with('success', 'Roles Assigned to User Successfully!!!');
    }

    private function getRoleNPermissionID($name, $type)
    {
        if ($name === null) {
            return null;
        }

        if ($type === 'role') {
            return Role::where('name', $name)->value('id');
        }

        return Permission::where('name', $name)->value('id');
    }
}
