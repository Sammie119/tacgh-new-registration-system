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
}
