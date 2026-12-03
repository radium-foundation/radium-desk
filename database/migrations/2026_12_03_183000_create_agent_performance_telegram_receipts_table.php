<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_performance_telegram_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('delivery_kind', 64);
            $table->string('period', 16);
            $table->string('window_key', 191);
            $table->string('audience', 32);
            $table->string('target_id', 64);
            $table->string('telegram_message_id', 64)->nullable();
            $table->timestamp('delivered_at');
            $table->timestamps();

            $table->unique(
                ['delivery_kind', 'period', 'window_key', 'audience', 'target_id'],
                'agent_perf_tg_receipt_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_performance_telegram_receipts');
    }
};
