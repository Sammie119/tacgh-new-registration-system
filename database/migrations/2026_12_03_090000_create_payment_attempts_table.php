<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Paystack checkout someone started. It becomes a payment only when
     * Paystack confirms it (webhook, return to the site, or the scheduled
     * check); until then it never counts as paid.
     */
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();            // APOSA-26-xxxxxxxx sent to Paystack
            $table->unsignedBigInteger('event_id')->index();
            $table->unsignedBigInteger('stage_id')->nullable()->index();      // individual payer
            $table->unsignedBigInteger('batch_log_id')->nullable()->index();  // batch payer
            $table->decimal('amount', 10, 2);                 // GHS requested
            $table->json('allocation')->nullable();           // batch split: [{registrant_id, amount_paid}]
            $table->string('status', 20)->default('pending')->index(); // pending|paid|abandoned|failed|expired
            $table->string('paystack_status', 30)->nullable();
            $table->decimal('paid_amount', 10, 2)->nullable();
            $table->string('paystack_transaction_id', 50)->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamps();
        });

        Schema::table('online_payments', function (Blueprint $table) {
            $table->string('paystack_reference')->nullable()->index()->after('payment_token');
        });
    }

    public function down(): void
    {
        Schema::table('online_payments', function (Blueprint $table) {
            $table->dropIndex(['paystack_reference']);
            $table->dropColumn('paystack_reference');
        });
        Schema::dropIfExists('payment_attempts');
    }
};
