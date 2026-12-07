<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incident log for Auto Leave caused by a missed desktop shift login.
 *
 * Existing attendance rows are not rewritten. The register stays the display
 * of the day; this table is the monthly count, including days HR later
 * marks Present, so the escalating grace window does not shrink after an override.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('workforce_auto_leave_incidents')) {
            return;
        }

        Schema::create('workforce_auto_leave_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('work_date');
            $table->char('shift_start', 5);
            $table->unsignedTinyInteger('grace_minutes');
            $table->unsignedSmallInteger('prior_incidents');
            $table->timestamp('marked_at');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'work_date'], 'workforce_auto_leave_user_date_unique');
            $table->index('work_date', 'workforce_auto_leave_work_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_auto_leave_incidents');
    }
};
