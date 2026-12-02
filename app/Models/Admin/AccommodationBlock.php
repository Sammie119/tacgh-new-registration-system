<?php

namespace App\Models\Admin;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccommodationBlock extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    public function rooms()
    {
        return $this->hasMany(AccommodationRoom::class, 'block_id');
    }
}
