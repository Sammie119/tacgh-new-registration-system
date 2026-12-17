<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Someone in a batch upload who wasn't registered again (see the migration).
 * An existing one can be included in the batch (included_at): confirmed and
 * paid for with it, while keeping their own registration.
 */
class BatchUploadMatch extends Model
{
    public const EXISTING = 'existing';

    public const REPEAT = 'repeat';

    protected $guarded = [];

    protected $casts = ['included_at' => 'datetime'];

    public function stage()
    {
        return $this->belongsTo(RegistrantStage::class, 'stage_id');
    }

    public function batchLog()
    {
        return $this->belongsTo(BatchLog::class);
    }

    public function scopeIncluded($query)
    {
        return $query->where('kind', self::EXISTING)->whereNotNull('included_at')->whereNotNull('stage_id');
    }
}
