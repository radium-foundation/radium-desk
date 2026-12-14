<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_auto_reply_rules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('phase', 20)->default('phase_1');
            $table->string('segment', 32)->default('non_customer');
            $table->string('category', 120);
            $table->json('trigger_phrases');
            $table->text('reply_en');
            $table->text('reply_hi')->nullable();
            $table->string('after_reply_action', 32)->default('wait_for_customer');
            $table->boolean('is_approved')->default(false);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedInteger('hit_count')->default(0);
            $table->timestamp('last_hit_at')->nullable();
            $table->text('team_notes')->nullable();
            $table->timestamps();

            $table->index(['is_approved', 'segment', 'phase']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_auto_reply_rules');
    }
};