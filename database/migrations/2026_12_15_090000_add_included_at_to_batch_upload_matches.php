<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An already-registered person from a batch upload can be included in
     * the batch by its leader (included_at): they are then confirmed and paid
     * for with the batch, while keeping their own registration. One link per
     * person per batch.
     */
    public function up(): void
    {
        Schema::table('batch_upload_matches', function (Blueprint $table) {
            $table->timestamp('included_at')->nullable()->after('first_row');
        });

        // Keep the earliest row if the same person was ever linked twice:
        // delete only the later copies of a (batch, person) pair.
        DB::table('batch_upload_matches')->whereNotNull('stage_id')
            ->select('batch_log_id', 'stage_id')->groupBy('batch_log_id', 'stage_id')->havingRaw('COUNT(*) > 1')
            ->get()
            ->each(function ($pair) {
                $rows = DB::table('batch_upload_matches')->where(['batch_log_id' => $pair->batch_log_id, 'stage_id' => $pair->stage_id]);
                $first = (clone $rows)->min('id');
                $rows->where('id', '>', $first)->delete();
            });

        Schema::table('batch_upload_matches', function (Blueprint $table) {
            $table->unique(['batch_log_id', 'stage_id']);
        });
    }

    public function down(): void
    {
        Schema::table('batch_upload_matches', function (Blueprint $table) {
            $table->dropUnique(['batch_log_id', 'stage_id']);
            $table->dropColumn('included_at');
        });
    }
};
