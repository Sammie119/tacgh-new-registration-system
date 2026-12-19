<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Custom SMS / WhatsApp messages staff send to registrants (Messages page).
     * The recipients, with each one's final text, are saved when the message
     * is created and sending works through them, so a resumed or refreshed
     * send never messages anyone twice.
     */
    public function up(): void
    {
        Schema::create('message_campaigns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id')->index();
            $table->string('channel', 10);          // sms | whatsapp | both
            $table->text('body');                   // with {placeholders}
            $table->json('audience')->nullable();   // who it was sent to, for the record
            $table->string('status', 10)->default('sending'); // sending | done | cancelled
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('message_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('message_campaign_id');
            $table->string('channel', 10);          // sms | whatsapp
            $table->unsignedBigInteger('stage_id')->nullable();
            $table->unsignedBigInteger('batch_log_id')->nullable();
            $table->string('name');
            $table->string('phone', 50)->nullable();
            $table->text('message');
            $table->string('status', 10)->default('pending'); // pending | sending | sent | failed | skipped
            $table->string('note')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['message_campaign_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_campaign_recipients');
        Schema::dropIfExists('message_campaigns');
    }
};
