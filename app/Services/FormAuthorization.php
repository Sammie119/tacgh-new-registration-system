<?php

namespace App\Services;

use App\Enums\RolesEnum;
use App\Http\Middleware\EnsureWriteAccess;
use Illuminate\Support\Facades\Auth;

class FormAuthorization
{
    /**
     * Aborts with 403 unless the current user holds one of the roles mapped
     * to $type, and with $requireWrite, Write access through one of them.
     * Types absent from $rolesByType are left unchecked, falling through to
     * the caller's own "type not recognized" handling.
     *
     * @param  array<string, RolesEnum[]>  $rolesByType
     */
    public static function guard(string $type, array $rolesByType, bool $requireWrite = false): void
    {
        $allowedRoles = $rolesByType[$type] ?? null;
        if (! $allowedRoles) {
            return;
        }

        $roleNames = array_map(fn (RolesEnum $role) => $role->value, $allowedRoles);

        abort_if(! Auth::user()?->hasAnyRole($roleNames), 403, 'You are not authorized to perform this action.');
        // Create/edit forms and deletes change data: Read-only access isn't enough.
        abort_if($requireWrite && ! Auth::user()->canWriteAs($roleNames), 403, EnsureWriteAccess::MESSAGE, ['X-Error-Message' => EnsureWriteAccess::MESSAGE]);
    }
}
