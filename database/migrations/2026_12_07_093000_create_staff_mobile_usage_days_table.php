<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_mobile_usage_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('usage_date');
            $table->unsignedInteger('login_count')->default(0);
            $table->unsignedInteger('active_seconds')->default(0);
            $table->unsignedInteger('action_count')->default(0);
            $table->timestamp('last_signal_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'usage_date'], 'staff_mobile_usage_user_date_unique');
            $table->index('usage_date', 'staff_mobile_usage_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_mobile_usage_days');
    }
};
