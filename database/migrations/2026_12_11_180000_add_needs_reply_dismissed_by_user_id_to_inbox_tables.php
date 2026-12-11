<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_cloud_contacts') && ! Schema::hasColumn('whatsapp_cloud_contacts', 'needs_reply_dismissed_by_user_id')) {
            Schema::table('whatsapp_cloud_contacts', function (Blueprint $table): void {
                $table->unsignedBigInteger('needs_reply_dismissed_by_user_id')->nullable()->after('needs_reply_dismissed_at');
            });
        }

        if (Schema::hasTable('email_inbox_thread_states') && ! Schema::hasColumn('email_inbox_thread_states', 'needs_reply_dismissed_by_user_id')) {
            Schema::table('email_inbox_thread_states', function (Blueprint $table): void {
                $table->unsignedBigInteger('needs_reply_dismissed_by_user_id')->nullable()->after('needs_reply_dismissed_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_cloud_contacts') && Schema::hasColumn('whatsapp_cloud_contacts', 'needs_reply_dismissed_by_user_id')) {
            Schema::table('whatsapp_cloud_contacts', function (Blueprint $table): void {
                $table->dropColumn('needs_reply_dismissed_by_user_id');
            });
        }

        if (Schema::hasTable('email_inbox_thread_states') && Schema::hasColumn('email_inbox_thread_states', 'needs_reply_dismissed_by_user_id')) {
            Schema::table('email_inbox_thread_states', function (Blueprint $table): void {
                $table->dropColumn('needs_reply_dismissed_by_user_id');
            });
        }
    }
};