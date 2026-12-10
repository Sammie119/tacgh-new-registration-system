<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'active_flag',
        'created_by',
        'updated_by',
        'event_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    /** role name => can write, for this request. */
    private ?array $writeAccess = null;

    /**
     * Each role a user holds is marked Read or Write for them on User
     * Management (assign_permission_to_roles). With no such row, the role's
     * own default (Roles page) applies.
     *
     * @return array<string, bool>
     */
    public function writeAccessByRole(): array
    {
        if ($this->writeAccess !== null) {
            return $this->writeAccess;
        }

        // One query: each role the user holds, their own Read/Write for it
        // (if set), and whether the role itself includes Write.
        $rows = DB::table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->leftJoin('assign_permission_to_roles as a', fn ($j) => $j->on('a.role_id', '=', 'r.id')->where('a.user_id', $this->id))
            ->leftJoin('permissions as up', 'up.id', '=', 'a.permission_id')
            ->where('mhr.model_id', $this->id)
            ->where('mhr.model_type', $this->getMorphClass())
            ->selectRaw("r.name, up.name as own, EXISTS (SELECT 1 FROM role_has_permissions rhp JOIN permissions p ON p.id = rhp.permission_id WHERE rhp.role_id = r.id AND p.name = 'Write') as role_write")
            ->get();

        return $this->writeAccess = $rows->mapWithKeys(fn ($row) => [
            $row->name => $row->own !== null ? $row->own === 'Write' : (bool) $row->role_write,
        ])->all();
    }

    /** Can write through at least one of these roles that the user holds. */
    public function canWriteAs(array $roleNames): bool
    {
        return collect($this->writeAccessByRole())->only($roleNames)->contains(true);
    }

    public function canWriteAnywhere(): bool
    {
        return collect($this->writeAccessByRole())->contains(true);
    }
}
