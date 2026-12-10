<?php

namespace App\Models\Admin;

use App\Enums\RolesEnum;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccommodationRoom extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    public function block()
    {
        return $this->belongsTo(AccommodationBlock::class, 'block_id');
    }

    public function resident()
    {
        return $this->belongsTo(Accommodation::class, 'residence_id');
    }

    /** Only these roles can open a blocked room or put people in it. */
    public const UNBLOCK_ROLES = [RolesEnum::SUPERADMIN->value, RolesEnum::SYSTEMDEVELOPER->value];

    public const BLOCKED_MESSAGE = 'This room is blocked. Only a Super Admin or System Developer can open it.';

    /** Blocked itself, or in a blocked block or residence - same as the rooms grid's grey. */
    public function isBlocked(): bool
    {
        return (int) $this->assign === 0
            || $this->block?->status === 'Blocked'
            || $this->resident?->status === 'Blocked';
    }

    public function canBeOpenedBy(?User $user): bool
    {
        return ! $this->isBlocked() || (bool) $user?->hasAnyRole(self::UNBLOCK_ROLES);
    }
}
