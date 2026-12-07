<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_customer_communications', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 191);
            $table->string('source_site', 32);
            $table->string('order_reference', 80);
            $table->string('customer_phone', 32)->nullable();
            $table->string('customer_email', 191)->nullable();
            $table->string('channel', 16);
            $table->string('event_type', 64);
            $table->string('subject_or_template', 255);
            $table->string('recipient', 255);
            $table->string('status', 16);
            $table->text('failure_reason')->nullable();
            $table->string('preview', 255)->nullable();
            $table->timestamp('sent_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('idempotency_key', 'ecc_idempotency_unique');
            $table->index('order_reference', 'ecc_order_reference_idx');
            $table->index('customer_phone', 'ecc_customer_phone_idx');
            $table->index('customer_email', 'ecc_customer_email_idx');
            $table->index('sent_at', 'ecc_sent_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_customer_communications');
    }
};
