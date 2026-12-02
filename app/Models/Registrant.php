<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Registrant extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'registrants';

    protected $guarded = [];

    public function stage()
    {
        return $this->belongsTo(RegistrantStage::class, 'stage_id');
    }

    /**
     * Ids of the one registration record that counts for each person in an
     * event. Some people have duplicate records from double-submitted
     * confirmations (created before RegistrantPipe locked against it); the
     * earliest one is the record the rest of the app reads with
     * where('stage_id')->first(), so totals and lists use that one too.
     */
    public static function primaryIdsFor($eventId)
    {
        return static::query()
            ->selectRaw('MIN(id)')
            ->where('event_id', $eventId)
            ->groupBy('stage_id');
    }

    /** The registration record that counts for this person in this event. */
    public static function primaryFor($stageId, $eventId): ?self
    {
        return static::where(['stage_id' => $stageId, 'event_id' => $eventId])->orderBy('id')->first();
    }
}
