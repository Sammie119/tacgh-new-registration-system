<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BatchLog extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'batch_logs';

    protected $guarded = [];

    /** People in the upload who were already registered, or listed twice. */
    public function uploadMatches()
    {
        return $this->hasMany(BatchUploadMatch::class)->orderByRaw('row_no IS NULL, row_no')->orderBy('id');
    }

    /**
     * Already-registered people the leader included in this batch: they keep
     * their own registration but are confirmed and paid for with the batch.
     *
     * @return \Illuminate\Support\Collection<int, int> stage ids
     */
    public function includedStageIds()
    {
        $ids = BatchUploadMatch::included()->where('batch_log_id', $this->id)->pluck('stage_id');

        // Only registrations that still exist, for this batch's event.
        return RegistrantStage::whereIn('id', $ids)->where('event_id', $this->event_id)
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->values();
    }

    /**
     * Everyone the batch confirms and pays for: the people registered in it
     * (batch_no) and the already-registered people included in it. The one
     * source for who a batch payment covers.
     *
     * @return \Illuminate\Support\Collection<int, int> stage ids
     */
    public function memberStageIds()
    {
        return RegistrantStage::where('batch_no', $this->batch_no)->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->merge($this->includedStageIds())
            ->unique()->values();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, RegistrantStage> */
    public function memberStages()
    {
        $ids = $this->memberStageIds();

        return RegistrantStage::whereIn('id', $ids)->get()->sortBy(fn ($s) => $ids->search((int) $s->id))->values();
    }
}
