<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_cloud_messages', function (Blueprint $table) {
            $table->foreignId('sent_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->boolean('is_auto_reply')->default(false);

            $table->index('sent_by_user_id');
            $table->index('is_auto_reply');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_cloud_messages', function (Blueprint $table) {
            $table->dropForeign(['sent_by_user_id']);
            $table->dropColumn(['sent_by_user_id', 'is_auto_reply']);
        });
    }
};