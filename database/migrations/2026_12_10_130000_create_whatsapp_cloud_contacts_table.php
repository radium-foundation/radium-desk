<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_cloud_contacts', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 32)->unique();
            $table->string('customer_phone', 32)->index();
            $table->boolean('is_spam')->default(false)->index();
            $table->unsignedBigInteger('marked_spam_by')->nullable();
            $table->timestamp('marked_spam_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_cloud_contacts');
    }
};