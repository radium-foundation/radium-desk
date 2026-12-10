<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_cloud_messages', function (Blueprint $table) {
            $table->id();
            $table->string('wamid', 128)->unique();
            $table->string('phone_number_id', 64)->index();
            $table->string('wa_id', 32)->index();
            $table->string('customer_phone', 32)->index();
            $table->string('contact_name', 191)->nullable();
            $table->string('direction', 16)->index();
            $table->string('message_type', 32)->default('text');
            $table->text('body')->nullable();
            $table->string('context_wamid', 128)->nullable();
            $table->string('media_id', 128)->nullable();
            $table->string('media_mime', 128)->nullable();
            $table->string('media_sha256', 128)->nullable();
            $table->string('media_filename', 255)->nullable();
            $table->string('media_r2_key', 255)->nullable();
            $table->unsignedBigInteger('media_size_bytes')->nullable();
            $table->string('media_status', 16)->default('none')->index();
            $table->string('delivery_status', 24)->nullable()->index();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('media_expires_at')->nullable()->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index(['customer_phone', 'created_at']);
            $table->index(['phone_number_id', 'wa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_cloud_messages');
    }
};