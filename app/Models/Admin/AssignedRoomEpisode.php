<?php

namespace App\Models\Admin;

use App\Models\Registrant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssignedRoomEpisode extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    /** The registration record (registrants.id) placed in this room. */
    public function registrant()
    {
        return $this->belongsTo(Registrant::class, 'registrant_id');
    }
}
