<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $table): void {
            $table->timestamp('started_at')->nullable()->after('due_at');
            $table->text('completion_note')->nullable()->after('completed_at');
            $table->timestamp('last_nudged_at')->nullable()->after('completion_note');
            $table->timestamp('escalated_at')->nullable()->after('last_nudged_at');

            $table->index(['assigned_to', 'status', 'due_at'], 'todos_assigned_status_due_idx');
        });
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table): void {
            $table->dropIndex('todos_assigned_status_due_idx');
            $table->dropColumn([
                'started_at',
                'completion_note',
                'last_nudged_at',
                'escalated_at',
            ]);
        });
    }
};