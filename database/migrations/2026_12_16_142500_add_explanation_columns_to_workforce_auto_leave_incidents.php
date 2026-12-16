<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Next-day absence explanation captured from the employee.
 * Nullable and additive. Does not change Auto Leave pay treatment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workforce_auto_leave_incidents')) {
            return;
        }

        if (Schema::hasColumn('workforce_auto_leave_incidents', 'explanation_submitted_at')) {
            return;
        }

        Schema::table('workforce_auto_leave_incidents', function (Blueprint $table): void {
            $table->string('explanation_category')->nullable();
            $table->text('explanation_text')->nullable();
            $table->boolean('informed_manager')->nullable();
            $table->string('informed_manager_name')->nullable();
            $table->timestamp('explanation_submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('workforce_auto_leave_incidents')) {
            return;
        }

        if (! Schema::hasColumn('workforce_auto_leave_incidents', 'explanation_submitted_at')) {
            return;
        }

        Schema::table('workforce_auto_leave_incidents', function (Blueprint $table): void {
            $table->dropColumn([
                'explanation_category',
                'explanation_text',
                'informed_manager',
                'informed_manager_name',
                'explanation_submitted_at',
            ]);
        });
    }
};
