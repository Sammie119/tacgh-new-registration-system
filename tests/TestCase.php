<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Roles made in tests default to Write, like a real setup; tests
        // about read-only access mark a user's role Read explicitly.
        Role::created(fn (Role $role) => $role->givePermissionTo(Permission::firstOrCreate(['name' => 'Write', 'guard_name' => $role->guard_name])));
    }
}
