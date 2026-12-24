<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of payments an admin moved from one registrant to another. The
 * payment row itself moves (online_payments.reg_id); this keeps who it
 * came from, who it went to, by whom and why. Rows are only ever added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('online_payment_id')->index();
            $table->unsignedBigInteger('from_stage_id')->index();
            $table->unsignedBigInteger('to_stage_id')->index();
            $table->decimal('amount', 10, 2);
            $table->string('reference')->nullable();   // Paystack reference, receipt no. or transaction no.
            $table->string('reason');
            $table->unsignedBigInteger('event_id')->index();
            $table->unsignedBigInteger('transferred_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transfers');
    }
};
