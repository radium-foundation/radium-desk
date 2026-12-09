<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('late_login_unblocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('status', 32);
            $table->string('trigger_type', 32);
            $table->unsignedSmallInteger('minutes_late');
            $table->unsignedTinyInteger('monthly_late_count');
            $table->timestamp('blocked_at');
            $table->timestamp('last_attempt_at')->nullable();
            $table->foreignId('unblocked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unblocked_at')->nullable();
            $table->string('unblock_note', 255)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'work_date']);
            $table->index(['status', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('late_login_unblocks');
    }
};
