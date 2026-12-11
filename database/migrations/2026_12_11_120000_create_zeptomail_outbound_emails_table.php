<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zeptomail_outbound_emails', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 191)->nullable()->index('zm_outbound_request_id_idx');
            $table->string('message_id', 191)->nullable()->index('zm_outbound_message_id_idx');
            $table->string('from_email', 191);
            $table->string('from_name', 191)->nullable();
            $table->string('to_email', 191)->index('zm_outbound_to_email_idx');
            $table->string('to_name', 191)->nullable();
            $table->string('subject', 500)->nullable();
            $table->string('event_status', 32)->default('sent');
            $table->text('bounce_reason')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('incident_id')->nullable()->constrained('incidents')->nullOnDelete();
            $table->timestamp('sent_at')->nullable()->index('zm_outbound_sent_at_idx');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('bounced_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zeptomail_outbound_emails');
    }
};