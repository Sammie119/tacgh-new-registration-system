<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone in a batch upload who wasn't registered again (see the migration). */
class BatchUploadMatch extends Model
{
    public const EXISTING = 'existing';

    public const REPEAT = 'repeat';

    protected $guarded = [];

    public function stage()
    {
        return $this->belongsTo(RegistrantStage::class, 'stage_id');
    }
}
