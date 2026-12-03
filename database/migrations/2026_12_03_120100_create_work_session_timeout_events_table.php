<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_session_timeout_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('occurred_at');
            $table->string('reason', 64);
            $table->string('role_snapshot', 191);
            $table->unsignedInteger('inactivity_seconds')->nullable();
            $table->foreignId('work_session_id')->nullable()->constrained('work_sessions')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'occurred_at']);
            $table->index(['reason', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_session_timeout_events');
    }
};
