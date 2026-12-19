<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_thread_notes', function (Blueprint $table) {
            $table->id();
            $table->string('wa_id', 32)->index();
            $table->foreignId('author_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('service_case_id')->nullable()->index();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_thread_notes');
    }
};