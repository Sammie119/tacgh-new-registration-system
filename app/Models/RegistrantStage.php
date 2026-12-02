<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RegistrantStage extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'registrants_stage';

    protected $guarded = [];

    /**
     * The person's registration record. Always the earliest one, so people
     * with duplicate records (see Registrant::primaryIdsFor) resolve to the
     * same record on every page.
     */
    public function stage()
    {
        return $this->hasOne(Registrant::class, 'stage_id', 'id')->oldestOfMany();
    }

    public function onlinePayments()
    {
        return $this->hasMany(\App\Models\Admin\OnlinePayment::class, 'reg_id', 'id');
    }
}
