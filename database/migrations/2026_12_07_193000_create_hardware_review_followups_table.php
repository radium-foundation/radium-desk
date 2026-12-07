<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hardware_review_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hardware_fulfilment_id')
                ->unique('hw_review_followups_fulfilment_unique')
                ->constrained('hardware_fulfilments')
                ->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->date('claimed_date_ist')->nullable();
            $table->string('status', 16);
            $table->string('outcome', 32)->nullable();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dismissed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['claimed_by', 'claimed_date_ist'], 'hw_review_followups_claimer_day_idx');
            $table->index('status', 'hw_review_followups_status_idx');
            $table->index('order_id', 'hw_review_followups_order_idx');
        });

        Schema::table('hardware_fulfilments', function (Blueprint $table) {
            $table->index('created_at', 'hw_fulfilments_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('hardware_fulfilments', function (Blueprint $table) {
            $table->dropIndex('hw_fulfilments_created_at_idx');
        });

        Schema::dropIfExists('hardware_review_followups');
    }
};
