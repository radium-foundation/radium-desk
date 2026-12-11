<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_inbox_thread_states', function (Blueprint $table): void {
            $table->id();
            $table->string('thread_id')->unique();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('bucket_override', 32)->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_outbound_at')->nullable();
            $table->timestamps();
        });

        Schema::create('email_inbox_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('thread_id')->index();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('email_inbox_sender_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('match_type', 16);
            $table->string('match_value');
            $table->string('target_bucket', 16);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['match_type', 'match_value'], 'email_inbox_sender_rules_match_uq');
        });

        if (Schema::hasTable('outgoing_email_messages') && ! Schema::hasColumn('outgoing_email_messages', 'attachments')) {
            Schema::table('outgoing_email_messages', function (Blueprint $table): void {
                $table->json('attachments')->nullable()->after('preview');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outgoing_email_messages') && Schema::hasColumn('outgoing_email_messages', 'attachments')) {
            Schema::table('outgoing_email_messages', function (Blueprint $table): void {
                $table->dropColumn('attachments');
            });
        }

        Schema::dropIfExists('email_inbox_sender_rules');
        Schema::dropIfExists('email_inbox_notes');
        Schema::dropIfExists('email_inbox_thread_states');
    }
};