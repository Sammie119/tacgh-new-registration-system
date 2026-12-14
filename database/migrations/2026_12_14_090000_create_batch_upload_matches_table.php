<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * People in a batch upload who were not registered again: someone
     * already registered for the event (existing), or a person listed twice
     * in the same file (repeat). Shown on the batch page with the rest.
     */
    public function up(): void
    {
        Schema::create('batch_upload_matches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('batch_log_id')->index();
            $table->unsignedBigInteger('event_id');
            $table->unsignedInteger('row_no')->nullable();     // null when added from the batch page
            $table->string('first_name');
            $table->string('surname');
            $table->string('kind', 10);                         // existing | repeat
            $table->unsignedBigInteger('stage_id')->nullable(); // existing: their registration
            $table->unsignedInteger('first_row')->nullable();   // repeat: the row it repeats
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_upload_matches');
    }
};
